<?php

namespace App\Modules\Translations\Services;

use App\Models\Project;
use App\Modules\AiUsage\Enums\AiProcessingMode;
use App\Modules\Billing\Services\TeamBilling;
use App\Modules\Projects\Services\LanguageTokenService;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Builders\TranslationKeyDetailBuilder;
use App\Modules\Translations\Data\TranslationKeyDetailData;
use App\Modules\Translations\Enums\TranslationQaSeverity;
use App\Modules\Translations\Enums\TranslationQuestionStatus;
use App\Modules\Translations\Exceptions\AiTranslationPausedException;
use App\Modules\Translations\Jobs\AutotranslateProjectJob;
use App\Modules\Translations\Jobs\BatchTranslateTranslationKeysJob;
use App\Modules\Translations\Jobs\ExportProjectLanguageToCdnJob;
use App\Modules\Translations\Models\AiTranslationTruncation;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationQuestion;
use App\Modules\Translations\Models\TranslationQuestionKey;
use App\Modules\Translations\Models\TranslationRepair;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use App\Modules\Translations\Services\AiBatch\AiTranslationBatchService;
use App\Modules\Translations\Services\Qa\TranslationQaService;
use App\Modules\Translations\Services\Qa\TranslationRepairService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Throwable;

class ProjectTranslationService
{
    public const TRANSLATE_MODE_MISSING_ONLY = 'missing_only';

    public const TRANSLATE_MODE_OVERWRITE_AI = 'overwrite_ai';

    /** @var list<string> */
    public const TRANSLATE_MODES = [
        self::TRANSLATE_MODE_MISSING_ONLY,
        self::TRANSLATE_MODE_OVERWRITE_AI,
    ];

    public function __construct(
        private TranslationValueRepository $values,
        private ProjectSettingsService $settings,
        private LanguageTokenService $tokens,
        private TranslationKeyDetailBuilder $details,
        private TeamBilling $billing,
        private AiSpendReservations $spendReservations,
        private TranslationDispatchLockService $dispatchLocks,
        private TranslationRepairService $repairs,
        private AiTranslationBatchService $batches,
    ) {}

    private function normalizeLanguage(string $value, string $field): string
    {
        try {
            return $this->tokens->normalizeTokenOrLanguage($value);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([$field => $exception->getMessage()]);
        }
    }

    public function defaultLanguage(Project $project): ?string
    {
        try {
            return $this->settings->getDefaultLanguage($project);
        } catch (UnprocessableEntityHttpException) {
            return null;
        }
    }

    /** @return list<string> */
    public function targetLanguages(Project $project): array
    {
        try {
            return $this->settings->fromSettings($project->settings)->translated_languages;
        } catch (UnprocessableEntityHttpException) {
            return [];
        }
    }

    /** @return LengthAwarePaginator<int, TranslationKey> */
    public function search(
        Project $project,
        string $query,
        int $perPage,
        ?int $page = null,
        ?string $language = null,
        bool $missingOnly = false,
        bool $descending = false,
        ?TranslationQaSeverity $qaSeverity = null,
    ): LengthAwarePaginator {
        $keys = $project->translationKeys();
        if ($language !== null) {
            $language = $this->normalizeLanguage($language, 'language');
            if (! in_array($language, $this->settings->getOrderedLanguages($project), true)) {
                throw ValidationException::withMessages(['language' => 'Select a configured language.']);
            }
        }

        if ($missingOnly) {
            $targets = $language === null ? $this->targetLanguages($project) : [$language];
            if ($targets === []) {
                $keys->whereRaw('1 = 0');
            }
            $keys->where(function ($group) use ($targets) {
                foreach ($targets as $target) {
                    $group->orWhereDoesntHave('translationValues', fn ($values) => $values->where('language_code', $target));
                }
            });
        } elseif ($language !== null) {
            $keys->whereRelation('translationValues', 'language_code', $language);
        }

        if ($qaSeverity !== null) {
            $keys->whereHas('qaFindings', fn (Builder $finding) => $finding->unresolved()
                ->where('severity', $qaSeverity)
                ->whereIn('language_code', $language === null ? $this->targetLanguages($project) : [$language]));
        }

        $latest = static fn ($values) => $values->where('version', '=', TranslationValue::query()
            ->from('translation_values as versions')->selectRaw('MAX(versions.version)')
            ->whereColumn('versions.translation_key_id', 'translation_values.translation_key_id')
            ->whereColumn('versions.language_code', 'translation_values.language_code'));

        if ($query !== '') {
            $valueLanguage = $missingOnly ? null : $language;
            $keys->where(function ($group) use ($query, $latest, $valueLanguage) {
                $group->where(TranslationKey::displayKeyColumn(), 'like', "%{$query}%")
                    ->orWhereHas('translationValues', fn ($values) => $latest($values)
                        ->when($valueLanguage !== null, fn ($q) => $q->where('language_code', $valueLanguage))
                        ->where('translation_value', 'like', "%{$query}%"));
            });
        }

        return $keys->with(['translationValues' => fn ($values) => $latest($values)->orderBy('language_code')])
            ->orderBy(TranslationKey::displayKeyColumn(), $descending ? 'desc' : 'asc')
            ->orderBy('key', $descending ? 'desc' : 'asc')
            ->paginate($perPage, page: $page);
    }

    public function key(Project $project, ?string $keyId, ?string $key): TranslationKey
    {
        if ($keyId !== null) {
            return $project->translationKeys()->where('public_id', $keyId)->firstOrFail();
        }

        // Until the migration to an exact key collation has run, MySQL can match a differently spelled key.
        $found = $project->translationKeys()->where('key', $key)->firstOrFail();
        if ($found->key !== $key) {
            throw (new ModelNotFoundException)->setModel(TranslationKey::class, [$key]);
        }

        return $found;
    }

    public function show(TranslationKey $key): TranslationKeyDetailData
    {
        return $this->details->build($key);
    }

    /** @return array<string, list<string>> */
    public static function valueRules(): array
    {
        return [
            'translations' => ['required', 'array', 'list', 'min:1'],
            'translations.*.language_code' => ['required', 'string', 'max:191', 'distinct'],
            'translations.*.value' => ['required', 'string', 'max:10000'],
            'translations.*.expected_version' => ['required', 'integer', 'min:0'],
            'translations.*.reasoning' => ['nullable', 'string', 'max:10000'],
        ];
    }

    /** @param list<array{language_code:string,value:string,expected_version:int,reasoning?:?string}> $translations */
    public function updateValues(TranslationKey $key, array $translations): TranslationKeyDetailData
    {
        $allowed = $this->settings->getOrderedLanguages($key->project);
        $source = $allowed[0];
        $seen = [];
        $latest = $this->values->getLatestValuesForKey($key);
        $changes = [];
        foreach ($translations as $index => $translation) {
            $token = $this->normalizeLanguage($translation['language_code'], "translations.{$index}.language_code");
            if (! in_array($token, $allowed, true) || isset($seen[$token])) {
                throw ValidationException::withMessages(["translations.{$index}.language_code" => 'Use each configured language at most once.']);
            }
            $seen[$token] = true;
            $translation['language_code'] = $token;
            $translation['expected_version'] = (int) $translation['expected_version'];
            $current = $latest->get($token);
            if ((string) $current?->translation_value !== $translation['value']) {
                $changes[] = $translation;
            }
        }
        if ($changes !== []) {
            [$sourceChanges, $targetChanges] = collect($changes)->partition('language_code', $source);
            DB::transaction(function () use ($key, $source, $changes, $sourceChanges, $targetChanges): void {
                foreach ($sourceChanges as $change) {
                    $this->values->createSourceVersion($key, $change);
                    AutotranslateProjectJob::dispatch($key->project_id, includeRecentKeys: true)->afterCommit();
                }
                $sourceValueId = $this->values->getLatestValuesForKey($key)->get($source)?->id;
                $this->values->createNextVersions($key, array_values($targetChanges
                    ->map(static fn (array $change): array => [...$change, 'source_value_id' => $sourceValueId])->all()));

                foreach (array_unique(array_column($changes, 'language_code')) as $languageCode) {
                    ExportProjectLanguageToCdnJob::schedule($key->project_id, $languageCode);
                }
            });
        }

        return $this->show($key->refresh());
    }

    /** @return array<string, list<mixed>> */
    public static function translateOptionRules(): array
    {
        return [
            'languages' => ['sometimes', 'nullable', 'array', 'list', 'min:1'],
            'languages.*' => ['required', 'string', 'max:191'],
            'mode' => ['sometimes', 'string', Rule::in(self::TRANSLATE_MODES)],
        ];
    }

    public function pausedReason(Project $project): ?string
    {
        return $this->spendReservations->pausedReason($project->team_id);
    }

    public static function pausedMessage(string $reason): string
    {
        return match ($reason) {
            AiTranslationBlockNotice::INSUFFICIENT_CREDIT => 'AI translation is paused because your team has no AI credit left.',
            AiTranslationBlockNotice::PAYMENT_FAILED => 'AI translation is paused until your team\'s failed payment is resolved.',
            AiTranslationBlockNotice::SPEND_PAUSED => 'AI translation is currently paused.',
            'key_rejected' => 'AI translation is paused because your team\'s AI provider key was rejected.',
            'plan_required' => 'AI translation is paused because using your team\'s own AI key requires the Cloud plan.',
            default => 'AI translation is currently paused for this team.',
        };
    }

    /**
     * Resolves a list of public UUIDs and/or key names within a project, failing if any are missing.
     *
     * @param  list<string>  $keyIds
     * @param  list<string>  $keyNames
     * @return Collection<int, TranslationKey>
     */
    public function resolveKeys(Project $project, array $keyIds = [], array $keyNames = []): Collection
    {
        $uniqueIds = array_values(array_unique($keyIds));
        $uniqueNames = array_values(array_unique($keyNames));
        $resolved = collect();

        if ($uniqueIds !== []) {
            $byId = $project->translationKeys()->whereIn('public_id', $uniqueIds)->get()->keyBy('public_id');
            $missingIds = array_values(array_diff($uniqueIds, $byId->keys()->all()));
            if ($missingIds !== []) {
                throw ValidationException::withMessages([
                    'key_ids' => 'One or more selected translation keys were not found in this project.',
                ]);
            }
            $resolved = $resolved->merge($byId->values());
        }

        if ($uniqueNames !== []) {
            $byName = $project->translationKeys()
                ->whereIn('key', $uniqueNames)
                ->get()
                ->filter(static fn (TranslationKey $row): bool => in_array($row->key, $uniqueNames, true))
                ->keyBy('key');
            $missingNames = array_values(array_diff($uniqueNames, $byName->keys()->all()));
            if ($missingNames !== []) {
                $sample = implode(', ', array_slice($missingNames, 0, 5));
                throw ValidationException::withMessages([
                    'keys' => "Translation key(s) not found in this project: {$sample}.",
                ]);
            }
            $resolved = $resolved->merge($byName->values());
        }

        return $resolved->unique('id')->values();
    }

    /**
     * Queues AI batch translations for the given keys and optional target languages.
     * Human-edited translations are never overwritten; only missing translations (or existing
     * AI translations in overwrite_ai mode) are queued, always in batch processing mode.
     *
     * @param  Collection<int, TranslationKey>  $keys
     * @param  list<string>|null  $languages
     * @return array{
     *   queued_translations: int,
     *   queued_keys: int,
     *   languages: list<string>,
     *   skipped_already_in_progress: int,
     *   skipped_existing: int,
     *   skipped_missing_source: int,
     * }
     */
    public function translateKeys(
        Project $project,
        Collection $keys,
        ?array $languages = null,
        string $mode = self::TRANSLATE_MODE_MISSING_ONLY,
    ): array {
        if (! in_array($mode, self::TRANSLATE_MODES, true)) {
            throw ValidationException::withMessages(['mode' => 'Choose missing_only or overwrite_ai.']);
        }

        $settings = $this->settings->getForProject($project);
        $defaultLanguage = $settings->default_language;
        $configuredTargets = array_values(array_filter(
            $settings->translated_languages,
            static fn (string $language): bool => $language !== $defaultLanguage,
        ));

        if ($configuredTargets === []) {
            throw new UnprocessableEntityHttpException('Configure at least one target language in Project Settings before translating.');
        }

        $selectedTargets = $configuredTargets;
        if ($languages !== null && $languages !== []) {
            $normalized = [];
            foreach ($languages as $index => $language) {
                $token = $this->normalizeLanguage($language, "languages.{$index}");
                if (! in_array($token, $configuredTargets, true)) {
                    throw ValidationException::withMessages([
                        "languages.{$index}" => 'Select configured target languages only.',
                    ]);
                }
                $normalized[] = $token;
            }
            $selectedTargets = array_values(array_unique($normalized));
        }

        $pausedReason = $this->pausedReason($project);
        if ($pausedReason !== null) {
            throw new AiTranslationPausedException($pausedReason, self::pausedMessage($pausedReason));
        }

        $projectKeys = $keys
            ->filter(static fn (TranslationKey $key): bool => $key->project_id === $project->id)
            ->unique('id')
            ->sortBy('id')
            ->values();

        if ($projectKeys->isEmpty()) {
            return [
                'queued_translations' => 0,
                'queued_keys' => 0,
                'languages' => [],
                'skipped_already_in_progress' => 0,
                'skipped_existing' => 0,
                'skipped_missing_source' => 0,
            ];
        }

        /** @var list<int> $allKeyIds */
        $allKeyIds = $projectKeys->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
        $latestSources = $this->values->getLatestValuesForKeysByLanguage($allKeyIds, $defaultLanguage);

        /** @var list<int> $sourceKeyIds */
        $sourceKeyIds = [];
        $skippedMissingSource = 0;
        foreach ($allKeyIds as $keyId) {
            if ($latestSources->has($keyId)) {
                $sourceKeyIds[] = $keyId;
            } else {
                $skippedMissingSource++;
            }
        }

        $overwriteAi = $mode === self::TRANSLATE_MODE_OVERWRITE_AI;
        $queuedTranslations = 0;
        /** @var array<int, true> $queuedUniqueKeyIds */
        $queuedUniqueKeyIds = [];
        /** @var list<string> $queuedLanguages */
        $queuedLanguages = [];
        $skippedExisting = 0;
        $skippedInProgress = 0;

        if ($sourceKeyIds !== []) {
            foreach ($selectedTargets as $language) {
                $latestTargets = $this->values->getLatestValuesForKeysByLanguage($sourceKeyIds, $language);

                /** @var list<int> $candidateKeyIds */
                $candidateKeyIds = [];
                /** @var array<int, int> $targetVersions */
                $targetVersions = [];

                foreach ($sourceKeyIds as $keyId) {
                    $latest = $latestTargets->get($keyId);
                    if ($latest === null) {
                        $candidateKeyIds[] = $keyId;
                        $targetVersions[$keyId] = 0;

                        continue;
                    }

                    if ($overwriteAi && $latest->is_ai_translation) {
                        $candidateKeyIds[] = $keyId;
                        $targetVersions[$keyId] = (int) $latest->version;

                        continue;
                    }

                    $skippedExisting++;
                }

                if ($candidateKeyIds === []) {
                    continue;
                }

                $pendingRepairIds = $this->repairs->pendingKeyIds($candidateKeyIds, $language);
                $inFlightBatchIds = $this->batches->inFlightKeyIds($candidateKeyIds, $language, '');
                $busyIds = array_values(array_unique([...$pendingRepairIds, ...$inFlightBatchIds]));
                $skippedInProgress += count($busyIds);

                $dispatchableIds = array_values(array_diff($candidateKeyIds, $busyIds));
                if ($dispatchableIds === []) {
                    continue;
                }

                $reservedKeyIds = $this->dispatchLocks->reserveMany($dispatchableIds, $language);
                $skippedInProgress += count($dispatchableIds) - count($reservedKeyIds);

                if ($reservedKeyIds === []) {
                    continue;
                }

                try {
                    // A manual trigger resets prior truncation caps for these keys so they get a fresh attempt.
                    AiTranslationTruncation::query()
                        ->whereIn('translation_key_id', $reservedKeyIds)
                        ->where('language_code', $language)
                        ->delete();

                    (new BatchTranslateTranslationKeysJob(
                        translationKeyIds: $reservedKeyIds,
                        targetLanguage: $language,
                        defaultLanguage: $defaultLanguage,
                        processingMode: AiProcessingMode::Batch,
                        targetVersions: array_intersect_key($targetVersions, array_flip($reservedKeyIds)),
                        forceRetranslate: $overwriteAi,
                    ))->dispatchTracked([$project->id]);
                } catch (Throwable $exception) {
                    foreach ($reservedKeyIds as $keyId) {
                        $this->dispatchLocks->release($keyId, $language);
                    }

                    throw $exception;
                }

                $queuedTranslations += count($reservedKeyIds);
                $queuedLanguages[] = $language;
                foreach ($reservedKeyIds as $keyId) {
                    $queuedUniqueKeyIds[$keyId] = true;
                }
            }
        }

        return [
            'queued_translations' => $queuedTranslations,
            'queued_keys' => count($queuedUniqueKeyIds),
            'languages' => $queuedLanguages,
            'skipped_already_in_progress' => $skippedInProgress,
            'skipped_existing' => $skippedExisting,
            'skipped_missing_source' => $skippedMissingSource,
        ];
    }

    /**
     * Permanently deletes a translation key along with its values, history, QA findings,
     * repairs, question links, and truncation records, and refreshes affected CDN exports.
     *
     * @return array{id: string, key: string, deleted: true}
     */
    public function deleteKey(TranslationKey $key): array
    {
        $project = $key->project()->firstOrFail();
        $keyId = (int) $key->id;
        $publicId = $key->public_id;
        $keyName = $key->key;

        $configuredLanguages = [];
        try {
            $configuredLanguages = $this->settings->getOrderedLanguages($project);
        } catch (UnprocessableEntityHttpException) {
            // Incomplete settings still allow removing keys.
        }

        $lockLanguages = $this->targetLanguages($project);

        DB::transaction(function () use ($project, $keyId, $configuredLanguages, $lockLanguages): void {
            $lockedKey = TranslationKey::query()
                ->where('project_id', $project->id)
                ->whereKey($keyId)
                ->lockForUpdate()
                ->first();

            if ($lockedKey === null) {
                throw (new ModelNotFoundException)->setModel(TranslationKey::class, [$keyId]);
            }

            /** @var list<string> $valueLanguages */
            $valueLanguages = $lockedKey->translationValues()
                ->distinct()
                ->pluck('language_code')
                ->all();

            /** @var list<int> $questionIds */
            $questionIds = TranslationQuestionKey::query()
                ->where('translation_key_id', $keyId)
                ->distinct()
                ->pluck('translation_question_id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            /** @var list<array{project_id: int, language_code: string, spend_key: string}> $pendingRepairs */
            $pendingRepairs = TranslationRepair::query()
                ->where('translation_key_id', $keyId)
                ->get(['project_id', 'language_code', 'spend_key'])
                ->map(static fn (TranslationRepair $repair): array => [
                    'project_id' => (int) $repair->project_id,
                    'language_code' => (string) $repair->language_code,
                    'spend_key' => (string) $repair->spend_key,
                ])
                ->values()
                ->all();

            $lockedKey->delete();

            if ($questionIds !== []) {
                TranslationQuestion::query()
                    ->whereKey($questionIds)
                    ->whereIn('status', [TranslationQuestionStatus::Open, TranslationQuestionStatus::Dismissed])
                    ->whereDoesntHave('keys')
                    ->delete();
            }

            $exportLanguages = array_values(array_intersect($valueLanguages, $configuredLanguages));
            foreach ($exportLanguages as $languageCode) {
                ExportProjectLanguageToCdnJob::schedule($project->id, $languageCode);
            }

            $languagesToRelease = array_values(array_unique([...$lockLanguages, ...$valueLanguages]));
            DB::afterCommit(function () use ($keyId, $languagesToRelease, $pendingRepairs): void {
                if ($pendingRepairs !== []) {
                    $this->repairs->releaseForDeletedKey($pendingRepairs);
                }

                foreach ($languagesToRelease as $languageCode) {
                    $this->dispatchLocks->release($keyId, $languageCode);
                }
            });
        });

        return [
            'id' => $publicId,
            'key' => $keyName,
            'deleted' => true,
        ];
    }

    /**
     * @param  list<array{key:string,value:string,context?:?string,source_language?:string}>  $entries
     * @return list<array{id:string,key:string,version:int}>
     */
    public function upsert(Project $project, array $entries, bool $translate = true): array
    {
        return $this->billing->withSourceKeyCapacity($project, array_column($entries, 'key'), function () use ($project, $entries, $translate): array {
            Project::query()->lockForUpdate()->findOrFail($project->id);
            $source = $this->settings->getForProject($project)->default_language;
            $result = [];
            $sourceWritten = false;
            foreach ($entries as $index => $entry) {
                if (isset($entry['source_language']) && $this->normalizeLanguage($entry['source_language'], "entries.{$index}.sourceLanguage") !== $source) {
                    throw ValidationException::withMessages(['sourceLanguage' => 'Source language must match the project default.']);
                }
                $key = $project->translationKeys()->firstOrNew(['key' => $entry['key']]);
                if ($key->key !== $entry['key']) {
                    throw ValidationException::withMessages([
                        "entries.{$index}.translationKey" => 'The translation key conflicts with a differently spelled key.',
                    ]);
                }

                if (array_key_exists('context', $entry)) {
                    $key->context = $entry['context'];
                }
                $key->save();
                $current = $this->values->getLatestValuesForKey($key)->get($source);
                $version = $current->version ?? 0;
                if ($current?->translation_value !== $entry['value']) {
                    $this->values->createSourceVersion($key, [
                        'language_code' => $source, 'value' => $entry['value'], 'expected_version' => $version,
                    ]);
                    $sourceWritten = true;
                    $version++;
                } elseif ($key->wasChanged('context')) {
                    app(TranslationQaService::class)->recheck($key);
                }
                $result[] = ['id' => $key->public_id, 'key' => $key->key, 'version' => $version];
            }
            if ($sourceWritten) {
                ExportProjectLanguageToCdnJob::schedule($project->id, $source);
            }
            if ($translate) {
                AutotranslateProjectJob::dispatch($project->id, includeRecentKeys: true)->afterCommit();
            }

            return $result;
        });
    }
}
