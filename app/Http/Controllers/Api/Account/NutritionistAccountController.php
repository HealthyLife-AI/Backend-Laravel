<?php

namespace App\Http\Controllers\Api\Account;

use App\Exceptions\ApiCodeException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Account\DeleteNutritionistAccountRequest;
use App\Models\MealPlan;
use App\Models\Recipe;
use App\Models\Subscriber;
use App\Models\User;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * FE-14: a nutritionist deleting her own account from the dashboard's settings.
 *
 * Her patients' records are never deleted as a side effect: while she has any patient,
 * active or archived, the request is refused (409 `nutritionist_has_patients`, with the
 * count) and she deletes them first from each patient's page, which also purges their
 * report files. With none left, her user row is deleted and everything that is hers
 * cascades with it (profile, sessions, appointments, templates, notices).
 *
 * An admin account is refused (409 `admin_account`): the platform must not lose its
 * admin through a settings button.
 */
class NutritionistAccountController extends Controller
{
    public function destroy(DeleteNutritionistAccountRequest $request): Response
    {
        $user = $request->user();

        if ($user->hasRole('admin')) {
            throw new ApiCodeException('An admin account cannot be deleted from settings.', 'admin_account', 409);
        }

        $patients = Subscriber::withoutGlobalScopes()->where('nutritionist_id', $user->id)->count();

        if ($patients > 0) {
            throw new ApiCodeException('Delete your patients first.', 'nutritionist_has_patients', 409, ['patients' => $patients]);
        }

        DB::transaction(function () use ($user) {
            // Her templates go with her.
            MealPlan::withoutGlobalScopes()->where('is_template', true)->where('created_by', $user->id)->get()->each->delete();

            // Her recipes go with her unless a plan item or a meal log still uses them.
            $unused = Recipe::withoutGlobalScopes()->where('nutritionist_id', $user->id)
                ->whereNotIn('food_id', DB::table('meal_items')->select('food_id'))
                ->whereNotIn('food_id', DB::table('meal_logs')->select('food_id'));
            $unused->get()->each->delete();

            // What patients still use stays. The foreign keys cascade on her row, so ownership of record moves to the
            // platform admin: no nutritionist's scope matches it and the admin has no recipe routes, so it is read-only.
            $inUse = Recipe::withoutGlobalScopes()->where('nutritionist_id', $user->id);
            $plans = MealPlan::withoutGlobalScopes()->where('is_template', false)->where('created_by', $user->id);

            if ($inUse->exists() || $plans->exists()) {
                $holder = User::role('admin')->orderBy('id')->value('id');

                if ($holder === null) {
                    throw new ApiCodeException('There is no platform account to keep what your patients still use. Contact support.', 'no_platform_holder', 409);
                }

                $inUse->update(['nutritionist_id' => $holder]);
                $plans->update(['created_by' => $holder]);
            }

            $user->delete();
        });

        return response()->noContent();
    }
}
