<?php

namespace App\Http\Requests\Recipes;

use App\Models\Food;
use App\Models\Recipe;
use Illuminate\Foundation\Http\FormRequest;

/** Create or replace a recipe (the same body for both: edited as a whole). */
class StoreRecipeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $own = $this->route('recipe');
        $ownFoodId = $own instanceof Recipe ? $own->food_id : null;

        return [
            'name' => ['required', 'string', 'max:255'],
            'servings' => ['required', 'integer', 'between:1,50'],
            'cooked_weight_g' => ['nullable', 'numeric', 'min:1', 'max:20000'],
            'instructions' => ['nullable', 'array', 'max:30'],
            'instructions.*' => ['string', 'max:500'],
            'tags' => ['nullable', 'array', 'max:10'],
            'tags.*' => ['string', 'max:40'],
            'ingredients' => ['required', 'array', 'min:1', 'max:40'],
            'ingredients.*.food_id' => ['required', 'integer', Food::usableRule(), $ownFoodId === null ? 'distinct' : 'not_in:'.$ownFoodId],
            'ingredients.*.quantity_g' => ['required', 'numeric', 'min:0.1', 'max:5000'],
            'ingredients.*.note' => ['nullable', 'string', 'max:255'],
        ];
    }
}
