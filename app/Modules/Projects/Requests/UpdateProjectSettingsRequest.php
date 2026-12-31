<?php

namespace App\Modules\Projects\Requests;

use App\Models\Project;
use App\Models\ProjectSetting;
use App\Models\Team;
use App\Modules\Projects\Enums\AutomaticPrCreationMode;
use App\Modules\Projects\Enums\ProjectMode;
use App\Modules\Projects\Enums\ProjectSettingKey;
use App\Modules\Projects\Services\LanguageTokenService;
use App\Modules\Projects\Services\ProjectSettingsService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use InvalidArgumentException;

class UpdateProjectSettingsRequest extends FormRequest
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
        return ProjectSettingsService::updateRules();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        /** @var array<string, string> $messages */
        $messages = [
            'mode.required' => 'A mode is required.',
            'mode.integer' => 'Mode must be sent as an integer.',
            'mode.in' => sprintf(
                'Mode must be either %d or %d.',
                ProjectMode::Cdn->value,
                ProjectMode::PullRequest->value,
            ),
            'default_language.required' => 'A default language is required.',
            'translated_languages.required' => 'At least one translated language is required.',
            'translated_languages.min' => 'At least one translated language is required.',
            'translated_languages.*.distinct' => 'Duplicate translated languages are not allowed.',
            'target_language_rules.array' => 'Target language rules must be an object.',
            'target_language_rules.*.string' => 'Rules must be a string.',
            'translation_rules.required' => 'Translation rules are required.',
            'translation_context.required' => 'Translation context is required.',
            'github_repository.regex' => 'GitHub repository must use owner/repo format.',
            'automatic_pr_creation.in' => 'Choose "Manual" or "Automatic" for PR creation.',
            'github_webhook_secret.max' => 'GitHub webhook secret must not exceed 255 characters.',
            'cli_translations_dir.max' => 'Translations directory must not exceed 255 characters.',
            'cli_parser_file.max' => 'Parser file must not exceed 255 characters.',
            'cli_extensions.max' => 'File extensions must not exceed 255 characters.',
        ];

        return $messages;
    }

    protected function prepareForValidation(): void
    {
        $languageTokenService = app(LanguageTokenService::class);
        $mode = $this->has('mode') ? $this->input('mode') : $this->storedProjectMode();
        $mergePayload = [];

        $defaultLanguage = $this->input('default_language');
        if (is_string($defaultLanguage) && trim($defaultLanguage) !== '') {
            $mergePayload['default_language'] = $this->normalizeLanguage($languageTokenService, $defaultLanguage, 'default_language');
        }

        $translatedLanguages = $this->input('translated_languages');
        if (is_array($translatedLanguages)) {
            $mergePayload['translated_languages'] = [];
            foreach ($translatedLanguages as $index => $language) {
                $mergePayload['translated_languages'][] = is_string($language)
                    ? $this->normalizeLanguage($languageTokenService, $language, "translated_languages.{$index}")
                    : '';
            }
        }

        $targetLanguageRules = $this->input('target_language_rules');
        if (is_array($targetLanguageRules)) {
            $rules = [];
            foreach ($targetLanguageRules as $language => $value) {
                if (! is_string($language)) {
                    continue;
                }

                $normalizedLanguage = $this->normalizeLanguage($languageTokenService, $language, "target_language_rules.{$language}");

                if ($normalizedLanguage === '') {
                    continue;
                }

                $rules[$normalizedLanguage] = is_string($value) ? $value : '';
            }

            $mergePayload['target_language_rules'] = $rules;
        }

        if ($this->has('automatic_pr_creation')) {
            $automaticPrCreation = $this->input('automatic_pr_creation');
            $mergePayload['automatic_pr_creation'] = match (true) {
                $mode !== ProjectMode::PullRequest->value,
                ! is_string($automaticPrCreation),
                $automaticPrCreation === '' => AutomaticPrCreationMode::Never->value,
                default => $automaticPrCreation,
            };
        }

        foreach (['github_repository', 'github_base_branch', 'github_access_token', 'github_webhook_secret'] as $settingsKey) {
            if ($this->has($settingsKey)) {
                $settingValue = $this->input($settingsKey);
                $mergePayload[$settingsKey] = is_string($settingValue) ? trim($settingValue) : '';
            }
        }

        if ($this->has('cli_translations_dir')) {
            $cliTranslationsDir = $this->input('cli_translations_dir');
            $mergePayload['cli_translations_dir'] = is_string($cliTranslationsDir) && trim($cliTranslationsDir) !== ''
                ? str_replace('\\', '/', trim($cliTranslationsDir))
                : 'translations';
        }

        if ($this->has('cli_parser_file')) {
            $cliParserFile = $this->input('cli_parser_file');
            $mergePayload['cli_parser_file'] = is_string($cliParserFile)
                ? str_replace('\\', '/', trim($cliParserFile))
                : '';
        }

        if ($this->has('cli_extensions')) {
            $cliExtensions = $this->input('cli_extensions');
            $mergePayload['cli_extensions'] = is_string($cliExtensions) ? trim($cliExtensions) : '';
        }

        foreach (['cdn_output_transformer', 'pr_output_transformer'] as $settingsKey) {
            if ($this->has($settingsKey)) {
                $settingValue = $this->input($settingsKey);
                $mergePayload[$settingsKey] = is_string($settingValue) ? $settingValue : '';
            }
        }

        $this->merge($mergePayload);
    }

    private function normalizeLanguage(LanguageTokenService $languageTokenService, string $language, string $attribute): string
    {
        if (trim($language) === '') {
            return '';
        }

        try {
            return $languageTokenService->normalizeTokenOrLanguage($language);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([$attribute => $exception->getMessage()]);
        }
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $mode = $this->has('mode') ? $this->input('mode') : $this->storedProjectMode();
            if ($this->has('mode') && ! is_int($mode) && ! $validator->errors()->has('mode')) {
                $validator->errors()->add('mode', 'Mode must be sent as an integer.');
            }

            $defaultLanguage = $this->input('default_language');
            $translatedLanguages = $this->input('translated_languages');
            $targetLanguageRules = $this->input('target_language_rules');

            foreach (['cli_translations_dir' => 'Translations directory', 'cli_parser_file' => 'Parser file'] as $key => $label) {
                $path = $this->input($key);
                if (is_string($path) && $path !== '' && ! $this->isSafeRepositoryPath($path)) {
                    $validator->errors()->add(
                        $key,
                        sprintf('%s must be a relative path inside the repository checkout.', $label),
                    );
                }
            }

            if (! is_string($defaultLanguage) || ! is_array($translatedLanguages)) {
                return;
            }

            if (in_array($defaultLanguage, $translatedLanguages, true)) {
                $validator->errors()->add('translated_languages', 'Translated languages must not include the default language.');
            }

            if (is_array($targetLanguageRules)) {
                foreach (array_keys($targetLanguageRules) as $language) {
                    if (! is_string($language) || ! in_array($language, $translatedLanguages, true)) {
                        $validator->errors()->add("target_language_rules.{$language}", 'Rules are not allowed for an unknown language.');
                    }
                }
            }

            if ($mode === ProjectMode::PullRequest->value) {
                if ($this->has('mode') || $this->has('github_repository')) {
                    $githubRepository = (string) $this->input('github_repository');
                    if (trim($githubRepository) === '') {
                        $validator->errors()->add('github_repository', 'GitHub repository is required when mode is pull_request.');
                    } elseif (! preg_match('/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/', $githubRepository)) {
                        $validator->errors()->add('github_repository', 'GitHub repository must use owner/repo format.');
                    }
                }

                if ($this->has('mode') || $this->has('github_base_branch')) {
                    $githubBaseBranch = (string) $this->input('github_base_branch');
                    if (trim($githubBaseBranch) === '') {
                        $validator->errors()->add('github_base_branch', 'GitHub base branch is required when mode is pull_request.');
                    } elseif (
                        str_starts_with($githubBaseBranch, '-')
                        || str_contains($githubBaseBranch, '..')
                        || preg_match('/^[A-Za-z0-9._\/-]+$/', $githubBaseBranch) !== 1
                    ) {
                        $validator->errors()->add('github_base_branch', 'GitHub base branch contains invalid characters.');
                    }
                }

                if ($this->has('mode') || $this->has('github_access_token')) {
                    $githubAccessToken = (string) $this->input('github_access_token');
                    if (trim($githubAccessToken) === '' && ! $this->projectHasGithubAccessToken()) {
                        $validator->errors()->add('github_access_token', 'GitHub access token is required when mode is pull_request.');
                    }
                }

                if ($this->input('automatic_pr_creation') === AutomaticPrCreationMode::MergeMainBranch->value) {
                    $githubWebhookSecret = (string) $this->input('github_webhook_secret');
                    if (trim($githubWebhookSecret) === '' && ! $this->projectHasGithubWebhookSecret()) {
                        $validator->errors()->add('github_webhook_secret', 'GitHub webhook secret is required when automatic PR creation is enabled.');
                    }

                    $cliTranslationsDir = (string) $this->input('cli_translations_dir');
                    if (trim($cliTranslationsDir) === '') {
                        $validator->errors()->add('cli_translations_dir', 'Translations directory is required when automatic PR creation is enabled.');
                    }
                }
            }
        });
    }

    private function isSafeRepositoryPath(string $path): bool
    {
        if (str_contains($path, "\0")) {
            return false;
        }

        $normalized = str_replace('\\', '/', trim($path));
        if (
            $normalized === ''
            || str_starts_with($normalized, '/')
            || preg_match('/^[A-Za-z]:\//', $normalized) === 1
        ) {
            return false;
        }

        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    private function storedProjectMode(): int
    {
        $team = $this->route('team');
        $projectSlug = $this->route('project');

        if (! $team instanceof Team || ! is_string($projectSlug)) {
            return ProjectMode::Cdn->value;
        }

        $project = Project::query()
            ->where('team_id', $team->id)
            ->where('slug', $projectSlug)
            ->first();

        if ($project === null) {
            return ProjectMode::Cdn->value;
        }

        $stored = ProjectSetting::query()
            ->where('project_id', $project->id)
            ->where('setting_key', ProjectSettingKey::Mode->value)
            ->value('setting_value');

        return is_numeric($stored) && in_array((int) $stored, ProjectMode::values(), true)
            ? (int) $stored
            : ProjectMode::Cdn->value;
    }

    private function projectHasGithubAccessToken(): bool
    {
        return $this->projectHasStoredSecret(ProjectSettingKey::GithubAccessToken);
    }

    private function projectHasGithubWebhookSecret(): bool
    {
        return $this->projectHasStoredSecret(ProjectSettingKey::GithubWebhookSecret);
    }

    private function projectHasStoredSecret(ProjectSettingKey $settingKey): bool
    {
        $team = $this->route('team');
        $projectSlug = $this->route('project');

        if (! $team instanceof Team || ! is_string($projectSlug)) {
            return false;
        }

        $project = Project::query()
            ->where('team_id', $team->id)
            ->where('slug', $projectSlug)
            ->first();

        if ($project === null) {
            return false;
        }

        return ProjectSetting::query()
            ->where('project_id', $project->id)
            ->where('setting_key', $settingKey->value)
            ->where('setting_value', '!=', '')
            ->exists();
    }
}
