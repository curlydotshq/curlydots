<?php

namespace App\Modules\Translations\Requests;

use App\Models\Project;
use App\Models\ProjectSetting;
use App\Modules\Projects\Enums\ProjectSettingKey;
use App\Modules\Projects\Services\LanguageTokenService;
use App\Modules\Translations\Rules\ValidCodeContext;
use InvalidArgumentException;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

class TranslationKeyUploadRequest extends FormRequest
{
    public function authorize(): bool
    {
        $project = $this->route('project');

        if (! $project instanceof Project) {
            return false;
        }

        $allowed = Gate::allows('update', $project);
        if (! $allowed && ! $this->attributes->has('cli_token')) {
            abort(404);
        }

        return $allowed;
    }

    /**
     * @return array<string, list<string|ValidationRule>>
     */
    public function rules(): array
    {
        return [
            'entries' => ['required', 'array', 'min:1'],
            'entries.*' => ['required', 'array'],
            'entries.*.translationKey' => ['required', 'string', 'max:255'],
            'entries.*.sourceValue' => ['required', 'string', 'min:1'],
            'entries.*.sourceLanguage' => ['required', 'string', 'max:191'],
            'entries.*.codeContext' => ['nullable', new ValidCodeContext()],
        ];
    }

    protected function prepareForValidation(): void
    {
        $entries = $this->input('entries');
        if (! is_array($entries)) {
            return;
        }

        $languageTokenService = app(LanguageTokenService::class);

        $normalizedEntries = array_map(
            static function ($entry, int $index) use ($languageTokenService): array {
                if (! is_array($entry)) {
                    return [];
                }

                foreach (['translationKey', 'sourceValue'] as $field) {
                    if (is_string($entry[$field] ?? null) && Str::trim($entry[$field]) === '') {
                        $entry[$field] = null;
                    }
                }

                $sourceLanguage = $entry['sourceLanguage'] ?? null;
                if (is_string($sourceLanguage) && trim($sourceLanguage) !== '') {
                    try {
                        $entry['sourceLanguage'] = $languageTokenService->normalizeTokenOrLanguage($sourceLanguage);
                    } catch (InvalidArgumentException $exception) {
                        throw ValidationException::withMessages([
                            "entries.{$index}.sourceLanguage" => $exception->getMessage(),
                        ]);
                    }
                }

                return $entry;
            },
            $entries,
            array_keys($entries),
        );

        $this->merge(['entries' => $normalizedEntries]);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'entries.required' => 'At least one entry is required.',
            'entries.array' => 'Entries must be an array.',
            'entries.min' => 'At least one entry is required.',
            'entries.*.required' => 'Each entry is required.',
            'entries.*.array' => 'Each entry must be an object.',
            'entries.*.translationKey.required' => 'Translation key is required.',
            'entries.*.sourceValue.required' => 'Source value is required.',
            'entries.*.sourceValue.min' => 'Source value cannot be empty.',
            'entries.*.sourceLanguage.required' => 'Source language is required.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $project = $this->route('project');

        if (! $project instanceof Project) {
            return;
        }

        $defaultLanguageRaw = ProjectSetting::query()
            ->where('project_id', $project->id)
            ->where('setting_key', ProjectSettingKey::DefaultLanguage->value)
            ->value('setting_value');

        if (! is_string($defaultLanguageRaw) || trim($defaultLanguageRaw) === '') {
            return;
        }

        try {
            $defaultLanguage = app(LanguageTokenService::class)->normalizeTokenOrLanguage($defaultLanguageRaw);
        } catch (InvalidArgumentException) {
            return;
        }

        $validator->after(function (Validator $validator) use ($defaultLanguage): void {
            $entries = $this->input('entries', []);

            if (! is_array($entries)) {
                return;
            }

            foreach ($entries as $index => $entry) {
                if (! is_array($entry)) {
                    continue;
                }

                $sourceLanguage = $entry['sourceLanguage'] ?? null;

                if (! is_string($sourceLanguage) || trim($sourceLanguage) === '') {
                    continue;
                }

                if ($sourceLanguage !== $defaultLanguage) {
                    $validator->errors()->add(
                        "entries.{$index}.sourceLanguage",
                        'Source language must match the project default language.'
                    );
                }
            }
        });
    }
}
