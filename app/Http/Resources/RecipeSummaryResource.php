<?php

namespace App\Http\Resources;

use App\Models\Recipe;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A recipe as a plan item shows it to whoever may see the plan (the patient included): the steps and the
 * ingredients, without the nutritionist's own fields. Read through the item's food, so a patient keeps seeing it
 * after a transfer for as long as the food is in their plan or logs.
 *
 * @mixin Recipe
 */
class RecipeSummaryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'servings' => $this->servings,
            'cooked_weight_g' => $this->cooked_weight_g,
            'grams_loggable' => $this->isLoggableByGrams(),
            'instructions' => $this->instructions ?? [],
            'photo_url' => $this->photo_path !== null ? route('foods.recipe-photo', $this->food_id) : null,
            'ingredients' => $this->ingredients->map(fn ($line) => [
                'name_ar' => $line->food?->name_ar,
                'name_en' => $line->food?->name_en,
                'quantity_g' => (float) $line->quantity_g,
                'note' => $line->note,
            ])->values()->all(),
        ];
    }
}
