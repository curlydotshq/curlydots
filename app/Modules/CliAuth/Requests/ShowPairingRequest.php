<?php

namespace App\Modules\CliAuth\Requests;

use App\Modules\CliAuth\Models\CliPairingSession;
use Illuminate\Foundation\Http\FormRequest;

class ShowPairingRequest extends FormRequest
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
            'poll_token' => ['required', 'string', 'max:255'],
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
