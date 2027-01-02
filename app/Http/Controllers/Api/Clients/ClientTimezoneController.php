<?php

namespace App\Http\Controllers\Api\Clients;

use App\Http\Controllers\Controller;
use App\Models\NotificationPreference;
use App\Models\Subscriber;
use App\Models\User;
use App\Support\ClinicDay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * X-01 (audit §10b): the zone a patient's days are cut in. The nutritionist sees every
 * source (her override, the patient's phone, her clinic) and which one is in use, and may
 * set or clear the override. Another nutritionist's patient is a 404.
 */
class ClientTimezoneController extends Controller
{
    public function show(Subscriber $subscriber): JsonResponse
    {
        abort_unless($subscriber->belongsToCaller(), 404);

        return response()->json($this->present($subscriber));
    }

    public function update(Subscriber $subscriber, Request $request): JsonResponse
    {
        abort_unless($subscriber->belongsToCaller(), 404);

        if ($request->has('timezone')) {
            $request->merge(['timezone' => ClinicDay::nameOfToday($request->input('timezone'))]);
        }

        $data = $request->validate([
            'timezone' => ['present', 'nullable', 'string', 'timezone:all'],
        ]);

        $subscriber->forceFill(['timezone' => $data['timezone']])->save();

        return response()->json($this->present($subscriber));
    }

    /** @return array{timezone: ?string, phone_timezone: ?string, clinic_timezone: ?string, effective_timezone: string} */
    private function present(Subscriber $subscriber): array
    {
        return [
            'timezone' => $subscriber->timezone,
            'phone_timezone' => NotificationPreference::query()->where('user_id', $subscriber->user_id)->value('timezone'),
            'clinic_timezone' => User::query()->whereKey($subscriber->nutritionist_id)->value('timezone'),
            'effective_timezone' => ClinicDay::zoneFor($subscriber),
        ];
    }
}
