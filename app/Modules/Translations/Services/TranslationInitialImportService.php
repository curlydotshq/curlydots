<?php

namespace App\Modules\Translations\Services;

use App\Models\Project;
use App\Modules\Billing\Services\TeamBilling;
use App\Modules\Projects\Services\LanguageTokenService;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Jobs\AutotranslateProjectJob;
use App\Modules\Translations\Jobs\CheckProjectTranslationsJob;
use App\Modules\Translations\Jobs\RunInitialImportAnalysisJob;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Imports an existing project's source keys and already-translated target values without
 * overwriting stored wording, then triggers deterministic QA, glossary extraction, AI QA,
 * and auto-translation for any still-missing target values.
 */
class TranslationInitialImportService
{
    public function __construct(
        private ProjectSettingsService $projectSettings,
        private LanguageTokenService $languageTokens,
        private TranslationValueRepository $values,
        private TeamBilling $billing,
    ) {}

    /**
     * @param  list<array{
     *     translationKey: string,
     *     sourceValue: string,
     *     codeContext?: string|list<string|array{filePath?: string, lineNumber?: int, snippet?: string}>|null,
     *     translations?: array<string, ?string>
     * }>  $entries
     * @return array{
     *     accepted_keys: int,
     *     skipped_keys: int,
     *     imported_translations: int,
     *     skipped_translations: int,
     *     missing_translations: int,
     *     ignored_languages: list<string>,
     *     analysis_dispatched: bool
     * }
     */
    public function importBatch(
        Project $project,
        string $sourceLanguage,
        array $entries,
        bool $isFinalBatch = true,
        ?string $importId = null,
    ): array {
        $settings = $this->projectSettings->getForProject($project);
        $defaultLanguage = $settings->default_language;

        try {
            $normalizedSource = $this->languageTokens->normalizeTokenOrLanguage($sourceLanguage);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['source_language' => $exception->getMessage()]);
        }

        if ($normalizedSource !== $defaultLanguage) {
            throw ValidationException::withMessages([
                'source_language' => "The source language must match the project default language ({$this->languageTokens->bcp47Tag($defaultLanguage)}).",
            ]);
        }

        $targetLanguages = array_values(array_diff($settings->translated_languages, [$defaultLanguage]));
        $targetLookup = array_flip($targetLanguages);
        $keyNames = array_values(array_unique(array_column($entries, 'translationKey')));

        /** @var array{accepted_keys: int, skipped_keys: int, imported_translations: int, skipped_translations: int, missing_translations: int, ignored_languages: list<string>, imported_key_ids_by_language: array<string, list<int>>} $result */
        $result = $this->billing->withSourceKeyCapacity(
            $project,
            $keyNames,
            fn (): array => DB::transaction(function () use ($project, $entries, $keyNames, $defaultLanguage, $targetLanguages, $targetLookup): array {
                $existingKeys = $project->translationKeys()
                    ->whereIn('key', $keyNames)
                    ->get()
                    ->keyBy('key');

                $acceptedKeys = 0;
                $skippedKeys = 0;
                $importedTranslations = 0;
                $skippedTranslations = 0;
                $missingTranslations = 0;
                $ignoredLanguages = [];
                $importedKeyIdsByLanguage = [];
                $seenKeys = [];

                foreach ($entries as $entry) {
                    $keyName = $entry['translationKey'];
                    if (isset($seenKeys[$keyName])) {
                        continue;
                    }
                    $seenKeys[$keyName] = true;

                    $translationKey = $existingKeys->get($keyName);
                    $formattedContext = $this->formatContext($entry['codeContext'] ?? null);
                    $createdKey = false;

                    if ($translationKey === null) {
                        $translationKey = TranslationKey::query()->create([
                            'project_id' => $project->id,
                            'key' => $keyName,
                            'context' => $formattedContext,
                        ]);
                        $existingKeys->put($keyName, $translationKey);
                        $createdKey = true;
                    } elseif ($formattedContext !== null && $translationKey->context === null) {
                        $translationKey->context = $formattedContext;
                        $translationKey->save();
                    }

                    $latestValues = $createdKey
                        ? collect()
                        : $this->values->getLatestValuesForKey($translationKey);

                    $changes = [];

                    if (! $latestValues->has($defaultLanguage)) {
                        $changes[] = [
                            'language_code' => $defaultLanguage,
                            'expected_version' => 0,
                            'value' => $entry['sourceValue'],
                        ];
                        $acceptedKeys++;
                    } else {
                        $skippedKeys++;
                    }

                    $providedTargets = [];
                    foreach ($entry['translations'] ?? [] as $rawLanguage => $rawValue) {
                        if ($rawValue === null || trim($rawValue) === '') {
                            continue;
                        }

                        try {
                            $normalizedTarget = $this->languageTokens->normalizeTokenOrLanguage((string) $rawLanguage);
                        } catch (InvalidArgumentException) {
                            $ignoredLanguages[(string) $rawLanguage] = true;

                            continue;
                        }

                        if (! isset($targetLookup[$normalizedTarget])) {
                            $ignoredLanguages[(string) $rawLanguage] = true;

                            continue;
                        }

                        $providedTargets[$normalizedTarget] = $rawValue;
                    }

                    foreach ($targetLanguages as $targetLanguage) {
                        if ($latestValues->has($targetLanguage)) {
                            if (isset($providedTargets[$targetLanguage])) {
                                $skippedTranslations++;
                                // Include retried keys whose existing value matches the imported text so a rerun after a partial failure still analyzes them.
                                $existingTarget = $latestValues->get($targetLanguage);
                                if ($existingTarget !== null && ! $existingTarget->is_ai_translation && $existingTarget->translation_value === $providedTargets[$targetLanguage]) {
                                    $importedKeyIdsByLanguage[$targetLanguage][] = (int) $translationKey->id;
                                }
                            }

                            continue;
                        }

                        if (isset($providedTargets[$targetLanguage])) {
                            $changes[] = [
                                'language_code' => $targetLanguage,
                                'expected_version' => 0,
                                'value' => $providedTargets[$targetLanguage],
                            ];
                            $importedTranslations++;
                            $importedKeyIdsByLanguage[$targetLanguage][] = (int) $translationKey->id;
                        } else {
                            $missingTranslations++;
                        }
                    }

                    if ($changes !== []) {
                        $this->values->createNextVersions($translationKey, $changes, false);
                    }
                }

                return [
                    'accepted_keys' => $acceptedKeys,
                    'skipped_keys' => $skippedKeys,
                    'imported_translations' => $importedTranslations,
                    'skipped_translations' => $skippedTranslations,
                    'missing_translations' => $missingTranslations,
                    'ignored_languages' => array_keys($ignoredLanguages),
                    'imported_key_ids_by_language' => $importedKeyIdsByLanguage,
                ];
            }),
        );

        $importedByLanguage = $result['imported_key_ids_by_language'];
        if ($importId !== null) {
            $cacheKey = "initial-import:{$project->id}:{$importId}";
            /** @var array<string, list<int>> $accumulated */
            $accumulated = Cache::get($cacheKey, []);
            foreach ($importedByLanguage as $language => $ids) {
                $accumulated[$language] = array_values(array_unique([...($accumulated[$language] ?? []), ...$ids]));
            }

            if ($isFinalBatch) {
                Cache::forget($cacheKey);
                $importedByLanguage = $accumulated;
            } else {
                Cache::put($cacheKey, $accumulated, now()->addHours(2));
            }
        }

        $analysisDispatched = false;
        if ($isFinalBatch) {
            CheckProjectTranslationsJob::dispatch($project->id);

            $languagesToAnalyze = [];
            foreach ($importedByLanguage as $targetLanguage => $importedKeyIds) {
                $uniqueKeyIds = array_values(array_unique($importedKeyIds));
                if ($uniqueKeyIds !== []) {
                    $languagesToAnalyze[$targetLanguage] = $uniqueKeyIds;
                }
            }

            if ($languagesToAnalyze === []) {
                AutotranslateProjectJob::dispatch($project->id, includeRecentKeys: true);
            } else {
                $lastLanguage = array_key_last($languagesToAnalyze);
                foreach ($languagesToAnalyze as $targetLanguage => $uniqueKeyIds) {
                    RunInitialImportAnalysisJob::dispatch(
                        $project->id,
                        $defaultLanguage,
                        $targetLanguage,
                        $uniqueKeyIds,
                        triggerAutotranslate: $targetLanguage === $lastLanguage,
                    );
                    $analysisDispatched = true;
                }
            }
        }

        return [
            'accepted_keys' => $result['accepted_keys'],
            'skipped_keys' => $result['skipped_keys'],
            'imported_translations' => $result['imported_translations'],
            'skipped_translations' => $result['skipped_translations'],
            'missing_translations' => $result['missing_translations'],
            'ignored_languages' => $result['ignored_languages'],
            'analysis_dispatched' => $analysisDispatched,
        ];
    }

    /**
     * @param  string|list<string|array{filePath?: string, lineNumber?: int, snippet?: string}>|null  $codeContext
     */
    private function formatContext(string|array|null $codeContext): ?string
    {
        if ($codeContext === null || $codeContext === '' || $codeContext === []) {
            return null;
        }

        if (is_string($codeContext)) {
            $trimmed = trim($codeContext);

            return $trimmed !== '' ? $trimmed : null;
        }

        return json_encode($codeContext, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
