<?php

namespace App\Models\Scopes;

use App\Support\Kitchen;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

/**
 * A private food (foods.is_private) exists only for the nutritionist who added it and her patients.
 * Nutritionists and patients see the shared catalogue plus their own nutritionist's private foods; admin and
 * code running without a user are not narrowed (they list the shared catalogue with Food::public()).
 */
class FoodVisibilityScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $user = Auth::user();

        if ($user === null || $user->hasRole('admin')) {
            return;
        }

        $owner = Kitchen::ownerId($user);

        $builder->where(function (Builder $q) use ($model, $owner) {
            $q->where($model->qualifyColumn('is_private'), false);

            if ($owner !== null) {
                $q->orWhere($model->qualifyColumn('submitted_by'), $owner);
            }
        });
    }
}
