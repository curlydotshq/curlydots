<?php

namespace App\Http\Requests\CliAuth;

use App\Modules\CliAuth\Models\CliPairingSession;
use Illuminate\Foundation\Http\FormRequest;

class ShowWebPairingStatusRequest extends FormRequest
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
            'code' => ['required', 'string', 'regex:/^[A-Z0-9]{' . CliPairingSession::PAIRING_CODE_LENGTH . '}$/'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'code' => $this->route('code'),
        ]);
    }
}
