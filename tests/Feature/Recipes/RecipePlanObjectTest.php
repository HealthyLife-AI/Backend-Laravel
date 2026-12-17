<?php

namespace Tests\Feature\Recipes;

use App\Models\Food;
use App\Models\Subscriber;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\AuthenticatesForApi;
use Tests\TestCase;

/** A recipe shows up on the plan item for whoever sees the plan, and as is_recipe in search. */
class RecipePlanObjectTest extends TestCase
{
    use AuthenticatesForApi, RefreshDatabase;

    private User $nutritionist;

    private User $patient;

    private Subscriber $subscriber;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->nutritionist = User::factory()->nutritionist()->create();
        $this->patient = User::factory()->client($this->nutritionist)->create();
        $this->subscriber = Subscriber::factory()->active()->create(['nutritionist_id' => $this->nutritionist->id, 'user_id' => $this->patient->id]);
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} the recipe and the plan with it */
    private function planWithRecipe(): array
    {
        $secret = Food::factory()->create(['name_en' => 'Zed secret spice', 'is_private' => true, 'submitted_by' => $this->nutritionist->id, 'status' => 'approved', 'allergens' => []]);
        $recipe = $this->postJson('/api/v1/recipes', [
            'name' => 'Zed stew', 'servings' => 3, 'cooked_weight_g' => 900, 'instructions' => ['Simmer.'],
            'ingredients' => [['food_id' => $secret->id, 'quantity_g' => 50, 'note' => 'ground']],
        ], $this->bearerFor($this->nutritionist))->assertCreated()->json();
        $plan = $this->postJson("/api/v1/clients/{$this->subscriber->id}/meal-plans", ['meals' => [['name' => 'lunch', 'items' => [['food_id' => $recipe['food_id'], 'quantity_grams' => 300]]]]], $this->bearerFor($this->nutritionist))->assertCreated()->json();
        DB::table('meal_plans')->where('id', $plan['id'])->update(['status' => 'active']);

        return [$recipe, $plan];
    }

    public function test_the_plan_item_carries_the_recipe_for_the_nutritionist_and_the_patient(): void
    {
        [$recipe, $plan] = $this->planWithRecipe();

        $item = $this->getJson("/api/v1/clients/{$this->subscriber->id}/meal-plans/{$plan['id']}", $this->bearerFor($this->nutritionist))->assertOk()->json('meals.0.items.0');
        $this->assertSame($recipe['id'], $item['recipe']['id']);
        $this->assertSame(['Simmer.'], $item['recipe']['instructions']);
        $this->assertTrue($item['recipe']['grams_loggable']);

        $mine = $this->getJson('/api/v1/me/meal-plan', $this->bearerFor($this->patient))->assertOk()->json('meals.0.items.0');
        $this->assertSame('Zed secret spice', $mine['recipe']['ingredients'][0]['name_en'], 'a private ingredient is still named for the patient');
        $this->assertArrayNotHasKey('nutrition', $mine['recipe']);
    }

    public function test_an_ordinary_food_has_no_recipe_and_search_flags_recipes(): void
    {
        [$recipe] = $this->planWithRecipe();
        Food::factory()->create(['name_en' => 'Zed plain', 'allergens' => []]);

        $rows = collect($this->getJson('/api/v1/foods/search?q=Zed&per_page=50', $this->bearerFor($this->nutritionist))->assertOk()->json('data'))->keyBy('name_en');
        $this->assertTrue($rows['Zed stew']['is_recipe']);
        $this->assertFalse($rows['Zed plain']['is_recipe']);
    }

    public function test_a_stranger_cannot_fetch_the_photo_route_of_a_recipe_they_cannot_see(): void
    {
        [$recipe] = $this->planWithRecipe();
        $stranger = User::factory()->nutritionist()->create();

        $this->getJson('/api/v1/foods/'.$recipe['food_id'].'/recipe-photo', $this->bearerFor($stranger))->assertNotFound();
    }
}
