<?php

namespace App\Models;

use Database\Factories\RecipeIngredientFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One ingredient line of a recipe: a food and a quantity in grams. Reached only through its recipe. */
class RecipeIngredient extends Model
{
    /** @use HasFactory<RecipeIngredientFactory> */
    use HasFactory;

    protected $fillable = ['recipe_id', 'food_id', 'quantity_g', 'note', 'sort_order'];

    protected function casts(): array
    {
        return ['quantity_g' => 'float', 'sort_order' => 'integer'];
    }

    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class);
    }

    public function food(): BelongsTo
    {
        // Without the visibility scope: a patient reading the recipe in their plan must see the ingredient names, private ones included.
        return $this->belongsTo(Food::class)->withoutGlobalScopes();
    }
}
