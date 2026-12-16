<?php

namespace App\Http\Requests\Account;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Validator;

/**
 * FE-14: deleting a nutritionist account takes her current password, so an access token on its
 * own can't erase it. An account created by Google sign-in has only a random password nobody
 * knows; it confirms by typing its own email instead (`confirm_email`, case-insensitive).
 */
class DeleteNutritionistAccountRequest extends FormRequest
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
            'password' => ['nullable', 'string'],
            'confirm_email' => ['nullable', 'string'],
        ];
    }

    /**
     * @return array<int, \Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $user = $this->user();
                $password = (string) $this->input('password', '');
                $email = mb_strtolower(trim((string) $this->input('confirm_email', '')));

                $byPassword = $password !== '' && Hash::check($password, (string) $user->password);
                $byEmail = $user->google_id !== null && $email !== '' && $email === mb_strtolower((string) $user->email);

                if (! $byPassword && ! $byEmail) {
                    $validator->errors()->add('password', 'The password is incorrect.');
                }
            },
        ];
    }
}
