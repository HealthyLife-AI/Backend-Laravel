<?php

namespace App\Services\Recipes;

use App\Models\Food;
use App\Models\KitchenFood;
use App\Models\Recipe;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Saves a recipe and keeps its private food in step: the food carries the per-100 g values and the allergen union
 * computed from the ingredients (RecipeNutrition), so plans, logs and search treat the recipe like any food.
 */
class RecipeService
{
    public function __construct(private RecipeNutrition $nutrition) {}

    /**
     * @param  array{name: string, servings: int, cooked_weight_g?: float|null, instructions?: list<string>|null, tags?: list<string>|null, ingredients: list<array{food_id: int, quantity_g: float, note?: string|null}>}  $data
     */
    public function save(User $owner, ?Recipe $recipe, array $data): Recipe
    {
        return DB::transaction(function () use ($owner, $recipe, $data) {
            $recipe ??= new Recipe(['nutritionist_id' => $owner->id]);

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
}
