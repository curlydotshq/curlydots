<?php

namespace App\Modules\CliAuth\Requests;

use Illuminate\Foundation\Http\FormRequest;

class GenerateApiTokenRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:120'],
            'team_id' => ['required', 'string', 'exists:teams,public_id'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Token name is required.',
            'name.max' => 'Token name must be 120 characters or fewer.',
            'team_id.required' => 'Team selection is required.',
            'team_id.exists' => 'The selected team is invalid.',
        ];
    }
}
