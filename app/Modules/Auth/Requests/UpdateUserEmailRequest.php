<?php

namespace App\Modules\Auth\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateUserEmailRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string|Rule>>
     */
    public function rules(): array
    {
        $user = $this->user();
        $ignoreUserId = $user instanceof User ? $user->id : null;

        $uniqueEmailRule = Rule::unique(User::class, 'email');

        if (is_int($ignoreUserId)) {
            $uniqueEmailRule = $uniqueEmailRule->ignore($ignoreUserId);
        }

        return [
            'email' => ['required', 'string', 'email', 'max:255', $uniqueEmailRule],
            'current_password' => ['required', 'string'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.required' => 'An email address is required.',
            'email.email' => 'Please provide a valid email address.',
            'email.unique' => 'This email address is already in use.',
            'current_password.required' => 'Please re-enter your current password to change your email address.',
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
