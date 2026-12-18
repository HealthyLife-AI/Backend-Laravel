<?php

namespace App\Http\Resources;

use App\Models\Recipe;
use App\Services\Recipes\RecipeNutrition;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Recipe */
class RecipeResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $computed = app(RecipeNutrition::class)->calculate($this->ingredients, (int) $this->servings, $this->cooked_weight_g);
        $kcal = array_column($computed['ingredients'], 'calories');

        return [
            'id' => $this->id,
            'food_id' => $this->food_id,
            'name' => $this->name,
            'has_photo' => $this->photo_path !== null,
            'servings' => $this->servings,
            'cooked_weight_g' => $this->cooked_weight_g,
            // Logged by grams only with a cooked weight; otherwise in servings only.
            'grams_loggable' => $computed['grams_loggable'],
            'instructions' => $this->instructions ?? [],
            'tags' => $this->tags ?? [],
            'version' => $this->version,
            'archived' => $this->archived_at !== null,
            'ingredients' => $this->ingredients->values()->map(fn ($line, $i) => [
                'id' => $line->id,
                'food_id' => $line->food_id,
                'name_ar' => $line->food?->name_ar,
                'name_en' => $line->food?->name_en,
                'quantity_g' => $line->quantity_g,
                'note' => $line->note,
                'calories' => $kcal[$i] ?? 0,
                'allergens' => $line->food?->allergens,
            ])->all(),
            'nutrition' => [
                'per_100g' => $computed['per_100g'],
                'per_serving' => $computed['per_serving'],
                'allergens' => $computed['allergens'],
                'unverified' => $computed['unverified'],
            ],
        ];
    }
}
