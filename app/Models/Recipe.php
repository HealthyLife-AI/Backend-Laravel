<?php

namespace App\Models;

use App\Models\Concerns\BelongsToNutritionist;
use Database\Factories\RecipeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A dish a nutritionist builds from ingredients. Under the isolation scope. Its `food` is a private food whose
 * per-100 g values are computed from the ingredients (RecipeNutrition); editing a recipe that plans use makes a
 * new version (`previous_recipe_id`), so what a patient was told does not change under them.
 *
 * @property list<string>|null $instructions
 * @property list<string>|null $tags
 */
class Recipe extends Model
{
    /** @use HasFactory<RecipeFactory> */
    use BelongsToNutritionist, HasFactory;

    protected $fillable = ['food_id', 'nutritionist_id', 'name', 'photo_path', 'servings', 'cooked_weight_g', 'instructions', 'tags', 'version', 'previous_recipe_id', 'archived_at'];

    protected function casts(): array
    {
        return [
            'instructions' => 'array',
            'tags' => 'array',
            'cooked_weight_g' => 'float',
            'servings' => 'integer',
            'version' => 'integer',
            'archived_at' => 'datetime',
        ];
    }

    public function food(): BelongsTo
    {
        return $this->belongsTo(Food::class);
    }

    public function ingredients(): HasMany
    {
        return $this->hasMany(RecipeIngredient::class)->orderBy('sort_order')->orderBy('id');
    }

    public function previous(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_recipe_id');
    }

    /**
     * One serving in grams of the recipe's own basis (the cooked weight when known, else the raw ingredient total):
     * the basis the per-100 g values of its food are computed on, so servings convert to a log without a cooked weight.
     */
    public function servingGrams(): float
    {
        $basis = $this->isLoggableByGrams()
            ? (float) $this->cooked_weight_g
            : (float) ($this->relationLoaded('ingredients') ? $this->ingredients->sum('quantity_g') : $this->ingredients()->sum('quantity_g'));

        return round($basis / max(1, (int) $this->servings), 1);
    }

    /** A recipe is logged by grams only when its cooked weight is known; otherwise in servings only. */
    public function isLoggableByGrams(): bool
    {
        return $this->cooked_weight_g !== null && $this->cooked_weight_g > 0;
    }
}
