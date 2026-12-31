<?php

namespace App\Modules\Teams\Requests;

use Illuminate\Foundation\Http\FormRequest;

class DestroyTeamRequest extends FormRequest
{
    /**
     * The team.owner middleware decides who may delete the team.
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
            'expected_team_id' => ['required', 'uuid'],
            'confirm_name' => ['required', 'string', 'max:255'],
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
            'expected_team_id.required' => 'Team identity confirmation is required.',
            'expected_team_id.uuid' => 'Team identity confirmation must be a valid UUID.',
            'confirm_name.required' => 'Please enter the team name to confirm deletion.',
        ];
    }
}
