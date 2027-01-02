<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class GoogleAuthRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'access_token' => ['required', 'string', 'max:4096'],
            // FE-01: sent from the sign-up screen; recorded for a nutritionist.
            'terms_version' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            // `timezone`, for a new account's clinic: no rule on purpose (see RegisterNutritionistRequest).
        ];
    }
}
