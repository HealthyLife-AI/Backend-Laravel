<?php

namespace App\Http\Controllers\Api\Account;

use App\Exceptions\ApiCodeException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Account\DeleteNutritionistAccountRequest;
use App\Models\Subscriber;
use Illuminate\Http\Response;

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

        $user->delete();

        return response()->noContent();
    }
}
