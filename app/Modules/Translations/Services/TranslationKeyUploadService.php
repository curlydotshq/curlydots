<?php

namespace App\Modules\Translations\Services;

use App\Models\Project;
use App\Modules\Projects\Services\LanguageTokenService;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use App\Modules\Translations\Services\Qa\TranslationQaService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TranslationKeyUploadService
{
    public function __construct(
        private TranslationValueRepository $translationValueRepository,
        private LanguageTokenService $languageTokenService,
    ) {}

    /**
     * Get existing translation keys for a project.
     *
     * @return Collection<int, string>
     */
    public function getExistingKeys(Project $project): Collection
    {
        return $project->translationKeys()
            ->pluck('key');
    }

    /** @return Collection<int, string> */
    public function getExistingSourceKeys(Project $project, string $sourceLanguage): Collection
    {
        return $project->translationKeys()
            ->whereHas('translationValues', fn ($values) => $values->where('language_code', $sourceLanguage))
            ->pluck('key');
    }

    /**
     * Store uploaded translation keys from the upload payload.
     *
     * New keys are created immediately. Existing keys are only treated as accepted
     * updates when the uploaded context or latest source-language value changed;
     * otherwise they remain skipped. Same-payload duplicates are counted before any
     * create or update work is performed.
     *
     * @param array{
     *   entries: list<array{
     *     translationKey: string,
     *     sourceValue: string,
     *     sourceLanguage: string,
     *     codeContext?: string|list<string|array{
     *       filePath?: string,
     *       lineNumber?: int,
     *       snippet?: string
     *     }>
     *   }>
     * } $payload
     * @return array{accepted: int, skipped: int, duplicates: int, dispatchable_key_ids: list<int>, first_source_key_ids: list<int>}
     */
    public function storeTranslationKeys(Project $project, array $payload): array
    {
        /** @var Collection<string, TranslationKey> $existingKeys */
        $existingKeys = collect();
        $uploadedKeyValues = array_values(array_unique(array_column($payload['entries'], 'translationKey')));
        foreach (array_chunk($uploadedKeyValues, 500) as $keyValues) {
            foreach ($project->translationKeys()->select(['id', 'project_id', 'key', 'context'])->whereIn('key', $keyValues)->get() as $key) {
                $existingKeys->put($key->key, $key);
            }
        }

        $keyIdsByLanguage = [];
        foreach ($payload['entries'] as $entry) {
            $language = $this->languageTokenService->normalizeTokenOrLanguage($entry['sourceLanguage']);
            $keyIdsByLanguage[$language] ??= [];
            $key = $existingKeys->get($entry['translationKey']);
            if ($key !== null) {
                $keyIdsByLanguage[$language][] = $key->id;
            }
        }

        $sourceValuesByLanguage = [];
        foreach ($keyIdsByLanguage as $language => $keyIds) {
            $sourceValuesByLanguage[$language] = collect();
            foreach (array_chunk(array_values(array_unique($keyIds)), 500) as $chunk) {
                foreach ($this->translationValueRepository->getLatestValuesForKeysByLanguage($chunk, $language) as $keyId => $value) {
                    $sourceValuesByLanguage[$language]->put($keyId, $value);
                }
            }
        }

        $uploadedKeys = [];
        $dispatchableKeyIds = [];
        $firstSourceKeyIds = [];
        $accepted = 0;
        $skipped = 0;
        $duplicates = 0;

        foreach ($payload['entries'] as $index => $entry) {
            $translationKeyValue = $entry['translationKey'];
            $normalizedSourceLanguage = $this->languageTokenService->normalizeTokenOrLanguage($entry['sourceLanguage']);

            // Later duplicates in the same upload are counted and ignored so the
            // first occurrence remains the canonical payload for this request.
            if (array_key_exists($translationKeyValue, $uploadedKeys)) {
                $duplicates++;

                continue;
            }

            $uploadedKeys[$translationKeyValue] = true;

            $translationKey = $existingKeys->get($translationKeyValue);

            // New keys are created immediately together with their first source
            // value so downstream translation jobs can work from stored state.
            if ($translationKey === null) {
                try {
                    $translationKey = $this->createTranslationKeyWithInitialSourceValue(
                        $project,
                        $translationKeyValue,
                        $this->formatContext($entry['codeContext'] ?? null),
                        $normalizedSourceLanguage,
                        $entry['sourceValue'],
                    );

                    $existingKeys->put($translationKeyValue, $translationKey);

                    $dispatchableKeyIds[] = $translationKey->id;
                    $firstSourceKeyIds[] = $translationKey->id;
                    $accepted++;

                    continue;
                } catch (QueryException $exception) {
                    if (! $this->isTranslationKeyCollision($exception)) {
                        throw $exception;
                    }

                    // Read both the key and its source beyond the transaction's initial MySQL snapshot.
                    $translationKey = $project->translationKeys()
                        ->select(['id', 'project_id', 'key', 'context'])
                        ->where('key', $translationKeyValue)
                        ->lockForUpdate()
                        ->first();

                    if (! $translationKey instanceof TranslationKey) {
                        throw $exception;
                    }

                    if ($translationKey->key !== $translationKeyValue) {
                        throw ValidationException::withMessages([
                            "entries.{$index}.translationKey" => 'The translation key conflicts with a differently spelled key.',
                        ]);
                    }

                    $existingKeys->put($translationKeyValue, $translationKey);
                    $sourceValuesByLanguage[$normalizedSourceLanguage]->put(
                        $translationKey->id,
                        $translationKey->translationValues()
                            ->where('language_code', $normalizedSourceLanguage)
                            ->orderByDesc('version')
                            ->lockForUpdate()
                            ->first(),
                    );
                }
            }

            // Re-uploads that omit codeContext intentionally keep the stored
            // context instead of clearing it.
            $formattedContext = array_key_exists('codeContext', $entry) && $entry['codeContext'] !== []
                ? $this->formatContext($entry['codeContext'])
                : $translationKey->context;

            $contextChanged = $translationKey->context !== $formattedContext;
            if ($contextChanged) {
                $translationKey->context = $formattedContext;
                $translationKey->save();
                app(TranslationQaService::class)->recheck($translationKey);
            }

            $latestSourceValue = $sourceValuesByLanguage[$normalizedSourceLanguage]->get($translationKey->id);
            $sourceChanged = $this->syncSourceValue($translationKey, $normalizedSourceLanguage, $entry['sourceValue'], $latestSourceValue);
            if (! $contextChanged && ! $sourceChanged) {
                $skipped++;

                continue;
            }

            // Context changes are accepted, but only changed text needs translation.
            if ($sourceChanged) {
                $dispatchableKeyIds[] = $translationKey->id;
                if ($latestSourceValue === null) {
                    $firstSourceKeyIds[] = $translationKey->id;
                }
            }

            $accepted++;
        }

        return [
            'accepted' => $accepted,
            'skipped' => $skipped,
            'duplicates' => $duplicates,
            'dispatchable_key_ids' => array_values(array_unique($dispatchableKeyIds)),
            'first_source_key_ids' => $firstSourceKeyIds,
        ];
    }

    protected function createTranslationKeyWithInitialSourceValue(
        Project $project,
        string $translationKeyValue,
        ?string $formattedContext,
        string $normalizedSourceLanguage,
        string $sourceValue,
    ): TranslationKey {
        /** @var TranslationKey $translationKey */
        $translationKey = DB::transaction(function () use (
            $project,
            $translationKeyValue,
            $formattedContext,
            $normalizedSourceLanguage,
            $sourceValue,
        ): TranslationKey {
            $translationKey = new TranslationKey;
            $translationKey->project_id = $project->id;
            $translationKey->key = $translationKeyValue;
            $translationKey->context = $formattedContext;
            $translationKey->save();

            $this->createInitialSourceValue($translationKey, $normalizedSourceLanguage, $sourceValue);

            return $translationKey;
        });

        return $translationKey;
    }

    private function createInitialSourceValue(TranslationKey $translationKey, string $normalizedSourceLanguage, string $sourceValue): void
    {
        $this->translationValueRepository->createNextVersions(
            $translationKey,
            [[
                'language_code' => $normalizedSourceLanguage,
                'expected_version' => 0,
                'value' => $sourceValue,
            ]],
            false,
        );
    }

    /**
     * Keep the source-language value in sync with the latest uploaded payload.
     *
     * Existing source values are versioned instead of overwritten so translation
     * history is preserved and downstream retranslation jobs can use the newest
     * source text.
     */
    private function syncSourceValue(TranslationKey $translationKey, string $normalizedSourceLanguage, string $sourceValue, ?TranslationValue $latestSourceValue): bool
    {

        // Older uploads may have created the key before a source-language value
        // existed, so a missing latest value is treated as an initial version.
        if ($latestSourceValue === null) {
            $this->translationValueRepository->createSourceVersion($translationKey, [
                'language_code' => $normalizedSourceLanguage,
                'expected_version' => 0,
                'value' => $sourceValue,
            ]);

            return true;
        }

        // Re-uploading the same source text must not create a new version or
        // trigger downstream work.
        if ((string) $latestSourceValue->translation_value === $sourceValue) {
            return false;
        }

        $this->translationValueRepository->createSourceVersion($translationKey, [
            'language_code' => $normalizedSourceLanguage,
            'expected_version' => (int) $latestSourceValue->version,
            'value' => $sourceValue,
        ]);

        return true;
    }

    protected function isTranslationKeyCollision(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? '');

        if (! in_array($sqlState, ['23000', '23505'], true)) {
            return false;
        }

        $message = Str::lower($exception->getMessage());

        return str_contains($message, 'translation_keys_project_id_key_unique')
            || (str_contains($message, 'translation_keys') && str_contains($message, 'project_id') && str_contains($message, 'key'));
    }

    /**
     * Format the code context for storage.
     *
     * @param  string|list<string|array{filePath?: string, lineNumber?: int, snippet?: string}>|null  $context
     */
    private function formatContext(string|array|null $context): ?string
    {
        if ($context === null) {
            return null;
        }

        if (is_string($context)) {
            return $context;
        }

        $parts = [];
        foreach ($context as $item) {
            if (is_string($item)) {
                $parts[] = $item;
            } elseif (is_array($item)) {
                $formattedItem = $this->formatStructuredContextItem($item);

                if ($formattedItem !== null) {
                    $parts[] = $formattedItem;
                }
            }
        }

        return $parts !== [] ? implode("\n\n", $parts) : null;
    }

    /**
     * @param  array{filePath?: string|null, lineNumber?: int|null, snippet?: string|null}  $item
     */
    private function formatStructuredContextItem(array $item): ?string
    {
        $filePath = isset($item['filePath']) ? trim($item['filePath']) : '';
        $lineNumber = isset($item['lineNumber']) && $item['lineNumber'] > 0
            ? $item['lineNumber']
            : null;
        $snippet = isset($item['snippet']) && trim($item['snippet']) !== ''
            ? $item['snippet']
            : null;

        $location = $filePath;
        // Partial structured context is valid; when the file path is missing we
        // still keep a positive line number as a readable fallback.
        if ($lineNumber !== null) {
            $location = $location !== '' ? "{$location}:{$lineNumber}" : "line {$lineNumber}";
        }

        // Prefer readable context over placeholder text, so only the pieces that
        // are actually present are rendered into the stored context block.
        if ($location !== '' && $snippet !== null) {
            return "{$location}\n{$snippet}";
        }

        if ($location !== '') {
            return $location;
        }

        return $snippet;
    }
}
