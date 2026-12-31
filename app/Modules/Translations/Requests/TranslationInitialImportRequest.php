<?php

namespace App\Modules\Translations\Requests;

use App\Modules\Translations\Rules\ValidCodeContext;
use Illuminate\Foundation\Http\FormRequest;

class TranslationInitialImportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'source_language' => ['required', 'string', 'max:191'],
            'entries' => ['required', 'array', 'list', 'min:1', 'max:500'],
            'entries.*.translationKey' => ['required', 'string', 'max:255'],
            'entries.*.sourceValue' => ['required', 'string', 'max:10000'],
            'entries.*.codeContext' => ['nullable', new ValidCodeContext],
            'entries.*.translations' => ['sometimes', 'array'],
            'entries.*.translations.*' => ['nullable', 'string', 'max:10000'],
            'current_batch' => ['required_with:total_batch', 'integer', 'min:1'],
            'total_batch' => ['required_with:current_batch', 'integer', 'gte:current_batch'],
            'import_id' => ['nullable', 'uuid'],
        ];
    }
}
