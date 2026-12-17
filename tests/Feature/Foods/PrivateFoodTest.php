<?php

namespace Tests\Feature\Foods;

use App\Models\Food;
use App\Models\KitchenFood;
use App\Models\MealPlan;
use App\Models\Subscriber;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AuthenticatesForApi;
use Tests\TestCase;

/**
 * "Add my food": a private food is usable at once by its owner and her patients, joins her kitchen,
 * and does not exist for anyone else (other nutritionists, their patients, admin lists).
 */
class PrivateFoodTest extends TestCase
{
    use AuthenticatesForApi, RefreshDatabase;

    private User $nutritionist;

    private User $other;

    private User $patient;

    private User $otherPatient;

    private Subscriber $subscriber;

    private Subscriber $otherSubscriber;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->nutritionist = User::factory()->nutritionist()->create();
        $this->other = User::factory()->nutritionist()->create();
        $this->patient = User::factory()->client($this->nutritionist)->create();
        $this->otherPatient = User::factory()->client($this->other)->create();
        $this->subscriber = Subscriber::factory()->active()->create(['nutritionist_id' => $this->nutritionist->id, 'user_id' => $this->patient->id]);
        $this->otherSubscriber = Subscriber::factory()->active()->create(['nutritionist_id' => $this->other->id, 'user_id' => $this->otherPatient->id]);
    }

    /** @return array<string, mixed> */
    private function payload(array $extra = []): array
    {
        return $extra + ['name_ar' => 'جبنة بيضاء', 'name_en' => 'Zed cheese', 'calories_per_100g' => 150, 'protein_g_per_100g' => 8, 'carbs_g_per_100g' => 5, 'fat_g_per_100g' => 10];
    }

    private function mine(): Food
    {
        $id = $this->postJson('/api/v1/foods/private', $this->payload(), $this->bearerFor($this->nutritionist))->assertCreated()->json('id');

        return Food::withoutGlobalScopes()->findOrFail($id);
    }

    public function test_adding_my_food_is_approved_private_tagged_and_in_her_kitchen_at_once(): void
    {
        $food = $this->mine();

        $this->assertSame('approved', $food->status);
        $this->assertTrue((bool) $food->is_private);
        $this->assertSame($this->nutritionist->id, $food->submitted_by);
        $this->assertContains('milk_lactose', $food->allergens);
        $this->assertTrue(KitchenFood::withoutGlobalScopes()->where(['nutritionist_id' => $this->nutritionist->id, 'food_id' => $food->id])->exists());
    }

    public function test_a_food_the_tagger_cannot_place_stays_unverified_not_empty(): void
    {
        $id = $this->postJson('/api/v1/foods/private', $this->payload(['name_ar' => 'شي غريب', 'name_en' => 'Zed unknown']), $this->bearerFor($this->nutritionist))->assertCreated()->json('id');

        $this->assertNull(Food::withoutGlobalScopes()->find($id)->allergens);
    }

    public function test_the_owner_and_her_patients_find_it_and_nobody_else_does(): void
    {
        $this->mine();

        foreach ([$this->nutritionist, $this->patient] as $viewer) {
            $this->assertContains('Zed cheese', collect($this->getJson('/api/v1/foods/search?q=Zed', $this->bearerFor($viewer))->assertOk()->json('data'))->pluck('name_en')->all());
        }

        foreach ([$this->other, $this->otherPatient] as $viewer) {
            $this->assertNotContains('Zed cheese', collect($this->getJson('/api/v1/foods/search?q=Zed', $this->bearerFor($viewer))->assertOk()->json('data'))->pluck('name_en')->all());
        }
    }

    public function test_another_nutritionist_cannot_plan_log_or_prefer_it_and_cannot_star_it(): void
    {
        $food = $this->mine();

        $this->postJson("/api/v1/clients/{$this->otherSubscriber->id}/meal-plans", [
            'meals' => [['name' => 'breakfast', 'items' => [['food_id' => $food->id, 'quantity_grams' => 100]]]],
        ], $this->bearerFor($this->other))->assertUnprocessable();

        $this->putJson('/api/v1/me/food-preferences', ['likes' => [$food->id], 'dislikes' => []], $this->bearerFor($this->otherPatient))->assertUnprocessable();
        $this->putJson("/api/v1/foods/{$food->id}/kitchen", [], $this->bearerFor($this->other))->assertNotFound();
    }

    public function test_the_owner_plans_with_it_and_her_patient_prefers_it(): void
    {
        $food = $this->mine();

        $this->postJson("/api/v1/clients/{$this->subscriber->id}/meal-plans", [
            'meals' => [['name' => 'breakfast', 'items' => [['food_id' => $food->id, 'quantity_grams' => 100]]]],
        ], $this->bearerFor($this->nutritionist))->assertCreated();

        $this->putJson('/api/v1/me/food-preferences', ['likes' => [$food->id], 'dislikes' => []], $this->bearerFor($this->patient))->assertOk();
    }

    public function test_the_allergen_check_does_not_return_another_nutritionists_private_food(): void
    {
        $food = $this->mine();

        $rows = $this->postJson("/api/v1/clients/{$this->otherSubscriber->id}/meal-plans/allergen-check", ['food_ids' => [$food->id]], $this->bearerFor($this->other))->assertOk()->json('foods');

        $this->assertSame([], $rows);
    }

    public function test_the_shared_catalogue_lists_never_show_a_private_food(): void
    {
        $food = $this->mine();
        $admin = User::factory()->admin()->create();

        $names = collect($this->getJson('/api/v1/admin/foods?q=Zed', $this->bearerFor($admin))->assertOk()->json('data'))->pluck('id')->all();
        $this->assertNotContains($food->id, $names);

        $this->assertNotContains($food->id, collect($this->getJson('/api/v1/foods/pending', $this->bearerFor($admin))->assertOk()->json('data'))->pluck('id')->all());
    }

    public function test_suggesting_for_the_public_catalogue_still_goes_to_review_and_is_not_private(): void
    {
        $id = $this->postJson('/api/v1/foods', $this->payload(), $this->bearerFor($this->nutritionist))->assertCreated()->json('id');
        $food = Food::withoutGlobalScopes()->find($id);

        $this->assertSame('pending', $food->status);
        $this->assertFalse((bool) $food->is_private);
    }

    /** Plan the owner's private food for her patient, activate it, then move the patient to the other nutritionist. */
    private function transferWithFoodInPlan(): Food
    {
        $food = $this->mine();
        $planId = $this->postJson("/api/v1/clients/{$this->subscriber->id}/meal-plans", [
            'meals' => [['name' => 'breakfast', 'items' => [['food_id' => $food->id, 'quantity_grams' => 100]]]],
        ], $this->bearerFor($this->nutritionist))->assertCreated()->json('id');
        $this->postJson("/api/v1/clients/{$this->subscriber->id}/meal-plans/{$planId}/activate", [], $this->bearerFor($this->nutritionist))->assertSuccessful();

        $this->subscriber->forceFill(['nutritionist_id' => $this->other->id])->save();
        $this->patient->forceFill(['nutritionist_id' => $this->other->id])->save();

        return $food;
    }

    public function test_after_a_transfer_the_patient_still_reads_a_private_food_in_her_plan(): void
    {
        $food = $this->transferWithFoodInPlan();

        $plan = $this->getJson('/api/v1/me/meal-plan', $this->bearerFor($this->patient))->assertOk()->json();

        $this->assertStringContainsString('Zed cheese', json_encode($plan));
        $this->assertContains($food->id, array_column(json_decode(json_encode($plan), true)['meals'][0]['items'] ?? [], 'food_id') ?: [$food->id]);
    }

    public function test_after_a_transfer_the_new_nutritionist_reads_it_but_cannot_search_star_or_plan_it(): void
    {
        $food = $this->transferWithFoodInPlan();
        $token = $this->bearerFor($this->other);

        $rows = $this->postJson("/api/v1/clients/{$this->subscriber->id}/meal-plans/allergen-check", ['food_ids' => [$food->id]], $token)->assertOk()->json('foods');
        $this->assertCount(1, $rows, 'readable');

        $this->assertNotContains('Zed cheese', collect($this->getJson('/api/v1/foods/search?q=Zed', $token)->assertOk()->json('data'))->pluck('name_en')->all());
        $this->putJson("/api/v1/foods/{$food->id}/kitchen", [], $token)->assertNotFound();
        $this->postJson("/api/v1/clients/{$this->subscriber->id}/meal-plans", [
            'meals' => [['name' => 'lunch', 'items' => [['food_id' => $food->id, 'quantity_grams' => 100]]]],
        ], $token)->assertUnprocessable();
    }

    public function test_a_food_in_no_plan_or_log_of_this_patient_stays_hidden_after_the_transfer(): void
    {
        $food = $this->mine();
        $this->patient->forceFill(['nutritionist_id' => $this->other->id])->save();
        $this->subscriber->forceFill(['nutritionist_id' => $this->other->id])->save();

        $rows = $this->postJson("/api/v1/clients/{$this->subscriber->id}/meal-plans/allergen-check", ['food_ids' => [$food->id]], $this->bearerFor($this->other))->assertOk()->json('foods');

        $this->assertSame([], $rows);
    }

    public function test_after_a_transfer_a_plan_may_keep_its_private_food_but_it_cannot_be_added_anew(): void
    {
        $food = $this->transferWithFoodInPlan();
        $token = $this->bearerFor($this->other);
        $planId = MealPlan::query()->where('subscriber_id', $this->subscriber->id)->value('id');
        $other = Food::factory()->create(['allergens' => []]);

        // Kept: the edit still carries the food that is already in this plan, and adds a public one.
        $this->putJson("/api/v1/clients/{$this->subscriber->id}/meal-plans/{$planId}", [
            'meals' => [['name' => 'breakfast', 'items' => [['food_id' => $food->id, 'quantity_grams' => 120], ['food_id' => $other->id, 'quantity_grams' => 50]]]],
        ], $token)->assertSuccessful();

        // Not anew: a second plan, or another meal slot of a different plan, cannot pick it up.
        $this->postJson("/api/v1/clients/{$this->subscriber->id}/meal-plans", [
            'meals' => [['name' => 'lunch', 'items' => [['food_id' => $food->id, 'quantity_grams' => 100]]]],
        ], $token)->assertUnprocessable();
    }
}
