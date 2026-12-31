<?php

namespace App\Modules\CliAuth\Requests;

use App\Modules\CliAuth\Models\CliPairingSession;
use Illuminate\Foundation\Http\FormRequest;

class CancelPairingRequest extends FormRequest
{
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
            'code' => ['required', 'string', 'regex:/^[A-Z0-9]{' . CliPairingSession::PAIRING_CODE_LENGTH . '}$/'],
            'poll_token' => ['required', 'string', 'max:255'],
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
            'poll_token.required' => 'Poll token is required.',
            'poll_token.max' => 'Poll token is too long.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $pollToken = $this->header('X-Curlydots-Poll-Token');
        if ($pollToken === null) {
            $pollToken = $this->input('poll_token');
        }

        $this->merge([
            'code' => $this->route('code'),
            'poll_token' => $pollToken,
        ]);
    }
}
