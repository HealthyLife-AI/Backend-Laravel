<?php

namespace Tests\Unit\Recipes;

use App\Models\Food;
use App\Models\RecipeIngredient;
use App\Services\Recipes\RecipeNutrition;
use PHPUnit\Framework\TestCase;

/** The recipe maths: per-100 g and per-serving values from the ingredients, and the allergen union. */
class RecipeNutritionTest extends TestCase
{
    /** @param  list<string>|null  $allergens */
    private function line(float $kcal, float $protein, float $carbs, float $fat, ?float $fiber, float $grams, ?array $allergens = []): RecipeIngredient
    {
        $food = new Food(['calories_per_100g' => $kcal, 'protein_g_per_100g' => $protein, 'carbs_g_per_100g' => $carbs, 'fat_g_per_100g' => $fat, 'fiber_g_per_100g' => $fiber]);
        $food->setRawAttributes(array_merge($food->getAttributes(), ['allergens' => $allergens === null ? null : json_encode($allergens)]));
        $food->id = random_int(1, 9999);

        $line = new RecipeIngredient(['quantity_g' => $grams]);
        $line->setRelation('food', $food);

        return $line;
    }

    public function test_the_per_100g_values_are_the_ingredient_totals_over_the_raw_weight_when_nothing_was_weighed_cooked(): void
    {
        // 200 g rice (130 kcal/100 g) + 100 g chicken (165 kcal/100 g) = 425 kcal over 300 g.
        $result = (new RecipeNutrition)->calculate([
            $this->line(130, 2.7, 28, 0.3, 0.4, 200),
            $this->line(165, 31, 0, 3.6, null, 100),
        ], servings: 2, cookedWeightG: null);

        $this->assertSame(300.0, $result['basis_g']);
        $this->assertEquals(141.7, $result['per_100g']['calories']);
        $this->assertEquals(212.5, $result['per_serving']['calories']);
        $this->assertEquals(18.2, $result['per_serving']['protein_g']);
        $this->assertFalse($result['grams_loggable']);
    }

    public function test_a_cooked_weight_changes_the_per_100g_basis_but_not_the_per_serving_values(): void
    {
        $lines = [$this->line(130, 2.7, 28, 0.3, 0.4, 200), $this->line(165, 31, 0, 3.6, null, 100)];

        $raw = (new RecipeNutrition)->calculate($lines, 2, null);
        $cooked = (new RecipeNutrition)->calculate($lines, 2, 500.0);

        $this->assertSame(500.0, $cooked['basis_g']);
        $this->assertEquals(85.0, $cooked['per_100g']['calories']);
        $this->assertEquals($raw['per_serving']['calories'], $cooked['per_serving']['calories']);
        $this->assertTrue($cooked['grams_loggable']);
    }

    public function test_each_ingredient_reports_its_own_kcal(): void
    {
        $result = (new RecipeNutrition)->calculate([$this->line(130, 0, 0, 0, 0, 200), $this->line(50, 0, 0, 0, 0, 30)], 1, null);

        $this->assertEquals([260.0, 15.0], array_column($result['ingredients'], 'calories'));
    }

    public function test_the_allergens_are_the_union_and_one_unknown_ingredient_makes_the_recipe_unverified(): void
    {
        $known = (new RecipeNutrition)->calculate([$this->line(100, 0, 0, 0, 0, 100, ['sesame']), $this->line(100, 0, 0, 0, 0, 100, ['egg', 'sesame'])], 1, null);
        $this->assertSame(['egg', 'sesame'], $known['allergens']);
        $this->assertFalse($known['unverified']);

        $unknown = (new RecipeNutrition)->calculate([$this->line(100, 0, 0, 0, 0, 100, ['sesame']), $this->line(100, 0, 0, 0, 0, 100, null)], 1, null);
        $this->assertNull($unknown['allergens'], 'null, never []');
        $this->assertTrue($unknown['unverified']);
    }

    public function test_an_empty_recipe_is_all_zero_and_one_serving_at_least(): void
    {
        $result = (new RecipeNutrition)->calculate([], 0, null);

        $this->assertSame(0.0, $result['per_100g']['calories']);
        $this->assertSame(0.0, $result['per_serving']['calories']);
        $this->assertSame([], $result['allergens']);
    }
}
