<?php

namespace Tests\Feature\Security;

use App\Models\Food;
use App\Models\Recipe;
use App\Models\Subscriber;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\AuthenticatesForApi;
use Tests\TestCase;

/**
 * The patient web pages (dashboard /patient) call only the patient's own `me/*` routes and a recipe photo, with a
 * patient token. A patient never reads or writes another patient's data, even one of the same nutritionist; a
 * nutritionist token is refused on every one of those routes; a patient token is refused on the dashboard's.
 */
class PatientWebIsolationTest extends TestCase
{
    use AuthenticatesForApi, RefreshDatabase;

    private User $nutritionist;

    private User $otherNutritionist;

    private User $alice;

    private User $bob;

    /** @var array<string, int> */
    private array $plans = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Storage::fake('recipes');

        $this->nutritionist = User::factory()->nutritionist()->create();
        $this->otherNutritionist = User::factory()->nutritionist()->create();
        $this->alice = User::factory()->client($this->nutritionist)->create();
        $this->bob = User::factory()->client($this->nutritionist)->create();

        foreach (['alice' => $this->alice, 'bob' => $this->bob] as $key => $patient) {
            $subscriber = Subscriber::factory()->active()->create(['nutritionist_id' => $this->nutritionist->id, 'user_id' => $patient->id]);
            $food = Food::factory()->create(['name_en' => "Zed {$key} food", 'allergens' => []]);
            $this->plans[$key] = $this->postJson("/api/v1/clients/{$subscriber->id}/meal-plans", ['meals' => [['name' => 'lunch', 'items' => [['food_id' => $food->id, 'quantity_grams' => 150]]]]], $this->bearerFor($this->nutritionist))->assertCreated()->json('id');
            $this->postJson("/api/v1/clients/{$subscriber->id}/meal-plans/{$this->plans[$key]}/activate", [], $this->bearerFor($this->nutritionist))->assertSuccessful();
        }
    }

    public function test_a_nutritionist_token_is_refused_on_every_route_the_patient_pages_call(): void
    {
        $as = $this->bearerFor($this->nutritionist);
        $calls = [
            ['GET', '/api/v1/me/consent'], ['POST', '/api/v1/me/consent'], ['GET', '/api/v1/me/meal-plan'],
            ['GET', '/api/v1/me/meal-logs'], ['POST', '/api/v1/me/meal-logs'], ['POST', '/api/v1/me/measurements'],
            ['GET', '/api/v1/me/progress'], ['GET', '/api/v1/me/adherence'],
        ];

        foreach ($calls as [$method, $uri]) {
            $this->json($method, $uri, [], $as)->assertForbidden();
        }
    }

    public function test_a_patient_token_is_refused_on_the_dashboard_routes(): void
    {
        $subscriber = Subscriber::query()->withoutGlobalScopes()->where('user_id', $this->bob->id)->value('id');

        $this->getJson('/api/v1/clients', $this->bearerFor($this->alice))->assertForbidden();
        $this->getJson("/api/v1/clients/{$subscriber}", $this->bearerFor($this->alice))->assertForbidden();
        $this->getJson("/api/v1/clients/{$subscriber}/progress", $this->bearerFor($this->alice))->assertStatus(404);
    }

    public function test_each_patient_reads_only_their_own_plan_logs_and_weight(): void
    {
        $bobItem = $this->getJson('/api/v1/me/meal-plan', $this->bearerFor($this->bob))->assertOk()->assertJsonPath('id', $this->plans['bob'])->json('meals.0.items.0');
        $this->postJson('/api/v1/me/meal-logs', ['food_id' => $bobItem['food']['id'], 'meal_item_id' => $bobItem['id'], 'quantity_grams' => 150], $this->bearerFor($this->bob))->assertCreated();
        $this->postJson('/api/v1/me/measurements', ['weight_kg' => 91.5, 'recorded_at' => now()->toDateString()], $this->bearerFor($this->bob))->assertSuccessful();

        $as = $this->bearerFor($this->alice);
        $this->getJson('/api/v1/me/meal-plan', $as)->assertOk()->assertJsonPath('id', $this->plans['alice']);
        $this->getJson('/api/v1/me/meal-logs', $as)->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame([], $this->getJson('/api/v1/me/progress', $as)->assertOk()->json('weight_trend'));
    }

    public function test_a_patient_cannot_log_against_another_patients_plan_item(): void
    {
        $bobItem = $this->getJson('/api/v1/me/meal-plan', $this->bearerFor($this->bob))->json('meals.0.items.0');

        $this->postJson('/api/v1/me/meal-logs', ['food_id' => $bobItem['food']['id'], 'meal_item_id' => $bobItem['id'], 'quantity_grams' => 150], $this->bearerFor($this->alice))
            ->assertUnprocessable()->assertJsonValidationErrors('meal_item_id');
        $this->assertDatabaseCount('meal_logs', 0);
    }

    public function test_a_recipe_photo_is_served_only_to_whoever_may_see_the_recipe(): void
    {
        $rice = Food::factory()->create(['name_en' => 'Zed rice', 'allergens' => []]);
        $recipe = $this->postJson('/api/v1/recipes', ['name' => 'Zed private', 'servings' => 2, 'ingredients' => [['food_id' => $rice->id, 'quantity_g' => 100]]], $this->bearerFor($this->otherNutritionist))->assertCreated()->json();
        Storage::disk('recipes')->put('photo.jpg', 'jpeg-bytes');
        Recipe::withoutGlobalScopes()->whereKey($recipe['id'])->update(['photo_path' => 'photo.jpg']);
        $url = "/api/v1/foods/{$recipe['food_id']}/recipe-photo";

        $this->get($url, $this->bearerFor($this->otherNutritionist))->assertOk();
        $this->get($url, $this->bearerFor($this->alice))->assertNotFound();
        $this->get($url, $this->bearerFor($this->nutritionist))->assertNotFound();
    }
}
