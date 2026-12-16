<?php

namespace App\Http\Resources;

use App\Models\NutritionistProfile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin NutritionistProfile
 */
class NutritionistProfileResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'specialty' => $this->specialty,
            'clinic_name' => $this->clinic_name,
            'gender' => $this->gender,
            'whatsapp_number' => $this->whatsapp_number,
            'reply_hours' => $this->reply_hours,
            'bio' => $this->bio,
            // Readable but not writable (see UpdateNutritionistProfileRequest):
            // the dashboard shows the current tier, billing sets it.
            'plan_tier' => $this->plan_tier,
            // X-01: the clinic zone; null means SCHEDULE_TIMEZONE.
            'timezone' => $this->user?->timezone,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
