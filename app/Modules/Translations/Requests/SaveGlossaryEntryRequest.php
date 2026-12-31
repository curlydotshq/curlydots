<?php

namespace App\Modules\Translations\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class SaveGlossaryEntryRequest extends FormRequest
{
    /** Zero-width joiners are control characters, but Persian and Indic spelling needs them. */
    private const VISIBLE_TEXT = 'regex:/^(?=.*[\p{L}\p{N}])(?:[^\p{C}\p{Zl}\p{Zp}]|[\x{200C}\x{200D}])+$/u';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        $senses = $this->input('senses');

        return [
            'source_language' => ['required', 'string', 'max:191'],
            'target_language' => ['required', 'string', 'max:191', 'different:source_language'],
            'term' => ['required', 'string', 'max:100', self::VISIBLE_TEXT],
            'original_term' => [$this->isMethod('PUT') ? 'required' : 'prohibited', 'string', 'max:255'],
            'senses' => ['required', 'array', 'list', 'max:5'],
            'senses.*' => ['array:translation,meaning'],
            'senses.*.translation' => ['required', 'string', 'max:120', 'distinct:ignore_case', self::VISIBLE_TEXT],
            'senses.*.meaning' => [is_array($senses) && count($senses) > 1 ? 'required' : 'nullable', 'string', 'max:120', 'distinct:ignore_case', self::VISIBLE_TEXT],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'target_language.different' => 'Choose a target language that differs from the source language.',
            'term.required' => 'Enter the term as it appears in your texts.',
            'term.regex' => 'Use visible text with at least one letter or number.',
            'senses.required' => 'Add at least one translation.',
            'senses.*.translation.required' => 'Enter a translation.',
            'senses.*.translation.distinct' => 'This translation is listed twice.',
            'senses.*.translation.regex' => 'Use visible text with at least one letter or number.',
            'senses.*.meaning.required' => 'Say when to use this translation, so it can be told apart from the others.',
            'senses.*.meaning.distinct' => 'Two translations have the same hint.',
            'senses.*.meaning.regex' => 'Use visible text with at least one letter or number.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['senses.*.translation' => 'translation', 'senses.*.meaning' => 'hint'];
    }

    /**
     * @return list<array{translation: string, meaning: string|null}>
     */
    public function senses(): array
    {
        return array_values(array_map(static fn (array $sense): array => [
            'translation' => $sense['translation'],
            'meaning' => $sense['meaning'] ?? null,
        ], $this->validated('senses')));
    }

    protected function prepareForValidation(): void
    {
        $squish = static fn (mixed $text): mixed => is_string($text) ? Str::squish($text) : $text;
        $senses = $this->input('senses');

        $this->merge([
            'term' => $squish($this->input('term')),
            'senses' => is_array($senses)
                ? array_map(static fn (mixed $sense): mixed => is_array($sense) ? array_map($squish, $sense) : $sense, $senses)
                : $senses,
        ]);
    }
}
