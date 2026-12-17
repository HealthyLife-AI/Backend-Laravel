<?php

namespace Database\Factories;

use App\Models\Food;
use App\Models\Recipe;
use App\Models\RecipeIngredient;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<RecipeIngredient> */
class RecipeIngredientFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'recipe_id' => Recipe::factory(),
            'food_id' => Food::factory(),
            'quantity_g' => fake()->numberBetween(20, 300),
            'note' => null,
            'sort_order' => 0,
        ];
    }
}
