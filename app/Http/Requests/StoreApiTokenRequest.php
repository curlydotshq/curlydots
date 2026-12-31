<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreApiTokenRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['required', 'string', 'max:255'],
            'two_factor_code' => ['sometimes', 'nullable', 'string'],
            'abilities' => ['sometimes', 'array'],
            'abilities.*' => ['string', 'max:255'],
        ];
    }

    /**
     * Get custom error messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.required' => 'An email address is required.',
            'email.email' => 'The email address must be a valid email.',
            'password.required' => 'A password is required.',
            'device_name.required' => 'A device name is required.',
            'device_name.max' => 'The device name must not exceed 255 characters.',
            'abilities.array' => 'Abilities must be a list of strings.',
            'abilities.*.string' => 'Each ability must be a string.',
        ];
    }
}
