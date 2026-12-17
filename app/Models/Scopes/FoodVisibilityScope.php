<?php

namespace App\Models\Scopes;

use App\Support\Kitchen;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

/**
 * A private food (foods.is_private) exists only for the nutritionist who added it and her patients.
 * Nutritionists and patients see the shared catalogue plus their own nutritionist's private foods, and (read-only)
 * a private food already in a plan or meal log of one of their patients, which a transfer of the patient must not
 * hide. Only the owner can start using one (Food::scopeUsable). Admin and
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

        $foodId = $model->qualifyColumn('id');
        // Readable (not usable) after a transfer: a food already in a plan or meal log of a patient who is
        // the viewer, or is currently the viewer nutritionist's.
        $seen = fn ($subscribers) => $user->hasRole('nutritionist')
            ? $subscribers->where('subscribers.nutritionist_id', $user->id)
            : $subscribers->where('subscribers.user_id', $user->id);

        $builder->where(function (Builder $q) use ($model, $owner, $foodId, $seen) {
            $q->where($model->qualifyColumn('is_private'), false);

            if ($owner !== null) {
                $q->orWhere($model->qualifyColumn('submitted_by'), $owner);
            }

            $q->orWhereExists(fn ($e) => $seen($e->selectRaw('1')->from('meal_items')
                ->join('meals', 'meals.id', '=', 'meal_items.meal_id')
                ->join('meal_plans', 'meal_plans.id', '=', 'meals.meal_plan_id')
                ->join('subscribers', 'subscribers.id', '=', 'meal_plans.subscriber_id')
                ->whereColumn('meal_items.food_id', $foodId)))
                ->orWhereExists(fn ($e) => $seen($e->selectRaw('1')->from('meal_logs')
                    ->join('subscribers', 'subscribers.id', '=', 'meal_logs.subscriber_id')
                    ->whereColumn('meal_logs.food_id', $foodId)));
        });
    }
}
