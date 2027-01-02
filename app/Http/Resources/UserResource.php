<?php

namespace App\Http\Resources;

use App\Models\User;
use App\Support\RegionalCountry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'role' => $this->getRoleNames()->first(),
            'nutritionist_id' => $this->nutritionist_id,
            'avatar_url' => $this->avatar_url,
            // The mobile client app needs its own subscriber id to call
            // clients/{subscriber}/adherence and .../progress (both held
            // by `progress.view`, which client and nutritionist share —
            // see RolesAndPermissionsSeeder). Before this, the ONLY place
            // that id surfaced at all was embedded in GET /me/meal-plan's
            // response, which doesn't exist for a client with no plan yet
            // (204 No Content) — a client role with no plan had no way to
            // reach either endpoint. null for a nutritionist (no
            // Subscriber row of their own).
            'subscriber_id' => $this->subscriberProfile?->id,
            // Patient app only: the patient's own gender (from their health
            // profile), which decides how the app addresses them. null when
            // no health profile has been filled in yet. Absent for
            // nutritionists and admins.
            // A nutritionist's country (read-only for them: only an admin sets it).
            $this->mergeWhen($this->hasRole('nutritionist'), fn () => [
                'country' => $this->country ?: RegionalCountry::default(),
                // The clinic's own zone; null until one is known.
                'timezone' => $this->timezone,
                // BE-17: for the dashboard's "confirm your e-mail" banner.
                'email_verified' => $this->email_verified_at !== null,
                'email_verification_required' => $this->needsEmailVerification(),
            ]),
            $this->mergeWhen($this->hasRole('client'), fn () => [
                'gender' => $this->subscriberProfile?->healthProfile?->gender,
                // The patient's own code (e.g. PT-104), shown on the app's account screen.
                'patient_code' => $this->subscriberProfile?->code,
                // What the patient signs in with (null for patients added before usernames).
                'username' => $this->username,
                // True while the patient still uses the password the system
                // generated: the app shows a gentle "change your password" reminder.
                'password_is_temporary' => (bool) $this->password_is_temporary,
            ]),
        ];
    }
}
