<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/**
 * F-1 / FR-01: nutritionist self-registration with email + password.
 * Client accounts are never created through this endpoint — they're
 * created by a nutritionist (Sprint 2, US-02) and activated via
 * invite link.
 */
class RegisterNutritionistRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::min(8)->mixedCase()->numbers()],
            // The language of the verification e-mail; optional, Arabic by default.
            'locale' => ['sometimes', 'in:ar,en'],
            // FE-01: the terms version (the terms page's date) shown when they signed up.
            'terms_version' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            // `timezone`, the browser's, for the clinic: no rule on purpose. One we
            // cannot use is left out (ClinicDay::ofPlace), never a reason to refuse a sign-up.
        ];
    }
}
