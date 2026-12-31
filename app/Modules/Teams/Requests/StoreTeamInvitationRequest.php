<?php

namespace App\Modules\Teams\Requests;

use App\Models\Team;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreTeamInvitationRequest extends FormRequest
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
        return [
            'email' => ['required', 'email'],
            'role' => ['required', Rule::in(['member', 'admin'])],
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
            'role.required' => 'A role is required.',
            'role.in' => 'Role must be either member or admin.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $team = $this->route('team');
            $email = $this->input('email');

            if (! $team instanceof Team || ! is_string($email)) {
                return;
            }

            $isMember = $team->users()
                ->where('email', $email)
                ->exists();

            if ($isMember) {
                $validator->errors()->add('email', 'This user is already a member of the team.');
            }
        });
    }
}
