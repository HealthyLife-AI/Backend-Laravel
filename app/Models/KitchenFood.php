<?php

namespace App\Models;

use App\Models\Concerns\BelongsToNutritionist;
use Database\Factories\KitchenFoodFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A food in a nutritionist's kitchen («مطبخي»). Under the isolation scope: a nutritionist sees her own rows,
 * her patients see hers, nobody sees another nutritionist's.
 */
class KitchenFood extends Model
{
    /** @use HasFactory<KitchenFoodFactory> */
    use BelongsToNutritionist, HasFactory;

    protected $table = 'nutritionist_kitchen_foods';

    protected $fillable = ['nutritionist_id', 'food_id'];

    public function food(): BelongsTo
    {
        return $this->belongsTo(Food::class);
    }
}
