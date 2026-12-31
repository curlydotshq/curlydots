<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Modules\Projects\Services\LanguageTokenService;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

class ImportTranslationCatalogsCommand extends Command
{
    protected $signature = 'translations:import-catalogs
        {project : Project public UUID}
        {file : JSON catalog bundle exported by the application}
        {--dry-run : Validate and report without saving changes}';

    protected $description = 'Imports existing source and translated values without overwriting wording or generating translations.';

    public function handle(
        ProjectSettingsService $settingsService,
        LanguageTokenService $languageService,
        TranslationValueRepository $valueRepository,
    ): int {
        $project = Project::query()->where('public_id', $this->argument('project'))->first();

        if ($project === null) {
            $this->error('Project not found. Use its public UUID.');

            return self::FAILURE;
        }

        $this->line(sprintf('Project: %s (%s)', $project->name, $project->public_id));

        try {
            $settings = $settingsService->getForProject($project);
            [$catalogs, $languageMappings, $skippedEmpty] = $this->readCatalogs(
                (string) $this->argument('file'),
                $settings->default_language,
                $settingsService->getOrderedLanguages($project),
                $languageService,
            );
            $dryRun = (bool) $this->option('dry-run');
            $targetLanguages = array_values(array_diff($settings->translated_languages, [$settings->default_language]));

            $this->line('Languages:');
            foreach ($languageMappings as $mapping) {
                $this->line(sprintf('  %s → %s (%s)', $mapping['bundle'], $this->languageLabel($mapping['token'], $languageService), $mapping['match']));
            }

            $import = function () use ($project, $catalogs, $valueRepository, $dryRun, $settings, $targetLanguages, $languageService): array {
                Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();

                $counts = ['keys' => 0, 'values' => 0, 'unchanged' => 0, 'missing_targets' => 0];
                $conflicts = [];
                $allKeys = [];
                foreach ($catalogs as $catalog) {
                    $allKeys += array_fill_keys(array_keys($catalog), true);
                }

                foreach (array_keys($allKeys) as $catalogKey) {
                    $key = (string) $catalogKey;
                    $translationKey = $project->translationKeys()->where('key', $key)->first();

                    if ($translationKey !== null && $translationKey->key !== $key) {
                        throw new RuntimeException(sprintf(
                            'Catalog key "%s" collides with "%s".',
                            $key,
                            $translationKey->key,
                        ));
                    }

                    $latestValues = $translationKey === null
                        ? collect()
                        : $valueRepository->getLatestValuesForKey($translationKey);
                    $changes = [];

                    foreach ($catalogs as $language => $translations) {
                        if (! array_key_exists($key, $translations)) {
                            continue;
                        }

                        $value = $translations[$key];
                        $latestValue = $latestValues->get($language);

                        if ($latestValue !== null) {
                            if ($latestValue->translation_value !== $value) {
                                $conflicts[] = sprintf(
                                    '  %s (%s): stored "%s", bundle "%s"',
                                    $key,
                                    $this->languageLabel($language, $languageService),
                                    Str::limit($latestValue->translation_value, 80),
                                    Str::limit($value, 80),
                                );

                                continue;
                            }

                            $counts['unchanged']++;

                            continue;
                        }

                        $changes[] = ['language_code' => $language, 'value' => $value, 'expected_version' => null];
                    }

                    $hasValue = static fn (string $language): bool => $latestValues->has($language)
                        || array_key_exists($key, $catalogs[$language] ?? []);

                    if ($hasValue($settings->default_language)) {
                        foreach ($targetLanguages as $targetLanguage) {
                            if (! $hasValue($targetLanguage)) {
                                $counts['missing_targets']++;
                            }
                        }
                    }

                    if ($translationKey === null) {
                        $counts['keys']++;
                        $translationKey = TranslationKey::query()->create(['project_id' => $project->id, 'key' => $key]);
                    }

                    $counts['values'] += count($changes);

                    if (! $dryRun && $conflicts === [] && $changes !== []) {
                        $valueRepository->createNextVersions($translationKey, $changes, false);
                    }
                }

                if ($conflicts !== []) {
                    $this->line('Conflicting values:');
                    foreach ($conflicts as $conflict) {
                        $this->line($conflict);
                    }

                    throw new RuntimeException(sprintf(
                        'Import conflicts in %d %s. Existing wording was preserved; no values were imported.',
                        count($conflicts),
                        Str::plural('value', count($conflicts)),
                    ));
                }

                return $counts;
            };

            $connection = $project->getConnection();
            if ($dryRun) {
                $connection->beginTransaction();
            }

            try {
                $counts = $connection->transaction($import);
            } finally {
                if ($dryRun) {
                    $connection->rollBack();
                }
            }
        } catch (InvalidArgumentException|JsonException|RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            '%s %d keys and %d values; %d unchanged; %d empty skipped.',
            $dryRun ? 'Would import' : 'Imported',
            $counts['keys'],
            $counts['values'],
            $counts['unchanged'],
            $skippedEmpty,
        ));
        $this->line(sprintf(
            'Nothing is queued now. The scheduled sweep will machine-translate %d missing target %s on these keys once they are 30 minutes old.',
            $counts['missing_targets'],
            Str::plural('value', $counts['missing_targets']),
        ));

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $configuredLanguages
     * @return array{0: array<string, array<array-key, string>>, 1: list<array{bundle: string, token: string, match: string}>, 2: int}
     */
    private function readCatalogs(
        string $file,
        string $defaultLanguage,
        array $configuredLanguages,
        LanguageTokenService $languageService,
    ): array {
        if (! is_file($file) || ! is_readable($file)) {
            throw new InvalidArgumentException('The catalog bundle must be a readable JSON file.');
        }

        $contents = file_get_contents($file);

        if ($contents === false) {
            throw new RuntimeException('Failed to read the catalog bundle.');
        }

        $bundle = json_decode($contents, false, 512, JSON_THROW_ON_ERROR);

        if (! is_object($bundle)
            || ($bundle->schemaVersion ?? null) !== 1
            || ! is_string($bundle->sourceLanguage ?? null)
            || ! is_object($bundle->catalogs ?? null)
        ) {
            throw new InvalidArgumentException('Expected schemaVersion 1, sourceLanguage and flat per-language catalogs.');
        }

        try {
            [$sourceLanguage, $sourceMatch] = $this->resolveLanguage($bundle->sourceLanguage, [$defaultLanguage], $languageService);
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException(sprintf(
                'Source language %s must match the project default language %s.',
                $bundle->sourceLanguage,
                $this->languageLabel($defaultLanguage, $languageService),
            ));
        }

        $sourceToken = $languageService->normalizeTokenOrLanguage($bundle->sourceLanguage);
        $sourceCatalog = [];
        $catalogs = [];
        $bundleLanguages = [];
        $mappings = [];
        $skippedEmpty = 0;

        foreach ((array) $bundle->catalogs as $language => $translations) {
            $isSource = strcasecmp($languageService->normalizeTokenOrLanguage((string) $language), $sourceToken) === 0;
            [$normalizedLanguage, $match] = $isSource
                ? [$sourceLanguage, $sourceMatch]
                : $this->resolveLanguage((string) $language, $configuredLanguages, $languageService);

            if (array_key_exists($normalizedLanguage, $bundleLanguages)) {
                throw new InvalidArgumentException(sprintf(
                    'Bundle languages %s and %s both map to %s. Keep only one of them.',
                    $bundleLanguages[$normalizedLanguage],
                    $language,
                    $this->languageLabel($normalizedLanguage, $languageService),
                ));
            }

            if (! is_object($translations) && $translations !== []) {
                throw new InvalidArgumentException(sprintf('Catalog %s must map keys to string values.', $language));
            }

            $bundleLanguages[$normalizedLanguage] = (string) $language;

            $values = [];
            foreach ((array) $translations as $catalogKey => $value) {
                $key = (string) $catalogKey;
                if (Str::trim($key) === '' || mb_strlen($key) > 255 || ! is_string($value)) {
                    throw new InvalidArgumentException('Catalogs must map nonempty keys of at most 255 characters to string values.');
                }

                if (strlen($value) > 65_535) {
                    throw new InvalidArgumentException(sprintf(
                        'Value for "%s" (%s) exceeds 65,535 bytes.',
                        $key,
                        $language,
                    ));
                }

                if (Str::trim($value) === '') {
                    $skippedEmpty++;

                    continue;
                }

                $values[$catalogKey] = $value;
            }

            if ($isSource) {
                $sourceCatalog = $values;
            }
            $catalogs[$normalizedLanguage] = $values;
            $mappings[] = ['bundle' => (string) $language, 'token' => $normalizedLanguage, 'match' => $match];
        }

        if ($sourceCatalog === []) {
            throw new InvalidArgumentException(sprintf('The declared source catalog "%s" must exist and not be empty.', $bundle->sourceLanguage));
        }

        return [[$sourceLanguage => $sourceCatalog] + $catalogs, $mappings, $skippedEmpty];
    }

    /**
     * Matches the exact token first, then the same language with another formality when the bundle
     * names none, then a parent or child that differs only by a region subtag (de and de-DE, not
     * zh and zh-Hant). Sibling regions never match, and und tags only match exactly.
     *
     * @param  list<string>  $configuredLanguages
     * @return array{0: string, 1: string}
     */
    private function resolveLanguage(string $bundleLanguage, array $configuredLanguages, LanguageTokenService $languageService): array
    {
        $token = $languageService->normalizeTokenOrLanguage($bundleLanguage);
        $tag = $languageService->bcp47Tag($token);
        $formality = $languageService->formality($token);
        $matching = fn (callable $matches): array => array_values(array_filter(
            $configuredLanguages,
            fn (string $configured): bool => $matches($languageService->bcp47Tag($configured), $languageService->formality($configured)),
        ));

        $candidates = $matching(fn (string $configuredTag, ?string $configuredFormality): bool => strcasecmp($configuredTag, $tag) === 0
            && $configuredFormality === $formality);
        $match = 'exact';

        if ($candidates === [] && explode('-', $tag)[0] !== 'und') {
            $candidates = $formality === null
                ? $matching(fn (string $configuredTag): bool => $configuredTag === $tag)
                : [];
            $match = 'formality';
        }

        if ($candidates === [] && explode('-', $tag)[0] !== 'und') {
            $isRegionOf = fn (string $child, string $parent): bool => preg_match('/^'.preg_quote($parent, '/').'-([A-Z]{2}|\d{3})$/', $child) === 1;
            $candidates = $matching(fn (string $configuredTag, ?string $configuredFormality): bool => ($formality === null || $configuredFormality === $formality)
                && ($isRegionOf($configuredTag, $tag) || $isRegionOf($tag, $configuredTag)));
            $match = 'region';
        }

        if (count($candidates) === 1) {
            return [$candidates[0], $match];
        }

        $label = fn (string $language): string => $this->languageLabel($language, $languageService);

        throw new InvalidArgumentException($candidates === []
            ? sprintf(
                'Language %s matches no configured language. Configured: %s.',
                $bundleLanguage,
                implode(', ', array_map($label, $configuredLanguages)),
            )
            : sprintf(
                'Language %s matches %s. Use the exact language key in the bundle.',
                $bundleLanguage,
                implode(', ', array_map($label, $candidates)),
            ));
    }

    private function languageLabel(string $token, LanguageTokenService $languageService): string
    {
        $formality = $languageService->formality($token);
        $tag = $languageService->bcp47Tag($token);

        return $formality === null ? $tag : sprintf('%s (%s)', $tag, $formality);
    }
}
