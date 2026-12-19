<?php

namespace Tests\Feature\Recipes;

use App\Models\Food;
use App\Models\Subscriber;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AuthenticatesForApi;
use Tests\TestCase;

/** A recipe without a cooked weight is logged in servings only; search says so, and the server turns servings into the log. */
class RecipeServingsLogTest extends TestCase
{
    use AuthenticatesForApi, RefreshDatabase;

    private User $nutritionist;

    private User $patient;

    private Subscriber $subscriber;

    private Food $rice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->nutritionist = User::factory()->nutritionist()->create();
        $this->patient = User::factory()->client($this->nutritionist)->create();
        $this->subscriber = Subscriber::factory()->active()->create(['nutritionist_id' => $this->nutritionist->id, 'user_id' => $this->patient->id]);
        $this->rice = Food::factory()->create(['name_en' => 'Zed rice', 'allergens' => [], 'calories_per_100g' => 130]);
    }

    /** 4 servings from 400 g of raw ingredients: one serving is 100 g of the recipe's basis. */
    private function recipe(?float $cookedWeight): array
    {
        return $this->postJson('/api/v1/recipes', [
            'name' => 'Zed pot', 'servings' => 4, 'cooked_weight_g' => $cookedWeight,
            'ingredients' => [['food_id' => $this->rice->id, 'quantity_g' => 400]],
        ], $this->bearerFor($this->nutritionist))->assertCreated()->json();
    }

    private function searchRow(string $name): array
    {
        return collect($this->getJson('/api/v1/foods/search?q=Zed&per_page=50', $this->bearerFor($this->nutritionist))->assertOk()->json('data'))->firstWhere('name_en', $name);
    }

    public function test_search_says_whether_a_recipe_can_be_logged_by_grams_and_how_big_a_serving_is(): void
    {
        $this->recipe(null);
        $row = $this->searchRow('Zed pot');
        $this->assertFalse($row['grams_loggable']);
        $this->assertEquals(100, $row['serving_g']);
        $this->assertTrue($this->searchRow('Zed rice')['grams_loggable'], 'an ordinary food is logged by grams');
        $this->assertNull($this->searchRow('Zed rice')['serving_g']);
    }

    public function test_a_recipe_with_a_cooked_weight_is_loggable_by_grams(): void
    {
        $this->recipe(320);
        $row = $this->searchRow('Zed pot');
        $this->assertTrue($row['grams_loggable']);
        $this->assertEquals(80, $row['serving_g'], 'a serving is the cooked weight over the servings');
    }

    public function test_servings_become_the_log_and_the_nutrition_follows(): void
    {
        $recipe = $this->recipe(null);

        $log = $this->postJson('/api/v1/me/meal-logs', ['food_id' => $recipe['food_id'], 'servings' => 1.5], $this->bearerFor($this->patient))->assertCreated()->json();

        $this->assertEquals(150, $log['quantity_grams']);
        $this->assertDatabaseHas('meal_logs', ['food_id' => $recipe['food_id'], 'quantity_grams' => 150]);
    }

    public function test_servings_are_refused_for_an_ordinary_food_and_grams_still_work(): void
    {
        $this->postJson('/api/v1/me/meal-logs', ['food_id' => $this->rice->id, 'servings' => 1], $this->bearerFor($this->patient))
            ->assertUnprocessable()->assertJsonValidationErrors('servings');
        $this->postJson('/api/v1/me/meal-logs', ['food_id' => $this->rice->id, 'quantity_grams' => 120], $this->bearerFor($this->patient))->assertCreated();
        $recipe = $this->recipe(null);
        $this->postJson('/api/v1/me/meal-logs', ['food_id' => $recipe['food_id'], 'quantity_grams' => 90], $this->bearerFor($this->patient))
            ->assertCreated();
    }

    public function test_nothing_to_log_is_refused(): void
    {
        $recipe = $this->recipe(null);
        $this->postJson('/api/v1/me/meal-logs', ['food_id' => $recipe['food_id']], $this->bearerFor($this->patient))->assertUnprocessable();
    }

    public function test_a_servings_log_is_corrected_in_servings(): void
    {
        $recipe = $this->recipe(null);
        $id = $this->postJson('/api/v1/me/meal-logs', ['food_id' => $recipe['food_id'], 'servings' => 1], $this->bearerFor($this->patient))->assertCreated()->json('id');

        $this->patchJson("/api/v1/me/meal-logs/{$id}", ['servings' => 2], $this->bearerFor($this->patient))->assertOk();

        $this->assertDatabaseHas('meal_logs', ['id' => $id, 'quantity_grams' => 200]);
    }
}
