<?php

namespace Database\Factories;

use App\Models\Food;
use App\Models\KitchenFood;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<KitchenFood>
 */
class KitchenFoodFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'nutritionist_id' => User::factory()->nutritionist(),
            'food_id' => Food::factory(),
        ];
    }
}
