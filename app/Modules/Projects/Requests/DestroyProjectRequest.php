<?php

namespace App\Modules\Projects\Requests;

use App\Models\Team;
use Illuminate\Foundation\Http\FormRequest;

class DestroyProjectRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $team = $this->route('team');
        $user = $this->user();

        if (! $team instanceof Team || $user === null) {
            return false;
        }

        return $team->isAdminOrOwner($user);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'expected_project_id' => ['required', 'uuid'],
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
            'expected_project_id.required' => 'Project identity confirmation is required.',
            'expected_project_id.uuid' => 'Project identity confirmation must be a valid UUID.',
            'confirm_name.required' => 'Please enter the project name to confirm deletion.',
        ];
    }
}
