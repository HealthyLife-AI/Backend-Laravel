<?php

namespace Tests\Feature\Recipes;

use App\Models\Food;
use App\Models\KitchenFood;
use App\Models\PatientAllergy;
use App\Models\Recipe;
use App\Models\Subscriber;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\AuthenticatesForApi;
use Tests\TestCase;

/** Recipes API: a nutritionist builds a dish from ingredients; the values and allergens are computed. */
class RecipeApiTest extends TestCase
{
    use AuthenticatesForApi, RefreshDatabase;

    private User $nutritionist;

    private User $other;

    private User $patient;

    private Subscriber $subscriber;

    private Food $rice;

    private Food $tahini;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->nutritionist = User::factory()->nutritionist()->create();
        $this->other = User::factory()->nutritionist()->create();
        $this->patient = User::factory()->client($this->nutritionist)->create();
        $this->subscriber = Subscriber::factory()->active()->create(['nutritionist_id' => $this->nutritionist->id, 'user_id' => $this->patient->id]);

        $this->rice = Food::factory()->create(['name_en' => 'Zed rice', 'calories_per_100g' => 130, 'protein_g_per_100g' => 2.7, 'carbs_g_per_100g' => 28, 'fat_g_per_100g' => 0.3, 'fiber_g_per_100g' => 0.4, 'allergens' => []]);
        $this->tahini = Food::factory()->create(['name_en' => 'Zed tahini paste', 'name_ar' => 'معجون سمسم', 'calories_per_100g' => 590, 'protein_g_per_100g' => 17, 'carbs_g_per_100g' => 21, 'fat_g_per_100g' => 53, 'fiber_g_per_100g' => 4, 'allergens' => ['sesame']]);
    }

    private function body(array $extra = []): array
    {
        return $extra + [
            'name' => 'Zed rice bowl',
            'servings' => 2,
            'instructions' => ['Cook the rice.', 'Add the tahini.'],
            'ingredients' => [
                ['food_id' => $this->rice->id, 'quantity_g' => 200, 'note' => 'cooked'],
                ['food_id' => $this->tahini->id, 'quantity_g' => 20],
            ],
        ];
    }

    private function create(array $extra = [], ?User $as = null): TestResponse
    {
        return $this->postJson('/api/v1/recipes', $this->body($extra), $this->bearerFor($as ?? $this->nutritionist));
    }

    public function test_creating_a_recipe_computes_its_values_allergens_and_private_food(): void
    {
        $response = $this->create()->assertCreated();

        $response->assertJsonPath('nutrition.allergens', ['sesame'])
            ->assertJsonPath('nutrition.unverified', false)
            ->assertJsonPath('grams_loggable', false)
            ->assertJsonPath('ingredients.0.calories', 260)
            ->assertJsonPath('ingredients.1.calories', 118);

        $this->assertEquals(189, $response->json('nutrition.per_serving.calories'));

        $food = Food::withoutGlobalScopes()->findOrFail($response->json('food_id'));
        $this->assertTrue($food->is_private);
        $this->assertSame('approved', $food->status);
        $this->assertSame($this->nutritionist->id, $food->submitted_by);
        $this->assertSame(['sesame'], $food->allergens);
        $this->assertTrue(KitchenFood::withoutGlobalScopes()->where(['nutritionist_id' => $this->nutritionist->id, 'food_id' => $food->id])->exists());
    }

    public function test_one_ingredient_with_unknown_allergens_makes_the_recipe_and_its_food_unverified(): void
    {
        $unknown = Food::factory()->create();
        \DB::table('foods')->where('id', $unknown->id)->update(['allergens' => null]);

        $response = $this->create(['ingredients' => [['food_id' => $this->rice->id, 'quantity_g' => 100], ['food_id' => $unknown->id, 'quantity_g' => 10]]])->assertCreated();

        $response->assertJsonPath('nutrition.unverified', true)->assertJsonPath('nutrition.allergens', null);
        $this->assertNull(Food::withoutGlobalScopes()->find($response->json('food_id'))->allergens);
    }

    public function test_the_ingredients_must_be_foods_she_may_use_and_there_must_be_at_least_one(): void
    {
        $theirs = Food::factory()->create(['is_private' => true, 'submitted_by' => $this->other->id]);

        $this->create(['ingredients' => [['food_id' => $theirs->id, 'quantity_g' => 50]]])->assertUnprocessable();
        $this->create(['ingredients' => []])->assertUnprocessable();
        $this->create(['servings' => 0])->assertUnprocessable();
        $this->create(['ingredients' => [['food_id' => $this->rice->id, 'quantity_g' => 0]]])->assertUnprocessable();
    }

    public function test_a_cooked_weight_makes_it_loggable_by_grams_and_changes_the_per_100g_basis(): void
    {
        $response = $this->create(['cooked_weight_g' => 440])->assertCreated();

        $response->assertJsonPath('grams_loggable', true);
        $this->assertEquals(round((260 + 118) / 440 * 100, 1), $response->json('nutrition.per_100g.calories'));
    }

    public function test_updating_replaces_the_ingredients_and_recomputes_the_food(): void
    {
        $id = $this->create()->json('id');

        $this->putJson("/api/v1/recipes/{$id}", $this->body(['ingredients' => [['food_id' => $this->rice->id, 'quantity_g' => 100]]]), $this->bearerFor($this->nutritionist))
            ->assertOk()
            ->assertJsonCount(1, 'ingredients')
            ->assertJsonPath('nutrition.allergens', []);

        $recipe = Recipe::withoutGlobalScopes()->findOrFail($id);
        // 100 g rice (130 kcal), no cooked weight: 130 per 100 g of the raw weight.
        $this->assertEquals(130.0, (float) $recipe->food->calories_per_100g);
        $this->assertSame([], $recipe->food->allergens);
    }

    public function test_listing_and_showing_are_her_own_and_another_nutritionist_gets_404(): void
    {
        $id = $this->create()->json('id');

        $this->getJson('/api/v1/recipes', $this->bearerFor($this->nutritionist))->assertOk()->assertJsonPath('data.0.id', $id);
        $this->getJson('/api/v1/recipes', $this->bearerFor($this->other))->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/recipes/{$id}", $this->bearerFor($this->other))->assertNotFound();
        $this->putJson("/api/v1/recipes/{$id}", $this->body(), $this->bearerFor($this->other))->assertNotFound();
        $this->deleteJson("/api/v1/recipes/{$id}", [], $this->bearerFor($this->other))->assertNotFound();
        $this->postJson('/api/v1/recipes', $this->body(), $this->bearerFor($this->patient))->assertForbidden();
    }

    public function test_archiving_hides_the_recipe_from_the_list_and_the_food_search_but_not_from_show(): void
    {
        $id = $this->create()->json('id');
        $token = $this->bearerFor($this->nutritionist);
        $names = fn () => collect($this->getJson('/api/v1/foods/search?q=Zed+rice+bowl', $token)->json('data'))->pluck('name_en')->all();

        $this->assertContains('Zed rice bowl', $names());

        $this->deleteJson("/api/v1/recipes/{$id}", [], $token)->assertNoContent();

        $this->assertNotContains('Zed rice bowl', $names());
        $this->getJson('/api/v1/recipes', $token)->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/recipes?archived=1', $token)->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/recipes/{$id}", $token)->assertOk()->assertJsonPath('archived', true);
    }

    public function test_the_allergen_check_names_the_ingredient_that_conflicts(): void
    {
        $foodId = $this->create()->json('food_id');
        PatientAllergy::create(['subscriber_id' => $this->subscriber->id, 'group' => 'sesame', 'other_text' => null, 'class' => 'confirmed_allergy']);

        $row = $this->postJson("/api/v1/clients/{$this->subscriber->id}/meal-plans/allergen-check", ['food_ids' => [$foodId]], $this->bearerFor($this->nutritionist))
            ->assertOk()->json('foods.0');

        $this->assertSame(['sesame'], $row['conflict']['groups']);
        $this->assertSame($this->tahini->id, $row['conflict']['ingredients'][0]['food_id']);
    }

    public function test_a_free_text_allergy_is_matched_against_each_ingredient_name_not_only_the_recipe_name(): void
    {
        $foodId = $this->create(['name' => 'Zed bowl'])->json('food_id');
        PatientAllergy::create(['subscriber_id' => $this->subscriber->id, 'group' => 'other', 'other_text' => 'paste', 'class' => 'confirmed_allergy']);

        $row = $this->postJson("/api/v1/clients/{$this->subscriber->id}/meal-plans/allergen-check", ['food_ids' => [$foodId]], $this->bearerFor($this->nutritionist))
            ->assertOk()->json('foods.0');

        $this->assertNotNull($row['conflict'], 'the recipe name does not mention paste, its ingredient does');
        $this->assertSame('text', $row['conflict']['match']);
    }
}
