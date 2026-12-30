<?php

namespace Tests\Feature\Admin;

use App\Models\Food;
use App\Models\Subscriber;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AuthenticatesForApi;
use Tests\TestCase;

/** The admin sees who adds recipes of their own: how many, and when the last was added. Never what they are. */
class NutritionistRecipesTest extends TestCase
{
    use AuthenticatesForApi, RefreshDatabase;

    private User $nutritionist;

    private Food $rice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->freezeSecond();
        $this->nutritionist = User::factory()->nutritionist()->create(['name' => 'Cooks']);
        $this->rice = Food::factory()->create(['name_en' => 'Zzrice', 'allergens' => []]);
    }

    private function body(string $name, int $grams = 200): array
    {
        return ['name' => $name, 'servings' => 2, 'ingredients' => [['food_id' => $this->rice->id, 'quantity_g' => $grams]]];
    }

    /** Added from the dashboard, this many days ago. */
    private function addRecipe(string $name, int $daysAgo): array
    {
        $now = now();
        // Signed in before going back: a token's end is checked against the real clock.
        $auth = $this->bearerFor($this->nutritionist);
        $this->travelTo($now->copy()->subDays($daysAgo));
        $recipe = $this->postJson('/api/v1/recipes', $this->body($name), $auth)->assertCreated()->json();
        $this->travelTo($now);

        return $recipe;
    }

    private function putInAPlan(array $recipe): void
    {
        $patient = Subscriber::factory()->active()->create(['nutritionist_id' => $this->nutritionist->id]);
        $this->postJson("/api/v1/clients/{$patient->id}/meal-plans", [
            'meals' => [['name' => 'lunch', 'items' => [['food_id' => $recipe['food_id'], 'quantity_grams' => 200]]]],
        ], $this->bearerFor($this->nutritionist))->assertCreated();
    }

    private function list()
    {
        return $this->getJson('/api/v1/admin/nutritionists', $this->bearerFor(User::factory()->admin()->create()))->assertOk();
    }

    private function assertRecipes(int $count, ?int $lastAddedDaysAgo, string $of = 'Cooks'): void
    {
        $row = collect($this->list()->json('data'))->firstWhere('name', $of);

        $this->assertSame($count, $row['recipes_count']);
        $this->assertSame($lastAddedDaysAgo === null ? null : now()->subDays($lastAddedDaysAgo)->toIso8601String(), $row['last_recipe_at']);
    }

    public function test_each_nutritionist_comes_with_how_many_recipes_they_have_and_when_the_last_was_added(): void
    {
        User::factory()->nutritionist()->create(['name' => 'Adds none']);
        $this->addRecipe('Lentil soup', 3);
        $this->addRecipe('Zed bowl', 20);

        $this->assertRecipes(2, 3);
        $this->assertRecipes(0, null, of: 'Adds none');
    }

    public function test_editing_a_recipe_that_a_plan_uses_is_not_another_recipe(): void
    {
        $recipe = $this->addRecipe('Zed bowl', 20);
        $this->putInAPlan($recipe);

        // The edit keeps the old version for the plan, and saves the new one as a row of its own.
        $this->putJson('/api/v1/recipes/'.$recipe['id'], $this->body('Zed bowl', 300), $this->bearerFor($this->nutritionist))
            ->assertCreated()->assertJsonPath('version', 2);

        $this->assertRecipes(1, 20);
    }

    public function test_an_archived_recipe_is_not_counted_and_was_still_added(): void
    {
        $recipe = $this->addRecipe('Zed bowl', 3);
        $this->deleteJson('/api/v1/recipes/'.$recipe['id'], [], $this->bearerFor($this->nutritionist))->assertNoContent();

        $this->assertRecipes(0, 3);
    }

    public function test_the_recipes_themselves_are_never_sent(): void
    {
        $this->addRecipe('Zed bowl', 3);

        $answer = $this->list()->assertJsonPath('data.0.recipes_count', 1)->getContent();

        $this->assertStringNotContainsString('Zed bowl', $answer);
        $this->assertStringNotContainsString('Zzrice', $answer);
    }
}
