<?php

namespace App\Modules\Auth\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;

class UpdateUserPasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string|Password>>
     */
    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', Password::default()],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'current_password.required' => 'Please re-enter your current password to set a new password.',
            'password.required' => 'A new password is required.',
            'password.confirmed' => 'The new password confirmation does not match.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $user = $this->user();
            $currentPassword = $this->input('current_password');

            if (! $user instanceof User || ! is_string($currentPassword)) {
                return;
            }

            if (! Hash::check($currentPassword, $user->password)) {
                $validator->errors()->add('current_password', 'Your current password is incorrect.');
            }
        });
    }
}
