<?php

namespace Tests\Feature\Foods;

use App\Models\Food;
use App\Models\KitchenFood;
use App\Models\Subscriber;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AuthenticatesForApi;
use Tests\TestCase;

/**
 * «مطبخي»: a nutritionist stars foods; her kitchen comes first in the search for her and her patients,
 * can be the only source (kitchen=1), and is never visible to anyone else.
 */
class KitchenTest extends TestCase
{
    use AuthenticatesForApi, RefreshDatabase;

    private User $nutritionist;

    private User $other;

    private User $patient;

    private User $otherPatient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->nutritionist = User::factory()->nutritionist()->create();
        $this->other = User::factory()->nutritionist()->create();
        $this->patient = User::factory()->client($this->nutritionist)->create();
        $this->otherPatient = User::factory()->client($this->other)->create();
        Subscriber::factory()->active()->create(['nutritionist_id' => $this->nutritionist->id, 'user_id' => $this->patient->id]);
        Subscriber::factory()->active()->create(['nutritionist_id' => $this->other->id, 'user_id' => $this->otherPatient->id]);
    }

    private function food(string $name, array $attributes = []): Food
    {
        return Food::factory()->create($attributes + ['name_en' => $name, 'allergens' => []]);
    }

    private function names(User $viewer, string $query): array
    {
        return collect($this->getJson('/api/v1/foods/search?'.$query, $this->bearerFor($viewer))->assertOk()->json('data'))->pluck('name_en')->all();
    }

    public function test_a_nutritionist_stars_and_unstars_a_food_and_starring_twice_keeps_one_row(): void
    {
        $food = $this->food('Zed lentils');
        $token = $this->bearerFor($this->nutritionist);

        $this->putJson("/api/v1/foods/{$food->id}/kitchen", [], $token)->assertOk()->assertExactJson(['food_id' => $food->id, 'in_kitchen' => true]);
        $this->putJson("/api/v1/foods/{$food->id}/kitchen", [], $token)->assertOk();
        $this->assertSame(1, KitchenFood::withoutGlobalScopes()->count());

        $this->deleteJson("/api/v1/foods/{$food->id}/kitchen", [], $token)->assertOk()->assertExactJson(['food_id' => $food->id, 'in_kitchen' => false]);
        $this->assertSame(0, KitchenFood::withoutGlobalScopes()->count());
    }

    public function test_only_an_approved_food_can_be_starred_and_a_patient_cannot_star(): void
    {
        $pending = $this->food('Zed pending', ['status' => 'pending']);
        $rejected = $this->food('Zed rejected', ['status' => 'rejected']);
        $approved = $this->food('Zed approved');

        $this->putJson("/api/v1/foods/{$pending->id}/kitchen", [], $this->bearerFor($this->nutritionist))->assertNotFound();
        $this->putJson("/api/v1/foods/{$rejected->id}/kitchen", [], $this->bearerFor($this->nutritionist))->assertNotFound();
        $this->putJson("/api/v1/foods/{$approved->id}/kitchen", [], $this->bearerFor($this->patient))->assertForbidden();
        $this->assertSame(0, KitchenFood::withoutGlobalScopes()->count());
    }

    public function test_her_kitchen_comes_first_for_her_and_her_patients_but_not_for_another_nutritionist(): void
    {
        $plain = $this->food('Zed rice');
        $this->food('Zed rice pudding');
        $starred = $this->food('Zed rice with long name');
        KitchenFood::factory()->create(['nutritionist_id' => $this->nutritionist->id, 'food_id' => $starred->id]);

        $this->assertSame('Zed rice with long name', $this->names($this->nutritionist, 'q=Zed+rice')[0]);
        $this->assertSame('Zed rice with long name', $this->names($this->patient, 'q=Zed+rice')[0]);
        $this->assertSame('Zed rice', $this->names($this->other, 'q=Zed+rice')[0], 'another nutritionist, and her patient, see the usual order');
        $this->assertSame('Zed rice', $this->names($this->otherPatient, 'q=Zed+rice')[0]);
        $this->assertNotNull($plain);
    }

    public function test_the_kitchen_filter_returns_only_her_foods_and_paginates(): void
    {
        foreach (range(1, 3) as $i) {
            KitchenFood::factory()->create(['nutritionist_id' => $this->nutritionist->id, 'food_id' => $this->food("Zed mine {$i}")->id]);
        }
        $this->food('Zed not mine');
        KitchenFood::factory()->create(['nutritionist_id' => $this->other->id, 'food_id' => $this->food('Zed theirs')->id]);

        $page = $this->getJson('/api/v1/foods/search?q=Zed&kitchen=1&per_page=2', $this->bearerFor($this->nutritionist))->assertOk();

        $this->assertSame(3, $page->json('meta.total'));
        $this->assertCount(2, $page->json('data'));
        $all = $this->names($this->nutritionist, 'q=Zed&kitchen=1&per_page=10');
        $this->assertEqualsCanonicalizing(['Zed mine 1', 'Zed mine 2', 'Zed mine 3'], $all);
        $this->assertEqualsCanonicalizing(['Zed mine 1', 'Zed mine 2', 'Zed mine 3'], $this->names($this->patient, 'q=Zed&kitchen=1&per_page=10'));
    }

    public function test_a_food_says_whether_it_is_in_the_viewers_kitchen_and_the_list_shows_only_hers(): void
    {
        $mine = $this->food('Zed mine');
        $theirs = $this->food('Zed theirs');
        KitchenFood::factory()->create(['nutritionist_id' => $this->nutritionist->id, 'food_id' => $mine->id]);
        KitchenFood::factory()->create(['nutritionist_id' => $this->other->id, 'food_id' => $theirs->id]);

        $flags = fn (User $viewer) => collect($this->getJson('/api/v1/foods/search?q=Zed', $this->bearerFor($viewer))->json('data'))->pluck('in_kitchen', 'name_en')->all();

        $this->assertEquals(['Zed mine' => true, 'Zed theirs' => false], $flags($this->nutritionist));
        $this->assertEquals(['Zed mine' => true, 'Zed theirs' => false], $flags($this->patient));
        $this->assertEquals(['Zed mine' => false, 'Zed theirs' => true], $flags($this->other));

        $this->assertSame(['Zed mine'], collect($this->getJson('/api/v1/foods/kitchen', $this->bearerFor($this->nutritionist))->assertOk()->json('data'))->pluck('name_en')->all());
        $this->getJson('/api/v1/foods/kitchen', $this->bearerFor($this->patient))->assertForbidden();
    }
}
