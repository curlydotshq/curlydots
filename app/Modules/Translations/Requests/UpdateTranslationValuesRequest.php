<?php

namespace App\Modules\Translations\Requests;

use App\Models\Project;
use App\Models\Team;
use App\Modules\Projects\Services\LanguageTokenService;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Services\ProjectTranslationService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use InvalidArgumentException;

class UpdateTranslationValuesRequest extends FormRequest
{
    public function authorize(): bool
    {
        $team = $this->route('team');
        $projectSlug = $this->route('project');
        $translationKey = $this->route('translationKey');

        if (! $team instanceof Team || ! is_string($projectSlug)) {
            return false;
        }

        $project = Project::query()
            ->where('slug', $projectSlug)
            ->where('team_id', $team->id)
            ->first();

        if ($project === null) {
            return false;
        }

        if ($translationKey instanceof TranslationKey && $translationKey->project_id !== $project->id) {
            abort(404);
        }

        return Gate::allows('update', $project);
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return ProjectTranslationService::valueRules();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        /** @var array<string, string> $messages */
        $messages = [
            'translations.required' => 'At least one translation is required.',
            'translations.array' => 'Translations must be an array.',
            'translations.min' => 'At least one translation is required.',
            'translations.*.language_code.required' => 'A language code is required.',
            'translations.*.language_code.distinct' => 'Duplicate language codes are not allowed.',
            'translations.*.value.required' => 'A translation value is required.',
            'translations.*.expected_version.required' => 'An expected version is required.',
        ];

        return $messages;
    }

    protected function prepareForValidation(): void
    {
        $translations = $this->input('translations');
        if (! is_array($translations)) {
            return;
        }

        $languageTokenService = app(LanguageTokenService::class);

        $normalizedTranslations = array_map(
            static function ($translation, int|string $index) use ($languageTokenService): array {
                if (! is_array($translation)) {
                    return [];
                }

                $languageCode = $translation['language_code'] ?? null;
                if (is_string($languageCode) && trim($languageCode) !== '') {
                    try {
                        $translation['language_code'] = $languageTokenService->normalizeTokenOrLanguage($languageCode);
                    } catch (InvalidArgumentException $exception) {
                        throw ValidationException::withMessages([
                            "translations.{$index}.language_code" => $exception->getMessage(),
                        ]);
                    }
                }

                return $translation;
            },
            $translations,
            array_keys($translations),
        );

        $this->merge(['translations' => $normalizedTranslations]);
    }

    public function withValidator(Validator $validator): void
    {
        $translationKey = $this->route('translationKey');

        if (! $translationKey instanceof TranslationKey) {
            return;
        }

        $project = $translationKey->project()->firstOrFail();
        $allowedLanguageCodes = app(ProjectSettingsService::class)->getOrderedLanguages($project);

        $validator->after(function (Validator $validator) use ($allowedLanguageCodes): void {
            $translations = $this->input('translations', []);

            if (! is_array($translations)) {
                return;
            }

            foreach ($translations as $index => $translation) {
                if (! is_array($translation)) {
                    continue;
                }

                $languageCode = $translation['language_code'] ?? null;

                if (! is_string($languageCode)) {
                    continue;
                }

                if (! in_array($languageCode, $allowedLanguageCodes, true)) {
                    $validator->errors()->add("translations.{$index}.language_code", 'This language is not available for this key.');
                }
            }
        });
    }
}
