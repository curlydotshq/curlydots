<?php

namespace App\Modules\AiCredentials\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateTeamAiModelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'model' => ['present', 'nullable', 'string', 'max:128'],
        ];
    }
}
