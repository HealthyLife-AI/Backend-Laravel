<?php

namespace Tests\Feature\MealPlans;

use App\Models\Food;
use App\Models\HealthProfile;
use App\Models\KitchenFood;
use App\Models\MealItem;
use App\Models\Subscriber;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\AuthenticatesForApi;
use Tests\TestCase;

/**
 * «من مطبخي فقط»: an AI draft that uses only the foods in her kitchen. Allergen and meal-slot rules still
 * apply; a slot with fewer than three kitchen foods is topped up from the catalogue, and the response says so.
 */
class KitchenAiDraftTest extends TestCase
{
    use AuthenticatesForApi, RefreshDatabase;

    private User $nutritionist;

    private Subscriber $subscriber;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->nutritionist = User::factory()->nutritionist()->create();
        $patient = User::factory()->client($this->nutritionist)->create();
        $this->subscriber = Subscriber::factory()->active()->create(['nutritionist_id' => $this->nutritionist->id, 'user_id' => $patient->id]);
        HealthProfile::create(['subscriber_id' => $this->subscriber->id, 'weight_kg' => 70, 'height_cm' => 165, 'age' => 30, 'gender' => 'female', 'activity_level' => 'light', 'daily_calorie_needs' => 1900]);

        // No model configured: the rule-based draft, which is deterministic.
        config(['ai.base_url' => null, 'ai.api_key' => null]);
    }

    /** @param  list<string>|null  $slots */
    private function food(string $name, ?array $slots = null, array $attributes = []): Food
    {
        return Food::factory()->create($attributes + ['name_en' => $name, 'allergens' => [], 'meal_slots' => $slots, 'calories_per_100g' => 150]);
    }

    private function kitchen(Food ...$foods): void
    {
        foreach ($foods as $food) {
            KitchenFood::factory()->create(['nutritionist_id' => $this->nutritionist->id, 'food_id' => $food->id]);
        }
    }

    private function draft(array $body = []): TestResponse
    {
        return $this->postJson("/api/v1/clients/{$this->subscriber->id}/meal-plans/ai-draft", $body, $this->bearerFor($this->nutritionist))->assertSuccessful();
    }

    /** @return list<int> every food id in the draft (planned items and alternatives are both meal items) */
    private function usedFoodIds(): array
    {
        return MealItem::query()->pluck('food_id')->unique()->values()->all();
    }

    public function test_with_enough_kitchen_foods_for_every_slot_nothing_else_is_used(): void
    {
        $mine = collect(range(1, 4))->map(fn ($i) => $this->food("Zed mine {$i}"));
        $this->kitchen(...$mine);
        $this->food('Zed catalogue 1');
        $this->food('Zed catalogue 2');

        $response = $this->draft(['only_kitchen' => true]);

        $this->assertEqualsCanonicalizing($mine->pluck('id')->all(), array_intersect($this->usedFoodIds(), $mine->pluck('id')->all()));
        $this->assertSame([], array_diff($this->usedFoodIds(), $mine->pluck('id')->all()), 'only her kitchen');
        $this->assertNotContains('kitchen_too_few', $response->json('warnings'));
        $this->assertSame([], $response->json('kitchen.short_slots'));
        $this->assertSame([], $response->json('kitchen.catalogue_items'));
    }

    public function test_a_short_slot_is_topped_up_from_the_catalogue_and_labelled(): void
    {
        // Three foods that suit every slot but breakfast: breakfast has none of hers.
        $mine = collect(range(1, 3))->map(fn ($i) => $this->food("Zed lunchy {$i}", ['lunch', 'dinner', 'snack']));
        $this->kitchen(...$mine);
        $breakfast = $this->food('Zed catalogue eggs', ['breakfast']);

        $response = $this->draft(['only_kitchen' => true]);

        $this->assertContains('kitchen_too_few', $response->json('warnings'));
        $this->assertSame(['breakfast'], $response->json('kitchen.short_slots'));
        $items = collect($response->json('kitchen.catalogue_items'));
        $this->assertTrue($items->every(fn ($row) => $row['meal'] === 'breakfast'), 'the catalogue is used for the short slot only');
        $this->assertContains($breakfast->id, $items->pluck('food_id')->all());
        $this->assertSame([], array_diff(array_diff($this->usedFoodIds(), $mine->pluck('id')->all()), [$breakfast->id]));
    }

    public function test_the_allergen_filter_still_removes_a_kitchen_food(): void
    {
        $safe = collect(range(1, 3))->map(fn ($i) => $this->food("Zed safe {$i}"));
        $nuts = $this->food('Zed nutty', null, ['allergens' => ['tree_nuts']]);
        $this->kitchen(...$safe, ...[$nuts]);
        HealthProfile::where('subscriber_id', $this->subscriber->id)->update(['allergies' => ['tree_nuts']]);

        $this->draft(['only_kitchen' => true]);

        $this->assertNotContains($nuts->id, $this->usedFoodIds());
    }

    public function test_the_option_is_off_by_default_and_changes_nothing_in_the_prompt(): void
    {
        config(['ai.base_url' => 'https://fake-llm.test', 'ai.api_key' => 'k', 'ai.model' => 'm']);
        $this->kitchen($this->food('Zed mine'));
        $this->food('Zed catalogue');
        Http::fake(['*' => Http::response(null, 500)]);

        $this->draft();

        Http::assertSent(function ($request): bool {
            $payload = json_decode($request['messages'][1]['content'], true);

            return ! array_key_exists('kitchen', $payload) && ! in_array('in_kitchen', $payload['food_columns'], true);
        });
    }

    public function test_the_model_is_told_which_foods_are_hers_and_which_slots_may_use_the_catalogue(): void
    {
        config(['ai.base_url' => 'https://fake-llm.test', 'ai.api_key' => 'k', 'ai.model' => 'm']);
        $mine = collect(range(1, 3))->map(fn ($i) => $this->food("Zed lunchy {$i}", ['lunch', 'dinner', 'snack']));
        $this->kitchen(...$mine);
        $this->food('Zed catalogue eggs', ['breakfast']);
        Http::fake(['*' => Http::response(null, 500)]);

        $this->draft(['only_kitchen' => true]);

        Http::assertSent(function ($request) use ($mine): bool {
            $payload = json_decode($request['messages'][1]['content'], true);
            $column = array_search('in_kitchen', $payload['food_columns'], true);
            $rows = collect($payload['available_foods']);

            return $column !== false
                && $payload['kitchen']['catalogue_allowed_only_in'] === ['breakfast']
                && $rows->where($column, 1)->pluck(0)->sort()->values()->all() === $mine->pluck('id')->sort()->values()->all();
        });
    }

    public function test_another_nutritionists_kitchen_is_never_used(): void
    {
        $other = User::factory()->nutritionist()->create();
        $theirs = collect(range(1, 3))->map(fn ($i) => $this->food("Zed theirs {$i}"));
        foreach ($theirs as $food) {
            KitchenFood::factory()->create(['nutritionist_id' => $other->id, 'food_id' => $food->id]);
        }

        $response = $this->draft(['only_kitchen' => true]);

        // Hers is empty: every slot is short and says so; the catalogue fills them.
        $this->assertEqualsCanonicalizing(['breakfast', 'snack', 'lunch', 'dinner'], $response->json('kitchen.short_slots'));
    }

    public function test_her_private_food_joins_only_a_kitchen_draft_never_the_default_one(): void
    {
        $private = $this->food('Zed private', null, ['is_private' => true, 'submitted_by' => $this->nutritionist->id]);
        $mine = collect(range(1, 3))->map(fn ($i) => $this->food("Zed mine {$i}"));
        $this->kitchen($private, ...$mine);
        $this->food('Zed catalogue 1');

        $this->draft();
        $this->assertNotContains($private->id, $this->usedFoodIds(), 'the default draft is public foods only');

        MealItem::query()->delete();
        $this->draft(['only_kitchen' => true]);
        $this->assertContains($private->id, $this->usedFoodIds());
    }
}
