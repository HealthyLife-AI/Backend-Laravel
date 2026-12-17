<?php

namespace App\Services\Recipes;

use App\Models\RecipeIngredient;

/**
 * The recipe maths, in one place. Values come from the ingredients, never typed by hand:
 *  - per serving = ingredient totals / servings (the cooked weight does not change it);
 *  - per 100 g = ingredient totals over the cooked weight when it is known, else over the raw ingredient weight;
 *  - allergens = the union of the ingredients'; ONE ingredient with unknown (null) allergens makes the recipe
 *    unverified (null), never an empty list.
 */
class RecipeNutrition
{
    private const FIELDS = ['calories' => 'calories_per_100g', 'protein_g' => 'protein_g_per_100g', 'carbs_g' => 'carbs_g_per_100g', 'fat_g' => 'fat_g_per_100g', 'fiber_g' => 'fiber_g_per_100g'];

    /**
     * @param  iterable<RecipeIngredient>  $ingredients  each with its `food` loaded
     * @return array{
     *     basis_g: float,
     *     per_100g: array<string, float>,
     *     per_serving: array<string, float>,
     *     allergens: list<string>|null,
     *     unverified: bool,
     *     grams_loggable: bool,
     *     ingredients: list<array{food_id: int, quantity_g: float, calories: float}>
     * }
     */
    public function calculate(iterable $ingredients, int $servings, ?float $cookedWeightG): array
    {
        $servings = max(1, $servings);
        $totals = array_fill_keys(array_keys(self::FIELDS), 0.0);
        $rawWeight = 0.0;
        $allergens = [];
        $unverified = false;
        $lines = [];

        foreach ($ingredients as $line) {
            $food = $line->food;
            $grams = (float) $line->quantity_g;
            $rawWeight += $grams;

            foreach (self::FIELDS as $key => $column) {
                $totals[$key] += (float) $food->getAttribute($column) * $grams / 100;
            }

            $lines[] = ['food_id' => (int) $food->id, 'quantity_g' => $grams, 'calories' => round((float) $food->calories_per_100g * $grams / 100, 1)];

            if ($food->allergens === null) {
                $unverified = true;
            } else {
                $allergens = array_merge($allergens, $food->allergens);
            }
        }

        $gramsLoggable = $cookedWeightG !== null && $cookedWeightG > 0;
        $basis = $gramsLoggable ? $cookedWeightG : $rawWeight;
        $allergens = array_values(array_unique($allergens));
        sort($allergens);

        return [
            'basis_g' => (float) $basis,
            'per_100g' => array_map(fn (float $total) => $basis > 0 ? round($total / $basis * 100, 1) : 0.0, $totals),
            'per_serving' => array_map(fn (float $total) => round($total / $servings, 1), $totals),
            'allergens' => $unverified ? null : $allergens,
            'unverified' => $unverified,
            'grams_loggable' => $gramsLoggable,
            'ingredients' => $lines,
        ];
    }
}
