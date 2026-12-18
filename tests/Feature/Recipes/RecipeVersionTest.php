<?php

namespace Tests\Feature\Recipes;

use App\Models\Food;
use App\Models\PatientAllergy;
use App\Models\Recipe;
use App\Models\Subscriber;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\AuthenticatesForApi;
use Tests\TestCase;

/** Editing a recipe that a plan uses makes a new version; plans move onto it only when she says so. */
class RecipeVersionTest extends TestCase
{
    use AuthenticatesForApi, RefreshDatabase;

    private User $nutritionist;

    private Subscriber $subscriber;

    private Food $rice;

    private Food $tahini;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->nutritionist = User::factory()->nutritionist()->create();
        $patient = User::factory()->client($this->nutritionist)->create();
        $this->subscriber = Subscriber::factory()->active()->create(['nutritionist_id' => $this->nutritionist->id, 'user_id' => $patient->id]);
        $this->rice = Food::factory()->create(['allergens' => [], 'calories_per_100g' => 130]);
        $this->tahini = Food::factory()->create(['allergens' => ['sesame'], 'calories_per_100g' => 590]);
    }

    private function body(array $ingredients): array
    {
        return ['name' => 'Zed bowl', 'servings' => 2, 'ingredients' => $ingredients];
    }

    private function auth(): array
    {
        return $this->bearerFor($this->nutritionist);
    }

    /** @return array{0: array<string, mixed>, 1: int} the recipe and a draft plan using its food */
    private function recipeInAPlan(): array
    {
        $recipe = $this->postJson('/api/v1/recipes', $this->body([['food_id' => $this->rice->id, 'quantity_g' => 200]]), $this->auth())->assertCreated()->json();
        $plan = $this->postJson("/api/v1/clients/{$this->subscriber->id}/meal-plans", ['meals' => [['name' => 'lunch', 'items' => [['food_id' => $recipe['food_id'], 'quantity_grams' => 200]]]]], $this->auth())->assertCreated()->json();
        DB::table('meal_plans')->where('id', $plan['id'])->update(['status' => 'active']);

        return [$recipe, $plan['id']];
    }

    public function test_a_recipe_nobody_uses_is_edited_in_place(): void
    {
        $recipe = $this->postJson('/api/v1/recipes', $this->body([['food_id' => $this->rice->id, 'quantity_g' => 200]]), $this->auth())->json();

        $this->putJson('/api/v1/recipes/'.$recipe['id'], $this->body([['food_id' => $this->rice->id, 'quantity_g' => 300]]), $this->auth())
            ->assertOk()->assertJsonPath('id', $recipe['id'])->assertJsonPath('version', 1);
        $this->assertSame(1, Recipe::count());
    }

    public function test_editing_a_recipe_in_use_makes_a_new_version_and_leaves_the_plan_alone(): void
    {
        [$old, $planId] = $this->recipeInAPlan();

        $new = $this->putJson('/api/v1/recipes/'.$old['id'], $this->body([['food_id' => $this->rice->id, 'quantity_g' => 200], ['food_id' => $this->tahini->id, 'quantity_g' => 30]]), $this->auth())
            ->assertCreated()->assertJsonPath('version', 2)->json();

        $this->assertNotSame($old['id'], $new['id']);
        $this->assertNotSame($old['food_id'], $new['food_id']);
        $this->assertNotNull(Recipe::withoutGlobalScopes()->find($old['id'])->archived_at);
        $this->assertDatabaseHas('meal_items', ['food_id' => $old['food_id']]);
        $this->assertSame([], Food::withoutGlobalScopes()->find($old['food_id'])->allergens, 'the old food keeps its values');
        $this->assertSame($planId, DB::table('meals')->value('meal_plan_id'));
    }

    public function test_update_plans_moves_the_plan_onto_the_new_version(): void
    {
        [$old, $planId] = $this->recipeInAPlan();
        $new = $this->putJson('/api/v1/recipes/'.$old['id'], $this->body([['food_id' => $this->rice->id, 'quantity_g' => 250]]), $this->auth())->json();

        $this->postJson('/api/v1/recipes/'.$new['id'].'/update-plans', [], $this->auth())
            ->assertOk()->assertJsonPath('updated', 1)->assertJsonPath('needs_review', []);

        $this->assertDatabaseHas('meal_items', ['food_id' => $new['food_id']]);
        $this->assertDatabaseMissing('meal_items', ['food_id' => $old['food_id']]);
    }

    public function test_an_edit_that_adds_an_allergen_flags_the_plan_for_review(): void
    {
        [$old] = $this->recipeInAPlan();
        PatientAllergy::create(['subscriber_id' => $this->subscriber->id, 'group' => 'sesame', 'other_text' => null, 'class' => 'confirmed_allergy']);
        $new = $this->putJson('/api/v1/recipes/'.$old['id'], $this->body([['food_id' => $this->rice->id, 'quantity_g' => 200], ['food_id' => $this->tahini->id, 'quantity_g' => 30]]), $this->auth())->json();

        $response = $this->postJson('/api/v1/recipes/'.$new['id'].'/update-plans', [], $this->auth())->assertOk();

        $this->assertCount(1, $response->json('needs_review'));
        $this->assertSame($this->subscriber->id, $response->json('needs_review.0.subscriber_id'));
    }

    public function test_another_nutritionist_cannot_update_plans(): void
    {
        [$old] = $this->recipeInAPlan();
        $other = User::factory()->nutritionist()->create();

        $this->postJson('/api/v1/recipes/'.$old['id'].'/update-plans', [], $this->bearerFor($other))->assertNotFound();
    }
}
