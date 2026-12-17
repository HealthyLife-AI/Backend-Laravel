<?php

namespace Database\Factories;

use App\Models\Food;
use App\Models\Recipe;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Recipe> */
class RecipeFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'nutritionist_id' => User::factory()->nutritionist(),
            'food_id' => fn (array $attributes) => Food::factory()->create([
                'is_private' => true,
                'submitted_by' => $attributes['nutritionist_id'],
                'source' => 'nutritionist',
                'name_en' => $attributes['name'],
            ])->id,
            'name' => fake()->unique()->words(3, true),
            'servings' => 2,
            'cooked_weight_g' => null,
            'instructions' => ['Chop.', 'Cook.'],
            'tags' => [],
            'version' => 1,
        ];
    }
}
