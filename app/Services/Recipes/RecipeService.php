<?php

namespace App\Services\Recipes;

use App\Models\Food;
use App\Models\KitchenFood;
use App\Models\MealPlan;
use App\Models\Recipe;
use App\Models\User;
use App\Services\MealPlans\AllergenConflictService;
use App\Services\MealPlans\MealPlanService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Saves a recipe and keeps its private food in step: the food carries the per-100 g values and the allergen union
 * computed from the ingredients (RecipeNutrition), so plans, logs and search treat the recipe like any food.
 */
class RecipeService
{
    public function __construct(private RecipeNutrition $nutrition, private AllergenConflictService $allergens, private MealPlanService $plans) {}

    /**
     * @param  array{name: string, servings: int, cooked_weight_g?: float|null, instructions?: list<string>|null, tags?: list<string>|null, ingredients: list<array{food_id: int, quantity_g: float, note?: string|null}>}  $data
     */
    public function save(User $owner, ?Recipe $recipe, array $data): Recipe
    {
        return DB::transaction(function () use ($owner, $recipe, $data) {
            $recipe ??= new Recipe(['nutritionist_id' => $owner->id]);

            if ($recipe->exists && $this->isInUse($recipe)) {
                $recipe = $this->startNewVersion($recipe);
            }

            $recipe->fill([
                'name' => $data['name'],
                'servings' => $data['servings'],
                'cooked_weight_g' => $data['cooked_weight_g'] ?? null,
                'instructions' => array_values($data['instructions'] ?? []),
                'tags' => array_values($data['tags'] ?? []),
            ]);

            // The food row first (a new recipe needs its id), then the ingredients, then the computed values.
            $food = $recipe->food ?? Food::create([
                'source' => 'nutritionist',
                'status' => 'approved',
                'is_private' => true,
                'submitted_by' => $owner->id,
                'name_en' => $data['name'],
                'calories_per_100g' => 0,
                'protein_g_per_100g' => 0,
                'carbs_g_per_100g' => 0,
                'fat_g_per_100g' => 0,
                // Non-null so the tagger does not run: the allergens are computed below.
                'allergens' => [],
            ]);

            $recipe->food_id = $food->id;
            $recipe->save();

            $recipe->ingredients()->delete();
            foreach (array_values($data['ingredients']) as $i => $line) {
                $recipe->ingredients()->create(['food_id' => $line['food_id'], 'quantity_g' => $line['quantity_g'], 'note' => $line['note'] ?? null, 'sort_order' => $i]);
            }

            $recipe->load('ingredients.food');
            $computed = $this->nutrition->calculate($recipe->ingredients, (int) $recipe->servings, $recipe->cooked_weight_g);
            $arabic = preg_match('/\p{Arabic}/u', $data['name']) === 1;

            $food->forceFill([
                'name_ar' => $arabic ? $data['name'] : null,
                'name_en' => $arabic ? null : $data['name'],
                'calories_per_100g' => $computed['per_100g']['calories'],
                'protein_g_per_100g' => $computed['per_100g']['protein_g'],
                'carbs_g_per_100g' => $computed['per_100g']['carbs_g'],
                'fat_g_per_100g' => $computed['per_100g']['fat_g'],
                'fiber_g_per_100g' => $computed['per_100g']['fiber_g'],
                // null = unverified (one ingredient is), never an empty list.
                'allergens' => $computed['allergens'],
            ])->save();

            KitchenFood::query()->firstOrCreate(['nutritionist_id' => $owner->id, 'food_id' => $food->id]);

            return $recipe->load('food', 'ingredients.food');
        });
    }

    /** True when a plan or a meal log already uses the recipe's food: editing it in place would rewrite what they show. */
    public function isInUse(Recipe $recipe): bool
    {
        return DB::table('meal_items')->where('food_id', $recipe->food_id)->exists()
            || DB::table('meal_logs')->where('food_id', $recipe->food_id)->exists();
    }

    /**
     * An edit to a recipe that is in use becomes a new version: a new recipe and a new food, chained by
     * previous_recipe_id. The old version is archived and its food stays, so existing plans and logs are unchanged
     * until she chooses to update them (updatePlans).
     */
    private function startNewVersion(Recipe $old): Recipe
    {
        $old->forceFill(['archived_at' => now()])->save();
        KitchenFood::query()->where('nutritionist_id', $old->nutritionist_id)->where('food_id', $old->food_id)->delete();

        $new = new Recipe([
            'nutritionist_id' => $old->nutritionist_id,
            'version' => $old->version + 1,
            'previous_recipe_id' => $old->id,
        ]);

        if ($old->photo_path !== null) {
            $copy = 'recipes/'.bin2hex(random_bytes(8)).'.jpg';
            Storage::disk('recipes')->copy($old->photo_path, $copy);
            $new->photo_path = $copy;
        }

        return $new;
    }

    /**
     * Points the plans that still use an older version of this recipe at this one. Each plan with a patient is
     * re-checked against that patient's allergies: if nothing new appears, the acknowledgement is refreshed; if the
     * edit added a conflict nobody acknowledged, the plan is left needing review and reported.
     *
     * @return array{updated: int, needs_review: list<array{meal_plan_id: int, subscriber_id: int|null}>}
     */
    public function updatePlans(Recipe $recipe, User $by): array
    {
        $oldFoodIds = [];
        for ($p = $recipe->previous; $p !== null; $p = $p->previous) {
            $oldFoodIds[] = $p->food_id;
        }

        $planIds = DB::table('meal_items')
            ->join('meals', 'meals.id', '=', 'meal_items.meal_id')
            ->join('meal_plans', 'meal_plans.id', '=', 'meals.meal_plan_id')
            ->whereIn('meal_items.food_id', $oldFoodIds)
            ->whereIn('meal_plans.status', ['draft', 'active'])
            ->distinct()->pluck('meals.meal_plan_id')->all();

        $review = [];

        DB::transaction(function () use ($planIds, $oldFoodIds, $recipe, $by, &$review) {
            DB::table('meal_items')->whereIn('food_id', $oldFoodIds)
                ->whereIn('meal_id', DB::table('meals')->whereIn('meal_plan_id', $planIds)->select('id'))
                ->update(['food_id' => $recipe->food_id]);

            foreach (MealPlan::query()->whereIn('id', $planIds)->with('subscriber')->get() as $plan) {
                if ($plan->subscriber === null) {
                    continue;
                }
                $check = $this->allergens->forPlan($plan->fresh(), $plan->subscriber);
                if ($this->allergens->hasNewUnacknowledged($plan, $check['conflicts'])) {
                    $review[] = ['meal_plan_id' => $plan->id, 'subscriber_id' => $plan->subscriber_id];
                } elseif ($plan->status === 'active' && $plan->allergen_ack_at !== null) {
                    $this->plans->recordAllergenAcknowledgement($plan, $by, $check['conflicts']);
                }
            }
        });

        return ['updated' => count($planIds), 'needs_review' => $review];
    }
}
