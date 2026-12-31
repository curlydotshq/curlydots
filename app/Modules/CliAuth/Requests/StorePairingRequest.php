<?php

namespace App\Modules\CliAuth\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StorePairingRequest extends FormRequest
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
            'device_label' => ['required', 'string', 'min:3', 'max:60'],
            'cli_version' => ['required', 'string', 'max:20', 'regex:/^\d+\.\d+\.\d+(?:[-+].+)?$/'],
            'fingerprint_hash' => ['required', 'string', 'min:16', 'max:255'],
        ];
    }
}
