<?php

namespace Tests\Feature\Recipes;

use App\Models\Food;
use App\Models\Recipe;
use App\Models\Subscriber;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AuthenticatesForApi;
use Tests\TestCase;

/** A recipe a patient's plan or log uses outlives its author's account, read-only; an unused one goes with her. */
class RecipeAuthorDeletionTest extends TestCase
{
    use AuthenticatesForApi, RefreshDatabase;

    private User $admin;

    private User $author;

    private User $other;

    private User $patient;

    private Subscriber $subscriber;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
        $this->author = User::factory()->nutritionist()->create();
        $this->other = User::factory()->nutritionist()->create();
        $this->patient = User::factory()->client($this->author)->create();
        $this->subscriber = Subscriber::factory()->active()->create(['nutritionist_id' => $this->author->id, 'user_id' => $this->patient->id]);
    }

    private function recipe(string $name): array
    {
        $rice = Food::factory()->create(['name_en' => "Zed rice {$name}", 'allergens' => []]);

        return $this->postJson('/api/v1/recipes', ['name' => $name, 'servings' => 2, 'instructions' => ['Cook.'], 'ingredients' => [['food_id' => $rice->id, 'quantity_g' => 100]]], $this->bearerFor($this->author))->assertCreated()->json();
    }

    public function test_a_recipe_used_in_a_plan_survives_its_authors_account_and_stays_readable(): void
    {
        $used = $this->recipe('Zed used');
        $unused = $this->recipe('Zed unused');
        $planId = $this->postJson("/api/v1/clients/{$this->subscriber->id}/meal-plans", ['meals' => [['name' => 'lunch', 'items' => [['food_id' => $used['food_id'], 'quantity_grams' => 200]]]]], $this->bearerFor($this->author))->assertCreated()->json('id');
        $this->postJson("/api/v1/clients/{$this->subscriber->id}/meal-plans/{$planId}/activate", [], $this->bearerFor($this->author))->assertSuccessful();

        // The patient moves to another nutritionist, so the author has none and may delete her account.
        $this->subscriber->forceFill(['nutritionist_id' => $this->other->id])->save();
        $this->patient->forceFill(['nutritionist_id' => $this->other->id])->save();

        $this->deleteJson('/api/v1/me/nutritionist-account', ['password' => 'password'], $this->bearerFor($this->author))->assertNoContent();

        $this->assertDatabaseHas('meal_plans', ['id' => $planId, 'subscriber_id' => $this->subscriber->id, 'created_by' => $this->admin->id]);

        $kept = Recipe::withoutGlobalScopes()->find($used['id']);
        $this->assertNotNull($kept, 'the recipe in use is kept');
        $this->assertSame($this->admin->id, $kept->nutritionist_id, 'held by the platform admin, read-only');
        $this->assertSame(1, $kept->ingredients()->count(), 'with its ingredients');
        $this->assertSame(['Cook.'], $kept->instructions);
        $this->assertNull(Recipe::withoutGlobalScopes()->find($unused['id']), 'an unused recipe goes with her');

        // Still read by the patient in the plan, and not editable by anyone.
        $this->getJson('/api/v1/me/meal-plan', $this->bearerFor($this->patient))->assertOk()
            ->assertJsonPath('meals.0.items.0.recipe.id', $used['id'])
            ->assertJsonPath('meals.0.items.0.recipe.instructions.0', 'Cook.');
        $this->putJson('/api/v1/recipes/'.$used['id'], ['name' => 'x', 'servings' => 1, 'ingredients' => [['food_id' => $kept->ingredients()->first()->food_id, 'quantity_g' => 1]]], $this->bearerFor($this->other))->assertNotFound();
    }

    public function test_without_a_platform_admin_to_hold_it_the_deletion_is_refused_and_nothing_is_lost(): void
    {
        $this->admin->delete();
        $used = $this->recipe('Zed used');
        $planId = $this->postJson("/api/v1/clients/{$this->subscriber->id}/meal-plans", ['meals' => [['name' => 'lunch', 'items' => [['food_id' => $used['food_id'], 'quantity_grams' => 200]]]]], $this->bearerFor($this->author))->assertCreated()->json('id');
        $this->subscriber->forceFill(['nutritionist_id' => $this->other->id])->save();

        $this->deleteJson('/api/v1/me/nutritionist-account', ['password' => 'password'], $this->bearerFor($this->author))
            ->assertStatus(409)->assertJsonPath('code', 'no_platform_holder');

        $this->assertModelExists($this->author);
        $this->assertDatabaseHas('meal_plans', ['id' => $planId]);
        $this->assertNotNull(Recipe::withoutGlobalScopes()->find($used['id']));
    }
}
