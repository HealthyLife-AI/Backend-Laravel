<?php

namespace Tests\Feature\Recipes;

use App\Models\Food;
use App\Models\Recipe;
use App\Models\RecipeIngredient;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\Concerns\AuthenticatesForApi;
use Tests\TestCase;

/** Recipes sit under the isolation scope, and a food a recipe uses cannot be deleted. */
class RecipeModelTest extends TestCase
{
    use AuthenticatesForApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_a_nutritionist_and_her_patient_see_her_recipes_and_nobody_else_does(): void
    {
        $a = User::factory()->nutritionist()->create();
        $b = User::factory()->nutritionist()->create();
        $patientA = User::factory()->client($a)->create();
        $recipe = Recipe::factory()->create(['nutritionist_id' => $a->id]);

        Auth::login($a);
        $this->assertTrue(Recipe::query()->whereKey($recipe->id)->exists());
        Auth::login($patientA);
        $this->assertTrue(Recipe::query()->whereKey($recipe->id)->exists());
        Auth::login($b);
        $this->assertFalse(Recipe::query()->whereKey($recipe->id)->exists());
    }

    public function test_a_recipe_keeps_its_ingredients_in_order_and_has_one_food(): void
    {
        $recipe = Recipe::factory()->create();
        $rice = Food::factory()->create();
        $oil = Food::factory()->create();
        RecipeIngredient::factory()->create(['recipe_id' => $recipe->id, 'food_id' => $oil->id, 'sort_order' => 2]);
        RecipeIngredient::factory()->create(['recipe_id' => $recipe->id, 'food_id' => $rice->id, 'sort_order' => 1]);

        $this->assertSame([$rice->id, $oil->id], $recipe->ingredients->pluck('food_id')->all());
        $this->assertTrue($recipe->food->is_private);
    }

    public function test_the_admin_cannot_delete_a_food_a_recipe_uses(): void
    {
        $admin = User::factory()->admin()->create();
        $food = Food::factory()->create(['source' => 'admin']);
        RecipeIngredient::factory()->create(['food_id' => $food->id]);

        $this->deleteJson("/api/v1/admin/foods/{$food->id}", [], $this->bearerFor($admin))
            ->assertStatus(409)
            ->assertJsonPath('code', 'food_in_use')
            ->assertJsonPath('usage.recipes', 1);
        $this->assertDatabaseHas('foods', ['id' => $food->id]);
    }

    public function test_the_database_refuses_to_delete_a_used_food_even_around_the_admin_screen(): void
    {
        $food = Food::factory()->create();
        RecipeIngredient::factory()->create(['food_id' => $food->id]);

        $this->expectException(QueryException::class);
        $food->delete();
    }
}
