<?php

namespace App\Modules\CliAuth\Requests;

use App\Modules\CliAuth\Models\CliPairingSession;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ApprovePairingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'regex:/^[A-Z0-9]{' . CliPairingSession::PAIRING_CODE_LENGTH . '}$/'],
            'decision' => ['required', 'string', Rule::in(['approve', 'deny'])],
            'team_id' => ['nullable', 'string', Rule::requiredIf(fn (): bool => $this->input('decision') === 'approve'), 'exists:teams,public_id'],
            'denied_reason' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.required' => 'Pairing code is required.',
            'code.regex' => 'Pairing code format is invalid.',
            'decision.required' => 'Approval decision is required.',
            'decision.in' => 'Decision must be approve or deny.',
            'team_id.required' => 'Team selection is required for approval.',
            'team_id.exists' => 'The selected team is invalid.',
            'denied_reason.max' => 'Denied reason must be 255 characters or fewer.',
        ];
    }
}
