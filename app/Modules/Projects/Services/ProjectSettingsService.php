<?php

namespace App\Modules\Projects\Services;

use App\Models\Project;
use App\Models\ProjectSetting;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Enums\AutomaticPrCreationMode;
use App\Modules\Projects\Enums\ProjectMode;
use App\Modules\Projects\Enums\ProjectSettingKey;
use App\Modules\Translations\Jobs\AutotranslateProjectJob;
use App\Modules\Translations\Jobs\CheckProjectTranslationsJob;
use App\Modules\Translations\Jobs\ExportProjectLanguageToCdnJob;
use App\Modules\Translations\Models\TranslationValue;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

class ProjectSettingsService
{
    public function __construct(
        private LanguageTokenService $languageTokenService,
        private PullRequestOutputTransformerTemplateService $pullRequestOutputTransformerTemplateService,
    ) {}

    public function getDefaultLanguage(Project $project): string
    {
        $language = $project->settings()
            ->where('setting_key', ProjectSettingKey::DefaultLanguage->value)
            ->value('setting_value');

        if (blank($language)) {
            throw new UnprocessableEntityHttpException(
                'Open Project Settings, set Default Language to the language of your source files, click Save, and rerun your push command.'
            );
        }

        return $this->normalizeDefaultLanguage($language);
    }

    public function getForProject(Project $project): ProjectSettingsData
    {
        return $this->fromSettings(ProjectSetting::query()
            ->where('project_id', $project->id)
            ->whereIn('setting_key', ProjectSettingKey::values())
            ->get());
    }

    /** @param Collection<int, ProjectSetting> $rows */
    public function fromSettings(Collection $rows): ProjectSettingsData
    {
        $settings = $rows->keyBy('setting_key');

        foreach (ProjectSettingKey::requiredValues() as $requiredSettingKey) {
            if (! $settings->has($requiredSettingKey)) {
                throw new UnprocessableEntityHttpException('Project settings are incomplete.');
            }
        }

        $translatedLanguagesRaw = (string) $settings->get(ProjectSettingKey::TranslatedLanguages->value)->setting_value;
        $translatedLanguages = json_decode($translatedLanguagesRaw, true);

        if (! is_array($translatedLanguages)) {
            $translatedLanguages = [];
        }

        /** @var list<string> $translatedLanguagesList */
        $translatedLanguagesList = $this->normalizeLanguageList($translatedLanguages);

        $targetLanguageRulesRaw = (string) $settings->get(ProjectSettingKey::TargetLanguageRules->value)->setting_value;
        $targetLanguageRules = json_decode($targetLanguageRulesRaw, true);

        if (! is_array($targetLanguageRules)) {
            $targetLanguageRules = [];
        }

        $targetLanguageRulesMap = $this->normalizeTargetLanguageRules($targetLanguageRules);

        $defaultLanguageRaw = $this->settingValue($settings, ProjectSettingKey::DefaultLanguage->value);
        $modeRaw = $this->settingValue($settings, ProjectSettingKey::Mode->value);
        $mode = is_numeric($modeRaw) && in_array((int) $modeRaw, ProjectMode::values(), true)
            ? (int) $modeRaw
            : ProjectMode::Cdn->value;
        $automaticPrCreationRaw = $this->settingValue($settings, ProjectSettingKey::AutomaticPrCreation->value);
        $automaticPrCreation = in_array($automaticPrCreationRaw, AutomaticPrCreationMode::values(), true)
            ? $automaticPrCreationRaw
            : AutomaticPrCreationMode::Never->value;

        $githubAccessTokenRaw = $this->settingValue($settings, ProjectSettingKey::GithubAccessToken->value);
        $githubAccessTokenPreview = $this->buildSecretPreview($githubAccessTokenRaw);
        $githubWebhookSecretRaw = $this->settingValue($settings, ProjectSettingKey::GithubWebhookSecret->value);
        $githubWebhookSecretPreview = $this->buildSecretPreview($githubWebhookSecretRaw);
        $cdnOutputFormat = $this->settingValue($settings, ProjectSettingKey::CdnOutputFormat->value) ?: 'json';

        return new ProjectSettingsData(
            default_language: $this->normalizeDefaultLanguage($defaultLanguageRaw),
            translated_languages: $translatedLanguagesList,
            target_language_rules: $targetLanguageRulesMap,
            translation_rules: $this->settingValue($settings, ProjectSettingKey::TranslationRules->value),
            translation_context: $this->settingValue($settings, ProjectSettingKey::TranslationContext->value),
            cdn_output_format: $cdnOutputFormat,
            cdn_output_transformer: $this->settingValue($settings, ProjectSettingKey::CdnOutputTransformer->value),
            mode: $mode,
            github_repository: $this->settingValue($settings, ProjectSettingKey::GithubRepository->value),
            github_base_branch: $this->settingValue($settings, ProjectSettingKey::GithubBaseBranch->value),
            automatic_pr_creation: $automaticPrCreation,
            github_access_token: '',
            github_access_token_preview: $githubAccessTokenPreview,
            github_webhook_secret: '',
            github_webhook_secret_preview: $githubWebhookSecretPreview,
            cli_translations_dir: $this->settingValue($settings, ProjectSettingKey::CliTranslationsDir->value) ?: 'translations',
            cli_parser_file: $this->settingValue($settings, ProjectSettingKey::CliParserFile->value),
            cli_extensions: $this->settingValue($settings, ProjectSettingKey::CliExtensions->value),
            pr_output_transformer: $this->settingValue($settings, ProjectSettingKey::PullRequestOutputTransformer->value),
        );
    }

    /** @return array<string, list<string>> */
    public static function updateRules(): array
    {
        return [
            'mode' => ['sometimes', 'integer', 'in:'.implode(',', ProjectMode::values())],
            'default_language' => ['required', 'string', 'max:191'],
            'translated_languages' => ['required', 'array', 'min:1'],
            'translated_languages.*' => ['required', 'string', 'max:191', 'distinct'],
            'target_language_rules' => ['nullable', 'array'],
            'target_language_rules.*' => ['nullable', 'string', 'max:10000'],
            'translation_rules' => ['required', 'string', 'max:10000'],
            'translation_context' => ['required', 'string', 'max:10000'],
            'cdn_output_format' => ['sometimes', 'required', 'string', 'in:json,yaml'],
            'cdn_output_transformer' => ['nullable', 'string'],
            'github_repository' => ['nullable', 'string', 'max:191'],
            'github_base_branch' => ['nullable', 'string', 'max:191'],
            'automatic_pr_creation' => ['nullable', 'string', 'in:'.implode(',', AutomaticPrCreationMode::values())],
            'github_access_token' => ['nullable', 'string', 'max:255'],
            'github_webhook_secret' => ['nullable', 'string', 'max:255'],
            'cli_translations_dir' => ['nullable', 'string', 'max:255'],
            'cli_parser_file' => ['nullable', 'string', 'max:255'],
            'cli_extensions' => ['nullable', 'string', 'max:255'],
            'pr_output_transformer' => ['nullable', 'string'],
        ];
    }

    /** @param array<string, mixed> $validated */
    public function update(Project $project, array $validated, bool $partial = false): ProjectSettingsData
    {
        return DB::transaction(function () use ($project, $validated, $partial): ProjectSettingsData {
            Project::query()->lockForUpdate()->findOrFail($project->id);
            try {
                $previous = $this->getForProject($project);
            } catch (UnprocessableEntityHttpException) {
                $previous = null;
            }

            if ($partial) {
                $validated = $this->mergeSettings($previous, $validated);
                if ($validated['default_language'] !== $previous?->default_language && $project->translationKeys()->exists()) {
                    throw ValidationException::withMessages(['default_language' => 'Cannot change the default language once translation keys exist.']);
                }
            }

            $this->saveForProject($project, new ProjectSettingsData(
                default_language: $validated['default_language'],
                translated_languages: $validated['translated_languages'],
                target_language_rules: $validated['target_language_rules'] ?? [],
                translation_rules: $validated['translation_rules'],
                translation_context: $validated['translation_context'],
                cdn_output_format: $validated['cdn_output_format'] ?? $previous->cdn_output_format ?? 'json',
                cdn_output_transformer: $validated['cdn_output_transformer'] ?? $previous->cdn_output_transformer ?? '',
                mode: $validated['mode'] ?? $previous->mode ?? ProjectMode::Cdn->value,
                github_repository: $validated['github_repository'] ?? $previous->github_repository ?? '',
                github_base_branch: $validated['github_base_branch'] ?? $previous->github_base_branch ?? '',
                automatic_pr_creation: $validated['automatic_pr_creation'] ?? $previous->automatic_pr_creation ?? AutomaticPrCreationMode::Never->value,
                github_access_token: $validated['github_access_token'] ?? '',
                github_webhook_secret: $validated['github_webhook_secret'] ?? '',
                cli_translations_dir: $validated['cli_translations_dir'] ?? $previous->cli_translations_dir ?? 'translations',
                cli_parser_file: $validated['cli_parser_file'] ?? $previous->cli_parser_file ?? '',
                cli_extensions: $validated['cli_extensions'] ?? $previous->cli_extensions ?? '',
                pr_output_transformer: $validated['pr_output_transformer'] ?? $previous->pr_output_transformer ?? '',
            ));

            $settings = $this->getForProject($project);
            $added = array_values(array_diff($settings->translated_languages, $previous->translated_languages ?? []));
            if ($added !== []) {
                AutotranslateProjectJob::dispatch($project->id, onlyLanguages: $added, includeRecentKeys: true)->afterCommit();
            }
            if ($added !== [] || $settings->default_language !== $previous?->default_language) {
                CheckProjectTranslationsJob::dispatch($project->id)->afterCommit();
            }

            if ($settings->mode === ProjectMode::Cdn->value) {
                $cdnOutputChanged = $previous === null
                    || $previous->mode !== ProjectMode::Cdn->value
                    || $settings->cdn_output_format !== $previous->cdn_output_format
                    || trim($settings->cdn_output_transformer) !== trim($previous->cdn_output_transformer);
                if ($cdnOutputChanged && $project->translationKeys()->exists()) {
                    foreach ($this->getOrderedLanguages($project) as $language) {
                        ExportProjectLanguageToCdnJob::schedule($project->id, $language);
                    }
                } elseif ($added !== [] && $project->translationKeys()->exists()) {
                    $existingAddedLanguages = TranslationValue::query()
                        ->whereIn('language_code', $added)
                        ->whereHas('translationKey', fn ($query) => $query->where('project_id', $project->id))
                        ->distinct()
                        ->pluck('language_code');

                    foreach ($existingAddedLanguages as $language) {
                        ExportProjectLanguageToCdnJob::schedule($project->id, (string) $language);
                    }
                }
            }

            return $settings;
        });
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function mergeSettings(?ProjectSettingsData $previous, array $changes): array
    {
        $merged = $changes + ($previous?->toArray() ?? []);
        $languages = array_map($this->languageTokenService->normalizeTokenOrLanguage(...), $merged['translated_languages'] ?? []);
        $rules = array_intersect_key($previous->target_language_rules ?? [], array_flip($languages));
        foreach ($changes['target_language_rules'] ?? [] as $language => $rule) {
            $token = $this->languageTokenService->normalizeTokenOrLanguage((string) $language);
            if (! in_array($token, $languages, true)) {
                throw ValidationException::withMessages(['target_language_rules' => 'Rules require a configured target language.']);
            }
            $rules[$token] = $rule;
        }
        $merged['target_language_rules'] = $rules;
        $merged['translated_languages'] = $languages;
        if (isset($merged['default_language'])) {
            $merged['default_language'] = $this->languageTokenService->normalizeTokenOrLanguage($merged['default_language']);
        }

        $ruleset = self::updateRules();
        $ruleset['translated_languages.*'][] = 'different:default_language';
        validator($merged, $ruleset)->validate();

        return $merged;
    }

    public function saveForProject(Project $project, ProjectSettingsData $settings): void
    {
        $defaultLanguage = $this->languageTokenService->normalizeTokenOrLanguage($settings->default_language);
        $translatedLanguages = $this->normalizeLanguageList($settings->translated_languages);
        $targetLanguageRules = $this->normalizeTargetLanguageRules($settings->target_language_rules);
        $mode = in_array($settings->mode, ProjectMode::values(), true)
            ? $settings->mode
            : ProjectMode::Cdn->value;
        $automaticPrCreation = $mode === ProjectMode::PullRequest->value
            && in_array($settings->automatic_pr_creation, AutomaticPrCreationMode::values(), true)
            ? $settings->automatic_pr_creation
            : AutomaticPrCreationMode::Never->value;
        $cdnOutputTransformer = $settings->cdn_output_transformer;
        $pullRequestOutputTransformer = $settings->pr_output_transformer;
        if ($mode === ProjectMode::PullRequest->value && trim($pullRequestOutputTransformer) === '') {
            $pullRequestOutputTransformer = $this->pullRequestOutputTransformerTemplateService->template();
        }

        $existingSecretSettings = ProjectSetting::query()
            ->where('project_id', $project->id)
            ->whereIn('setting_key', [
                ProjectSettingKey::GithubAccessToken->value,
                ProjectSettingKey::GithubWebhookSecret->value,
            ])
            ->get()
            ->keyBy('setting_key');
        $githubAccessToken = trim($settings->github_access_token);
        if ($githubAccessToken !== '') {
            $githubAccessTokenPayload = Crypt::encryptString($githubAccessToken);
        } else {
            $githubAccessTokenPayload = $existingSecretSettings
                ->get(ProjectSettingKey::GithubAccessToken->value)
                ?->setting_value;
        }
        $githubWebhookSecret = trim($settings->github_webhook_secret);
        if ($githubWebhookSecret !== '') {
            $githubWebhookSecretPayload = Crypt::encryptString($githubWebhookSecret);
        } else {
            $githubWebhookSecretPayload = $existingSecretSettings
                ->get(ProjectSettingKey::GithubWebhookSecret->value)
                ?->setting_value;
        }

        $payloads = [
            ProjectSettingKey::Mode->value => $mode,
            ProjectSettingKey::DefaultLanguage->value => $defaultLanguage,
            ProjectSettingKey::TranslatedLanguages->value => json_encode($translatedLanguages, JSON_THROW_ON_ERROR),
            ProjectSettingKey::TargetLanguageRules->value => json_encode($targetLanguageRules, JSON_THROW_ON_ERROR),
            ProjectSettingKey::TranslationRules->value => $settings->translation_rules,
            ProjectSettingKey::TranslationContext->value => $settings->translation_context,
            ProjectSettingKey::CdnOutputFormat->value => $settings->cdn_output_format ?: 'json',
            ProjectSettingKey::CdnOutputTransformer->value => $cdnOutputTransformer,
            ProjectSettingKey::GithubRepository->value => $settings->github_repository,
            ProjectSettingKey::GithubBaseBranch->value => $settings->github_base_branch,
            ProjectSettingKey::AutomaticPrCreation->value => $automaticPrCreation,
            ProjectSettingKey::CliTranslationsDir->value => $settings->cli_translations_dir !== '' ? $settings->cli_translations_dir : 'translations',
            ProjectSettingKey::CliParserFile->value => $settings->cli_parser_file,
            ProjectSettingKey::CliExtensions->value => $settings->cli_extensions,
            ProjectSettingKey::PullRequestOutputTransformer->value => $pullRequestOutputTransformer,
        ];

        if ($githubAccessTokenPayload !== null) {
            $payloads[ProjectSettingKey::GithubAccessToken->value] = $githubAccessTokenPayload;
        }

        if ($githubWebhookSecretPayload !== null) {
            $payloads[ProjectSettingKey::GithubWebhookSecret->value] = $githubWebhookSecretPayload;
        }

        foreach ($payloads as $key => $value) {
            ProjectSetting::query()->updateOrCreate(
                ['project_id' => $project->id, 'setting_key' => $key],
                ['setting_value' => (string) $value],
            );
        }
    }

    /**
     * @return list<string>
     */
    public function getOrderedLanguages(Project $project): array
    {
        $settings = $this->getForProject($project);
        $translated = array_values(array_filter(
            $settings->translated_languages,
            static fn (string $language): bool => $language !== $settings->default_language
        ));

        return array_values(array_unique(array_merge([$settings->default_language], $translated)));
    }

    public function getGithubAccessTokenForProject(Project $project): ?string
    {
        return $this->getEncryptedSettingForProject($project, ProjectSettingKey::GithubAccessToken);
    }

    public function getGithubWebhookSecretForProject(Project $project): ?string
    {
        return $this->getEncryptedSettingForProject($project, ProjectSettingKey::GithubWebhookSecret);
    }

    private function getEncryptedSettingForProject(Project $project, ProjectSettingKey $settingKey): ?string
    {
        $tokenSetting = ProjectSetting::query()
            ->where('project_id', $project->id)
            ->where('setting_key', $settingKey->value)
            ->first();

        if ($tokenSetting === null) {
            return null;
        }

        $value = trim((string) $tokenSetting->setting_value);
        if ($value === '') {
            return null;
        }

        try {
            $decrypted = Crypt::decryptString($value);
        } catch (DecryptException) {
            return null;
        }

        $decrypted = trim($decrypted);

        if ($decrypted === '') {
            return null;
        }

        return $decrypted;
    }

    public function deleteGithubAccessTokenForProject(Project $project): void
    {
        ProjectSetting::query()
            ->where('project_id', $project->id)
            ->where('setting_key', ProjectSettingKey::GithubAccessToken->value)
            ->delete();
    }

    private function normalizeDefaultLanguage(string $language): string
    {
        return trim($language) !== ''
            ? $this->languageTokenService->normalizeTokenOrLanguage($language)
            : $this->languageTokenService->canonicalToken('und');
    }

    /**
     * @param  array<mixed>  $languages
     * @return list<string>
     */
    private function normalizeLanguageList(array $languages): array
    {
        $normalized = [];
        foreach ($languages as $language) {
            if (! is_string($language) || trim($language) === '') {
                continue;
            }

            $normalized[] = $this->languageTokenService->normalizeTokenOrLanguage($language);
        }

        return array_values(array_unique($normalized));
    }

    /**
     * @param  array<mixed>  $targetLanguageRules
     * @return array<string, string>
     */
    private function normalizeTargetLanguageRules(array $targetLanguageRules): array
    {
        $normalizedRules = [];
        foreach ($targetLanguageRules as $language => $rules) {
            if (! is_string($language) || trim($language) === '') {
                continue;
            }

            $normalizedLanguage = $this->languageTokenService->normalizeTokenOrLanguage($language);
            $normalizedRules[$normalizedLanguage] = is_string($rules) ? $rules : '';
        }

        return $normalizedRules;
    }

    /**
     * @param  \Illuminate\Support\Collection<string, ProjectSetting>  $settings
     */
    private function settingValue(\Illuminate\Support\Collection $settings, string $key): string
    {
        return (string) $settings->get($key)?->setting_value;
    }

    private function buildSecretPreview(string $storedValue): string
    {
        $value = trim($storedValue);
        if ($value === '') {
            return '';
        }

        try {
            $decrypted = Crypt::decryptString($value);
        } catch (DecryptException) {
            return '';
        }

        $token = trim($decrypted);
        if ($token === '') {
            return '';
        }

        $firstCharacter = $token[0];
        if (strlen($token) === 1) {
            return $firstCharacter;
        }

        $lastCharacter = (string) substr($token, -1);

        return sprintf('%s**********%s', $firstCharacter, $lastCharacter);
    }
}
