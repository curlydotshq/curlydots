<?php

namespace App\Modules\Projects\Requests;

use App\Models\Team;
use App\Modules\Projects\Services\LanguageTokenService;
use InvalidArgumentException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

class StoreProjectRequest extends FormRequest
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
        $team = $this->route('team');

        // Handle both resolved Team model and raw slug string
        if (is_string($team)) {
            $team = Team::where('slug', $team)->first();
        }

        $teamId = $team instanceof Team ? $team->id : null;

        return [
            'name' => [
                'required',
                'string',
                'max:255',
                $teamId !== null ? Rule::unique('projects', 'name')->where('team_id', $teamId) : 'string',
            ],
            'settings' => ['required', 'array'],
            'settings.default_language' => ['required', 'string', 'max:191'],
            'settings.translated_languages' => ['required', 'array', 'min:1'],
            'settings.translated_languages.*' => ['required', 'string', 'max:191', 'distinct'],
            'settings.target_language_rules' => ['nullable', 'array'],
            'settings.target_language_rules.*' => ['nullable', 'string'],
            'settings.translation_rules' => ['required', 'string'],
            'settings.translation_context' => ['required', 'string'],
            'settings.cdn_output_format' => ['required', 'string', Rule::in(['json', 'yaml'])],
        ];
    }

    protected function prepareForValidation(): void
    {
        $settings = $this->input('settings');
        if (! is_array($settings)) {
            return;
        }

        $languageTokenService = app(LanguageTokenService::class);

        if (isset($settings['default_language']) && is_string($settings['default_language'])) {
            if (trim($settings['default_language']) !== '') {
                try {
                    $settings['default_language'] = $languageTokenService->normalizeTokenOrLanguage($settings['default_language']);
                } catch (InvalidArgumentException $exception) {
                    throw ValidationException::withMessages([
                        'settings.default_language' => $exception->getMessage(),
                    ]);
                }
            }
        }

        if (isset($settings['translated_languages']) && is_array($settings['translated_languages'])) {
            $settings['translated_languages'] = array_map(
                function ($language, int $index) use ($languageTokenService): string {
                    if (! is_string($language)) {
                        return '';
                    }

                    if (trim($language) === '') {
                        return '';
                    }

                    try {
                        return $languageTokenService->normalizeTokenOrLanguage($language);
                    } catch (InvalidArgumentException $exception) {
                        throw ValidationException::withMessages([
                            "settings.translated_languages.{$index}" => $exception->getMessage(),
                        ]);
                    }
                },
                $settings['translated_languages'],
                array_keys($settings['translated_languages']),
            );
        }

        if (isset($settings['target_language_rules']) && is_array($settings['target_language_rules'])) {
            $rules = [];
            foreach ($settings['target_language_rules'] as $language => $value) {
                if (! is_string($language)) {
                    continue;
                }

                if (trim($language) === '') {
                    $normalizedLanguage = '';
                } else {
                    try {
                        $normalizedLanguage = $languageTokenService->normalizeTokenOrLanguage($language);
                    } catch (InvalidArgumentException $exception) {
                        throw ValidationException::withMessages([
                            "settings.target_language_rules.{$language}" => $exception->getMessage(),
                        ]);
                    }
                }

                if ($normalizedLanguage === '') {
                    continue;
                }

                $rules[$normalizedLanguage] = is_string($value) ? $value : '';
            }

            $settings['target_language_rules'] = $rules;
        }

        $this->merge(['settings' => $settings]);
    }

    /**
     * Get custom error messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'A project name is required.',
            'name.max' => 'The project name must not exceed 255 characters.',
            'name.unique' => 'A project with this name already exists in this team.',
            'settings.required' => 'Project settings are required.',
            'settings.default_language.required' => 'A default language is required.',
            'settings.translated_languages.required' => 'At least one translated language is required.',
            'settings.translated_languages.min' => 'At least one translated language is required.',
            'settings.translated_languages.*.distinct' => 'Duplicate translated languages are not allowed.',
            'settings.target_language_rules.array' => 'Target language rules must be an object.',
            'settings.target_language_rules.*.string' => 'Rules must be a string.',
            'settings.translation_rules.required' => 'Translation rules are required.',
            'settings.translation_context.required' => 'Translation context is required.',
            'settings.cdn_output_format.in' => 'CDN output format must be either json or yaml.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $defaultLanguage = data_get($this->all(), 'settings.default_language');
            $translatedLanguages = data_get($this->all(), 'settings.translated_languages');
            $targetLanguageRules = data_get($this->all(), 'settings.target_language_rules');

            if (! is_string($defaultLanguage) || ! is_array($translatedLanguages)) {
                return;
            }

            if (in_array($defaultLanguage, $translatedLanguages, true)) {
                $validator->errors()->add('settings.translated_languages', 'Translated languages must not include the default language.');
            }

            if (is_array($targetLanguageRules)) {
                foreach (array_keys($targetLanguageRules) as $language) {
                    if (! is_string($language) || ! in_array($language, $translatedLanguages, true)) {
                        $validator->errors()->add("settings.target_language_rules.{$language}", 'Rules are not allowed for an unknown language.');
                    }
                }
            }
        });
    }
}
