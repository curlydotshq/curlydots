<?php

namespace App\Modules\Translations\Services\Qa;

use App\Models\Project;
use App\Modules\AiCredentials\Exceptions\ProviderKeyInOutputException;
use App\Modules\AiUsage\Contracts\AiCredentialResolver;
use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\AiUsage\Data\AiTokenUsage;
use App\Modules\AiUsage\Data\AiUsageContext;
use App\Modules\AiUsage\Enums\AiProcessingMode;
use App\Modules\AiUsage\Enums\AiSpendReservation;
use App\Modules\AiUsage\Enums\AiUsageFeature;
use App\Modules\AiUsage\Enums\AiUsageStatus;
use App\Modules\AiUsage\Exceptions\AiCredentialsUnavailableException;
use App\Modules\AiUsage\Exceptions\AiSpendNotAllowedException;
use App\Modules\AiUsage\Exceptions\AiSpendReservationRefusedException;
use App\Modules\AiUsage\Exceptions\UnpricedPlatformModelException;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\AiUsage\Services\AiUsageRecorder;
use App\Modules\Projects\Services\LanguageCatalogService;
use App\Modules\Projects\Services\LanguageTokenService;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Data\TranslationQaIssue;
use App\Modules\Translations\Enums\TranslationQaCheck;
use App\Modules\Translations\Enums\TranslationQaConfidence;
use App\Modules\Translations\Enums\TranslationQaSeverity;
use App\Modules\Translations\Exceptions\AiProviderRequestException;
use App\Modules\Translations\Exceptions\JudgeUnansweredException;
use App\Modules\Translations\Exceptions\RateLimitException;
use App\Modules\Translations\Exceptions\TranslationCheckPausedException;
use App\Modules\Translations\Models\AiTranslationOutput;
use App\Modules\Translations\Models\TranslationGlossary;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use App\Modules\Translations\Services\AiSpendReservations;
use App\Modules\Translations\Services\AiTranslationPriceGuard;
use App\Modules\Translations\Services\AiTranslationResultWriter;
use App\Modules\Translations\Services\LocalTermExtractor;
use App\Modules\Translations\Services\UserGlossary;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Throwable;

/**
 * Runs high-impact AI quality checks on imported translations, and on AI translations once
 * they are stored, using the team's configured provider (OpenAI Decisions API, Gemini
 * Decisions API, or Anthropic Haiku). An AI translation with a confirmed error gets one
 * correction. What is left is stored as regular TranslationQaFindings.
 */
class AiTranslationQaService
{
    private const HOLD_SECONDS = 1800;

    private const REQUEST_TIMEOUT_SECONDS = 120;

    private const MAX_GLOSSARY_TERMS_PER_ITEM = 3;

    /** Approximate per-question instruction overhead in bytes for spend reservation sizing. */
    private const QUESTION_OVERHEAD_BYTES = 400;

    /** From here on a check starts no request it may have to wait for; the job may run 300 seconds. */
    private const STOP_AFTER_SECONDS = 290;

    /** Longer than the job may be tried again. */
    private const KEEP_PROGRESS_SECONDS = 90000;

    /** Maximum serialized item bytes per QA request so long texts stay well inside provider limits. */
    private const MAX_BATCH_BYTES = 120_000;

    public function __construct(
        private AiQaGatewayFactory $gateways,
        private AiCredentialResolver $credentialResolver,
        private AiTranslationPriceGuard $priceGuard,
        private AiSpendReservations $spendReservations,
        private AiUsageRecorder $usageRecorder,
        private TranslationValueRepository $values,
        private TranslationQaService $qaService,
        private ProjectSettingsService $projectSettings,
        private LanguageTokenService $languageTokens,
        private LanguageCatalogService $languageCatalog,
        private UserGlossary $userGlossary,
        private LocalTermExtractor $localTermExtractor,
        private AiQaJudge $judge,
        private TranslationRepairService $repairs,
        private AiTranslationResultWriter $resultWriter,
    ) {}

    /**
     * @param  list<int>  $translationKeyIds
     * @param  bool  $aiTranslations  which of these to check: the AI translations or the others
     * @param  string|null  $runId  a later call with the same ID continues this check without paying again for what it already has
     *
     * @throws TranslationCheckPausedException when the check has to continue later
     */
    public function check(Project $project, string $sourceLanguage, string $targetLanguage, array $translationKeyIds, bool $aiTranslations, ?string $runId = null): int
    {
        $startedAt = hrtime(true);
        $teamId = (int) $project->team_id;
        if ($teamId < 1) {
            return 0;
        }

        try {
            $credentials = $this->credentialResolver->forTeam($teamId);
        } catch (AiCredentialsUnavailableException) {
            return 0;
        }

        $progressKey = 'translation-qa-progress:'.($runId ?? Str::uuid());
        /** @var array{screened: array<array-key, array{versions: string, item: array{id: string, key: string, source: string, target: string, glossary_terms: list<array{term: string, translations: list<string>, meaning: ?string, meanings?: list<?string>, used?: list<string>}>, code_context?: string}, findings: list<array{check: string, confidence: string, expected: ?string, glossary_index: ?int}>}>, done: array<array-key, true>} $progress */
        $progress = Cache::get($progressKey, ['screened' => [], 'done' => []]);
        $isResumed = $progress['screened'] !== [];

        if (! $this->gateways->supports($credentials->provider) || (! $isResumed && ! $this->judge->supports($credentials->provider, $teamId))) {
            return 0;
        }

        $qaModel = (string) config("ai_translation.qa.models.{$credentials->provider}", '');
        if ($qaModel === '') {
            return 0;
        }

        $qaCredentials = $credentials->withModel($qaModel);

        if (! $this->spendReservations->mayStart($teamId, $qaCredentials->source)) {
            return ! $isResumed ? 0 : throw $this->pausedForCredit(waiting: false);
        }

        try {
            foreach ([$qaModel, ...$this->judge->models($credentials->provider)] as $model) {
                $this->priceGuard->ensurePriced($credentials->withModel($model), $teamId);
            }
        } catch (UnpricedPlatformModelException) {
            return 0;
        }

        try {
            $settings = $this->projectSettings->getForProject($project);
        } catch (UnprocessableEntityHttpException) {
            return 0;
        }

        $sourceValues = $this->values->getLatestValuesForKeysByLanguage($translationKeyIds, $sourceLanguage);
        $targetValues = $this->values->getLatestValuesForKeysByLanguage($translationKeyIds, $targetLanguage);

        $keys = $project->translationKeys()
            ->whereIn('id', $translationKeyIds)
            ->orderBy('id')
            ->get();

        $glossaryMap = $this->glossaryTerms($project, $sourceLanguage, $targetLanguage);
        $items = [];
        /** @var array<string, array{key: TranslationKey, source: TranslationValue, target: TranslationValue}> $recordsById */
        $recordsById = [];

        foreach ($keys as $translationKey) {
            $source = $sourceValues->get($translationKey->id);
            $target = $targetValues->get($translationKey->id);

            if ($source === null || $target === null || $target->is_ai_translation !== $aiTranslations) {
                continue;
            }

            if (trim($source->translation_value) === '' || trim($target->translation_value) === '') {
                continue;
            }

            $itemId = (string) $translationKey->id;
            $recordsById[$itemId] = [
                'key' => $translationKey,
                'source' => $source,
                'target' => $target,
            ];

            if (isset($progress['screened'][$itemId])) {
                continue;
            }

            $glossaryTerms = $this->matchGlossaryTerms($source->translation_value, $target->translation_value, $glossaryMap);
            $items[] = [
                'id' => $itemId,
                'key' => $translationKey->key,
                'source' => $source->translation_value,
                'target' => $target->translation_value,
                'glossary_terms' => $glossaryTerms,
                ...$this->wordingChoices($glossaryTerms) > 0 ? ['code_context' => CodeContextExcerpt::for($translationKey)] : [],
            ];
        }

        if ($recordsById === []) {
            return 0;
        }

        $languageRules = trim($settings->translation_rules."\n\n".$this->targetRules($settings->target_language_rules, $targetLanguage));
        $context = [
            'source_language' => $this->languageLabel($sourceLanguage),
            'target_language' => $this->languageLabel($targetLanguage),
            'source_language_name' => $this->languageName($sourceLanguage),
            'target_language_name' => $this->languageName($targetLanguage),
            'project_context' => trim($settings->translation_context),
            'language_rules' => $languageRules,
        ];

        $batchSize = max(1, (int) config('ai_translation.qa.batch_size', 50));
        $maxQuestions = match ($qaCredentials->provider) {
            'openai' => 350,
            'gemini' => 900,
            default => 1000,
        };
        $gateway = $this->gateways->gateway($qaCredentials->provider, $qaCredentials);
        $evidence = new AiQaEvidence($this->values, $this->languageTokens, $this->languageCatalog, $project, $sourceLanguage, $targetLanguage);
        $checked = 0;

        try {
            $checked += $this->judgeScreened($project, $credentials->provider, $sourceLanguage, $targetLanguage, array_keys(array_diff_key($progress['screened'], $progress['done'])), $progress, $progressKey, $recordsById, $context, $aiTranslations, $evidence, $startedAt);

            foreach ($this->chunkBatches($items, $batchSize, $maxQuestions, $context, $qaCredentials->provider) as $batch) {
                // Two requests, one after the other.
                $this->ensureTimeFor(2 * self::REQUEST_TIMEOUT_SECONDS, $startedAt);
                $batchResult = $this->evaluateBatch($project, $targetLanguage, $qaCredentials, $gateway, $batch, $recordsById, $context);
                if ($batchResult['status'] === 'skipped_batch') {
                    continue;
                }

                if ($batchResult['status'] === 'stop_run') {
                    break;
                }

                foreach ($batch as $item) {
                    $progress['screened'][$item['id']] = [
                        'versions' => $this->versions($recordsById[$item['id']]),
                        'item' => $item,
                        'findings' => $batchResult['findings'][$item['id']] ?? [],
                    ];
                }

                Cache::put($progressKey, $progress, self::KEEP_PROGRESS_SECONDS);
                AiTranslationOutput::query()->where('spend_key', $batchResult['spend_key'])->delete();

                $checked += $this->judgeScreened($project, $credentials->provider, $sourceLanguage, $targetLanguage, array_column($batch, 'id'), $progress, $progressKey, $recordsById, $context, $aiTranslations, $evidence, $startedAt);
            }
        } catch (AiSpendReservationRefusedException $exception) {
            throw $this->pausedForCredit($exception->waiting);
        } catch (AiSpendNotAllowedException) {
            throw $this->pausedForCredit(waiting: false);
        } catch (AiCredentialsUnavailableException|UnpricedPlatformModelException) {
            // Waiting would not change this.
        }

        Cache::forget($progressKey);

        return $checked;
    }

    /**
     * Has the suspicions about these texts judged, stores what is confirmed and corrects AI
     * translations, text by text, so an interruption loses at most the current one.
     *
     * @param  list<array-key>  $itemIds
     * @param  array{screened: array<array-key, array{versions: string, item: array{id: string, key: string, source: string, target: string, glossary_terms: list<array{term: string, translations: list<string>, meaning: ?string, meanings?: list<?string>, used?: list<string>}>, code_context?: string}, findings: list<array{check: string, confidence: string, expected: ?string, glossary_index: ?int}>}>, done: array<array-key, true>}  $progress
     * @param  array<array-key, array{key: TranslationKey, source: TranslationValue, target: TranslationValue}>  $recordsById
     * @param  array{source_language: string, target_language: string, source_language_name: string, target_language_name: string, project_context: ?string, language_rules: ?string}  $context
     */
    private function judgeScreened(Project $project, string $provider, string $sourceLanguage, string $targetLanguage, array $itemIds, array &$progress, string $progressKey, array $recordsById, array $context, bool $aiTranslations, AiQaEvidence $evidence, int $startedAt): int
    {
        $checked = 0;

        foreach ($itemIds as $itemId) {
            $record = $recordsById[$itemId] ?? null;
            ['versions' => $versions, 'item' => $item, 'findings' => $findings] = $progress['screened'][$itemId];

            // Edited or corrected since it was screened.
            if ($record === null || $versions !== $this->versions($record)) {
                continue;
            }

            $issues = [];
            $isComplete = true;

            foreach ($findings as $finding) {
                // A wrong meaning takes both judges.
                $this->ensureTimeFor(2 * AiQaJudge::REQUEST_TIMEOUT_SECONDS, $startedAt);

                try {
                    $issue = $this->issue($project, $provider, $targetLanguage, $finding, $item, $context, $record['key'], $evidence);
                } catch (JudgeUnansweredException) {
                    $isComplete = false;

                    continue;
                }

                if ($issue !== null) {
                    $issues[] = $issue;
                }
            }

            $isCurrent = $this->qaService->storeAiIssues($record['key'], $record['source'], $record['target'], $issues, $isComplete);
            $checked++;

            // Only what a judge confirmed is worth a correction, and only that can be judged again.
            // A correction would hide what a judge did not answer about.
            $attempted = $aiTranslations && $isCurrent && $isComplete
                ? $this->qaService->unsettledIssues($record['key'], $record['target']->language_code, array_values(array_filter($issues, fn (TranslationQaIssue $issue): bool => $this->judge->decides($issue->check))))
                : [];

            if ($attempted !== []) {
                $this->ensureTimeFor(TranslationRepairService::REQUEST_TIMEOUT_SECONDS, $startedAt);

                // Another one when a person dismissed one of the errors meanwhile.
                $spendKey = 'standard:correction:'.sha1($versions.'|'.implode(',', array_map(static fn (TranslationQaIssue $issue): string => $issue->fingerprint(), $attempted)));
                $correction = $this->repairs->correctStored($spendKey, $record['key'], $sourceLanguage, $targetLanguage, $item['source'], $item['target'], $attempted);

                if (! $this->replace($project, $provider, $targetLanguage, $item, $context, $record, $attempted, $correction, $evidence, $startedAt)) {
                    $this->qaService->markRepairAttempted($record['key'], $record['target']->language_code, $attempted, $record['target']);
                }

                AiTranslationOutput::query()->where('spend_key', $spendKey)->delete();
            }

            if ($findings !== []) {
                $progress['done'][$itemId] = true;
                Cache::put($progressKey, $progress, self::KEEP_PROGRESS_SECONDS);
            }
        }

        return $checked;
    }

    /**
     * @param  array{key: TranslationKey, source: TranslationValue, target: TranslationValue}  $record
     */
    private function versions(array $record): string
    {
        return "{$record['source']->id}:{$record['target']->id}";
    }

    private function ensureTimeFor(int $seconds, int $startedAt): void
    {
        if ((hrtime(true) - $startedAt) / 1_000_000_000 + $seconds > self::STOP_AFTER_SECONDS) {
            throw new TranslationCheckPausedException(0);
        }
    }

    private function pausedForCredit(bool $waiting): TranslationCheckPausedException
    {
        return new TranslationCheckPausedException($waiting ? 60 : (int) config('ai_translation.spend_deferral.delay_seconds', 900));
    }

    /**
     * What to report about a finding, or null when the judge does not confirm it.
     *
     * @param  array{check: string, confidence: string, expected: ?string, glossary_index: ?int}  $finding
     * @param  array{id: string, key: string, source: string, target: string, glossary_terms: list<array{term: string, translations: list<string>, meaning: ?string, meanings?: list<?string>, used?: list<string>}>, code_context?: string}  $item
     * @param  array{source_language: string, target_language: string, source_language_name: string, target_language_name: string, project_context: ?string, language_rules: ?string}  $context
     */
    private function issue(Project $project, string $provider, string $targetLanguage, array $finding, array $item, array $context, TranslationKey $translationKey, AiQaEvidence $evidence): ?TranslationQaIssue
    {
        $check = TranslationQaCheck::from($finding['check']);
        $isJudged = $this->judge->decides($check);
        $explanation = $isJudged ? $this->judge->confirm(
            $project,
            $provider,
            $targetLanguage,
            $check,
            $item,
            $context,
            $item['glossary_terms'][$finding['glossary_index'] ?? -1] ?? null,
            $check === TranslationQaCheck::MeaningMismatch ? $evidence->for($translationKey) : '',
            $check === TranslationQaCheck::ToneMismatch ? '' : CodeContextExcerpt::for($translationKey),
        ) : null;

        if ($isJudged && $explanation === null) {
            return null;
        }

        return new TranslationQaIssue(
            check: $check,
            severity: match ($check) {
                TranslationQaCheck::MeaningMismatch, TranslationQaCheck::Untranslated => TranslationQaSeverity::Error,
                default => TranslationQaSeverity::Warning,
            },
            confidence: $isJudged ? TranslationQaConfidence::High : TranslationQaConfidence::from($finding['confidence']),
            repairable: true,
            expected: $finding['expected'],
            actual: $explanation,
        );
    }

    /**
     * Stores the correction of an AI translation when the judge finds none of the errors in it
     * any more, nor a wrong meaning. Without an answer from the judge it is not stored.
     *
     * @param  array{id: string, key: string, source: string, target: string, glossary_terms: list<array{term: string, translations: list<string>, meaning: ?string, meanings?: list<?string>, used?: list<string>}>, code_context?: string}  $item
     * @param  array{source_language: string, target_language: string, source_language_name: string, target_language_name: string, project_context: ?string, language_rules: ?string}  $context
     * @param  array{key: TranslationKey, source: TranslationValue, target: TranslationValue}  $record
     * @param  list<TranslationQaIssue>  $issues
     * @return bool whether the checked translation is no longer the current one
     */
    private function replace(Project $project, string $provider, string $targetLanguage, array $item, array $context, array $record, array $issues, ?string $correction, AiQaEvidence $evidence, int $startedAt): bool
    {
        if ($correction === null || $correction === trim($item['target'])) {
            return false;
        }

        $corrected = [...$item, 'target' => $correction];
        $checks = array_unique([TranslationQaCheck::MeaningMismatch, ...array_map(static fn (TranslationQaIssue $issue): TranslationQaCheck => $issue->check, $issues)], SORT_REGULAR);

        foreach ($checks as $check) {
            $glossaryTerms = $check === TranslationQaCheck::TerminologyInconsistency
                ? array_filter(array_map(fn (array $term): ?array => $this->openTerm(UserGlossary::normalize($this->localTermExtractor->visibleText($correction)), $term), $item['glossary_terms']))
                : [null];

            foreach ($glossaryTerms as $glossaryTerm) {
                $this->ensureTimeFor(2 * AiQaJudge::REQUEST_TIMEOUT_SECONDS, $startedAt);

                try {
                    if ($this->judge->confirm($project, $provider, $targetLanguage, $check, $corrected, $context, $glossaryTerm, $check === TranslationQaCheck::MeaningMismatch ? $evidence->for($record['key']) : '', $check === TranslationQaCheck::ToneMismatch ? '' : CodeContextExcerpt::for($record['key'])) !== null) {
                        return false;
                    }
                } catch (JudgeUnansweredException) {
                    return false;
                }
            }
        }

        try {
            DB::transaction(function () use ($record, $correction, $issues): void {
                $latestSourceId = TranslationValue::query()
                    ->where('translation_key_id', $record['key']->id)
                    ->where('language_code', $record['source']->language_code)
                    ->orderByDesc('version')
                    ->lockForUpdate()
                    ->value('id');

                if ((int) $latestSourceId !== (int) $record['source']->id) {
                    throw new ConflictHttpException('The source text changed during the check.');
                }

                if (count($this->qaService->unsettledIssues($record['key'], $record['target']->language_code, $issues)) !== count($issues)) {
                    throw new ConflictHttpException('Someone dismissed an error during the check.');
                }

                $this->resultWriter->write($record['key'], $record['target']->language_code, $correction, (int) $record['target']->version, $record['source']->id, $record['target']->answered_question_id);
            });
        } catch (ConflictHttpException) {
            // Someone changed this translation or its source, or dismissed an error, meanwhile; theirs stays.
            return true;
        } catch (ProviderKeyInOutputException $exception) {
            report($exception);

            return false;
        }

        return true;
    }

    /**
     * Splits items into batches bounded by item count, question count, and byte size so
     * no provider question cap or context window is silently truncated.
     *
     * @param  list<array{id: string, key: string, source: string, target: string, glossary_terms: list<array{term: string, translations: list<string>, meaning: ?string, meanings?: list<?string>, used?: list<string>}>, code_context?: string}>  $items
     * @param  array{source_language: string, target_language: string, source_language_name: string, target_language_name: string, project_context: ?string, language_rules: ?string}  $context
     * @return list<list<array{id: string, key: string, source: string, target: string, glossary_terms: list<array{term: string, translations: list<string>, meaning: ?string, meanings?: list<?string>, used?: list<string>}>, code_context?: string}>>
     */
    private function chunkBatches(array $items, int $maxItems, int $maxQuestions, array $context, string $provider): array
    {
        $batches = [];
        $current = [];
        $currentQuestions = 0;
        $currentBytes = 0;

        foreach ($items as $item) {
            $itemQuestions = $this->questionCount($item, $context);
            $itemBytes = strlen($item['key']) + strlen($item['source']) + strlen($item['target']) + strlen($item['code_context'] ?? '') + 128
                + $this->repeatedBytes($item, $context, $provider);

            if ($current !== [] && (count($current) >= $maxItems || $currentQuestions + $itemQuestions > $maxQuestions || $currentBytes + $itemBytes > self::MAX_BATCH_BYTES)) {
                $batches[] = $current;
                $current = [];
                $currentQuestions = 0;
                $currentBytes = 0;
            }

            $current[] = $item;
            $currentQuestions += $itemQuestions;
            $currentBytes += $itemBytes;
        }

        if ($current !== []) {
            $batches[] = $current;
        }

        return $batches;
    }

    /**
     * @param  array{id: string, key: string, source: string, target: string, glossary_terms: list<array{term: string, translations: list<string>, meaning: ?string, meanings?: list<?string>, used?: list<string>}>, code_context?: string}  $item
     * @param  array{source_language: string, target_language: string, source_language_name: string, target_language_name: string, project_context: ?string, language_rules: ?string}  $context
     */
    private function questionCount(array $item, array $context): int
    {
        return 3 + count($item['glossary_terms']) + (trim((string) $context['language_rules']) !== '' ? 1 : 0);
    }

    /**
     * What questions about an item repeat from the shared input: the meaning and glossary
     * questions for a Decisions API carry their own texts.
     *
     * @param  array{id: string, key: string, source: string, target: string, glossary_terms: list<array{term: string, translations: list<string>, meaning: ?string, meanings?: list<?string>, used?: list<string>}>, code_context?: string}  $item
     * @param  array{source_language: string, target_language: string, source_language_name: string, target_language_name: string, project_context: ?string, language_rules: ?string}  $context
     */
    private function repeatedBytes(array $item, array $context, string $provider): int
    {
        if ($provider === 'anthropic') {
            return 0;
        }

        return (2 + count($item['glossary_terms'])) * (strlen($item['source']) + strlen($item['target']))
            + $this->wordingChoices($item['glossary_terms']) * strlen($item['code_context'] ?? '')
            + strlen((string) $context['project_context']);
    }

    /**
     * @param  list<array{id: string, key: string, source: string, target: string, glossary_terms: list<array{term: string, translations: list<string>, meaning: ?string, meanings?: list<?string>, used?: list<string>}>, code_context?: string}>  $batch
     * @param  array<array-key, array{key: TranslationKey, source: TranslationValue, target: TranslationValue}>  $recordsById
     * @param  array{source_language: string, target_language: string, source_language_name: string, target_language_name: string, project_context: ?string, language_rules: ?string}  $context
     * @return array{status: 'ok', findings: array<array-key, list<array{check: string, confidence: string, expected: ?string, glossary_index: ?int}>>, spend_key: string}|array{status: 'skipped_batch'|'stop_run'} findings by item ID
     */
    private function evaluateBatch(
        Project $project,
        string $targetLanguage,
        AiProviderCredentials $credentials,
        AiQaGateway $gateway,
        array $batch,
        array $recordsById,
        array $context,
    ): array {
        // Deterministic spend key per exact set of (source_value_id, target_value_id) pairs
        // so retrying a rate-limited or interrupted job never double-charges completed batches.
        $versionPairs = [];
        $questionBytes = 0;
        foreach ($batch as $item) {
            $record = $recordsById[$item['id']];
            $versionPairs[] = $this->versions($record);
            $questionBytes += $this->questionCount($item, $context) * self::QUESTION_OVERHEAD_BYTES
                + $this->repeatedBytes($item, $context, $credentials->provider);
        }
        sort($versionPairs);

        $spendKey = 'qa:'.sha1($project->id.'|'.$targetLanguage.'|'.implode(',', $versionPairs));
        $usageContext = new AiUsageContext(
            teamId: $project->team_id,
            projectId: $project->id,
            languageCode: $targetLanguage,
            feature: AiUsageFeature::TranslationQa,
            spendKey: $spendKey,
        );

        $serializedInput = (json_encode(['context' => $context, 'items' => $batch], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '')
            .str_repeat('q', $questionBytes);
        $contextHash = sha1($credentials->model.$serializedInput);
        $kept = AiTranslationOutput::query()->where('spend_key', $spendKey)->where('source_context_hash', $contextHash)->first();

        if ($kept !== null) {
            return ['status' => 'ok', 'findings' => json_decode((string) $kept->response, true, flags: JSON_THROW_ON_ERROR), 'spend_key' => $spendKey];
        }

        $reservation = $this->spendReservations->reserve($spendKey, (int) $project->team_id, $credentials, $serializedInput, self::HOLD_SECONDS);

        if ($reservation === AiSpendReservation::AlreadySettled) {
            return ['status' => 'skipped_batch'];
        }

        if ($reservation === AiSpendReservation::Waiting) {
            throw new AiSpendReservationRefusedException((int) $project->team_id, $spendKey, waiting: true);
        }

        if ($reservation !== AiSpendReservation::Held) {
            return ['status' => 'stop_run'];
        }

        $startedAt = hrtime(true);

        try {
            $result = $gateway->evaluate($credentials, $batch, $context, self::REQUEST_TIMEOUT_SECONDS);
        } catch (RateLimitException $exception) {
            $this->recordUsage($usageContext, $credentials, $startedAt, AiUsageStatus::Failed, new AiTokenUsage, null, 'rate_limited');
            $this->spendReservations->release($spendKey);

            throw $exception;
        } catch (AiSpendNotAllowedException|AiSpendReservationRefusedException) {
            $this->spendReservations->release($spendKey);

            return ['status' => 'stop_run'];
        } catch (AiProviderRequestException $exception) {
            $record = $this->recordUsage($usageContext, $credentials, $startedAt, AiUsageStatus::Failed, new AiTokenUsage, null, $exception->errorCode);
            $this->spendReservations->finish($spendKey, $record);

            if ($exception->errorCode === 'http_401' || $exception->errorCode === 'http_403') {
                // A 403 may only mean that the key cannot use this model.
                if ($exception->errorCode === 'http_401') {
                    $this->credentialResolver->reportRejected($credentials);
                }

                return ['status' => 'stop_run'];
            }

            // Propagate transient 5xx failures so the queued job retries with backoff.
            if (preg_match('/^http_5\d\d$/', $exception->errorCode) === 1) {
                throw $exception;
            }

            // Per-batch content/4xx/refusal errors skip only this batch so the rest of the catalog still completes.
            report($exception);

            return ['status' => 'skipped_batch'];
        } catch (Throwable $exception) {
            $record = $this->recordUsage($usageContext, $credentials, $startedAt, AiUsageStatus::Failed, new AiTokenUsage, null, 'provider_error');
            $this->spendReservations->finish($spendKey, $record);
            report($exception);

            return ['status' => 'skipped_batch'];
        }

        $findings = [];
        foreach ($result['findings'] as $finding) {
            $findings[$finding['id']][] = [
                'check' => $finding['check']->value,
                'confidence' => $finding['confidence']->value,
                'expected' => $finding['expected'],
                'glossary_index' => $finding['glossary_index'] ?? null,
            ];
        }

        // Together, so a crash never loses a paid result.
        DB::transaction(function () use ($usageContext, $credentials, $startedAt, $result, $spendKey, $contextHash, $findings): void {
            $record = $this->recordUsage($usageContext, $credentials, $startedAt, AiUsageStatus::Succeeded, $result['usage'], $result['provider_request_id']);
            $this->spendReservations->finish($spendKey, $record);
            AiTranslationOutput::query()->updateOrCreate(['spend_key' => $spendKey], [
                'source_context_hash' => $contextHash,
                'response' => json_encode($findings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]);
        });

        return ['status' => 'ok', 'findings' => $findings, 'spend_key' => $spendKey];
    }

    private function recordUsage(
        AiUsageContext $context,
        AiProviderCredentials $credentials,
        int $startedAt,
        AiUsageStatus $status,
        AiTokenUsage $usage,
        ?string $providerRequestId = null,
        ?string $errorCode = null,
    ): AiUsageRecord {
        $durationMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

        return $this->usageRecorder->record(
            context: $context,
            provider: $credentials->provider,
            model: (string) $credentials->model,
            processingMode: AiProcessingMode::Standard,
            credentialSource: $credentials->source,
            status: $status,
            usage: $usage,
            providerRequestId: $providerRequestId,
            errorCode: $errorCode,
            durationMs: max(0, $durationMs),
        );
    }

    /**
     * Combines generated and user glossary terms for the language pair, preserving all
     * allowed senses (primary + alternatives) so multi-sense terms do not cause false
     * terminology findings. User entries take precedence and deletions remove generated terms.
     *
     * @return array<string, array{translations: list<string>, meaning: ?string, meanings?: list<?string>}>
     */
    private function glossaryTerms(Project $project, string $sourceLanguage, string $targetLanguage): array
    {
        $terms = [];
        $generated = TranslationGlossary::query()->firstWhere([
            'project_id' => $project->id,
            'source_language' => $sourceLanguage,
            'target_language' => $targetLanguage,
        ]);

        foreach ($generated->terms ?? [] as $term => $answer) {
            if (! is_array($answer)) {
                continue;
            }

            $entry = $this->glossaryEntry([['translation' => $answer['translation'], 'meaning' => $answer['meaning'] ?? null], ...$answer['alternatives'] ?? []]);
            if ($entry !== null) {
                $terms[UserGlossary::normalize((string) $term)] = $entry;
            }
        }

        foreach ($this->userGlossary->forTarget($this->userGlossary->entries($project, $sourceLanguage), $targetLanguage) as $entry) {
            $normalized = UserGlossary::normalize($entry->term);
            if ($entry->senses === null) {
                unset($terms[$normalized]);

                continue;
            }

            $userEntry = $this->glossaryEntry($entry->senses);
            if ($userEntry !== null) {
                $terms[$normalized] = $userEntry;
            }
        }

        return $terms;
    }

    /**
     * @param  array<array-key, array{translation: string, meaning?: ?string}>  $senses
     * @return array{translations: list<string>, meaning: ?string, meanings: list<?string>}|null
     */
    private function glossaryEntry(array $senses): ?array
    {
        $meanings = [];

        foreach ($senses as $sense) {
            $translation = trim($sense['translation']);

            if ($translation !== '') {
                $meanings[$translation][] = trim((string) ($sense['meaning'] ?? ''));
            }
        }

        return $meanings === [] ? null : [
            'translations' => array_map(strval(...), array_keys($meanings)),
            'meaning' => array_values($senses)[0]['meaning'] ?? null,
            'meanings' => array_values(array_map(static fn (array $ofWording): ?string => implode('; ', array_unique(array_filter($ofWording))) ?: null, $meanings)),
        ];
    }

    /**
     * The term as a question about this target text: either it uses no agreed wording, or only
     * some of several, which may belong to another meaning. Null when there is nothing to ask.
     *
     * @param  array{term: string, translations: list<string>, meaning: ?string, meanings?: list<?string>, used?: list<string>}  $term
     * @return array{term: string, translations: list<string>, meaning: ?string, meanings?: list<?string>, used?: list<string>}|null
     */
    private function openTerm(string $targetText, array $term): ?array
    {
        unset($term['used']);
        $used = array_values(array_filter($term['translations'], fn (string $translation): bool => $this->usesWording($targetText, [$translation])));

        if ($used === []) {
            return $term;
        }

        // Without a meaning for every wording nobody can tell which one is right.
        $meanings = array_filter($term['meanings'] ?? [], static fn (?string $meaning): bool => $meaning !== null);

        return count($used) === count($term['translations']) || count($meanings) !== count($term['translations']) ? null : [...$term, 'used' => $used];
    }

    /**
     * @param  list<array{term: string, translations: list<string>, meaning: ?string, meanings?: list<?string>, used?: list<string>}>  $glossaryTerms
     */
    private function wordingChoices(array $glossaryTerms): int
    {
        return count(array_filter($glossaryTerms, GlossaryWordings::isChoice(...)));
    }

    /**
     * The glossary terms the source text uses and the target text does not visibly translate
     * as agreed, then those where it uses only some of several wordings. Placeholders and markup count in neither text.
     *
     * @param  array<string, array{translations: list<string>, meaning: ?string, meanings?: list<?string>}>  $glossaryMap
     * @return list<array{term: string, translations: list<string>, meaning: ?string, meanings?: list<?string>, used?: list<string>}>
     */
    private function matchGlossaryTerms(string $sourceText, string $targetText, array $glossaryMap): array
    {
        if ($glossaryMap === []) {
            return [];
        }

        $matched = [];
        $choices = [];
        $sourceText = UserGlossary::normalize($this->localTermExtractor->visibleText($sourceText));
        $targetText = UserGlossary::normalize($this->localTermExtractor->visibleText($targetText));

        foreach ($glossaryMap as $term => $entry) {
            if ($term === '' || ! str_contains($sourceText, $term)) {
                continue;
            }

            $openTerm = UserGlossary::mentions($sourceText, $term) ? $this->openTerm($targetText, ['term' => $term, ...$entry]) : null;

            if ($openTerm === null) {
                continue;
            }

            if (GlossaryWordings::isChoice($openTerm)) {
                $choices[] = $openTerm;

                continue;
            }

            $matched[] = $openTerm;
            if (count($matched) >= self::MAX_GLOSSARY_TERMS_PER_ITEM) {
                break;
            }
        }

        return array_slice([...$matched, ...$choices], 0, self::MAX_GLOSSARY_TERMS_PER_ITEM);
    }

    /**
     * A wording may continue, as "Seite" does in "Seiten" and "Seitennummer", but must start a
     * word: "Montag" does not use "Tag".
     *
     * @param  list<string>  $translations
     */
    private function usesWording(string $targetText, array $translations): bool
    {
        $wordings = implode('|', array_map(
            static fn (string $translation): string => preg_quote(UserGlossary::normalize($translation), '/'),
            $translations,
        ));

        return preg_match('/(?:(?<![\p{L}\p{M}\p{N}])|(?<='.UserGlossary::UNSPACED_SCRIPTS.'))(?:'.$wordings.')/u', $targetText) === 1;
    }

    /**
     * @param  array<string, string>  $targetRules
     */
    private function targetRules(array $targetRules, string $targetLanguage): string
    {
        return trim((string) ($targetRules[$targetLanguage] ?? ''));
    }

    private function languageName(string $language): string
    {
        return $this->languageCatalog->labelForTag($this->languageTokens->parseTokenOrLanguage($language)['l']);
    }

    private function languageLabel(string $language): string
    {
        $parsed = $this->languageTokens->parseTokenOrLanguage($language);

        return sprintf(
            '%s (%s, formality: %s)',
            $this->languageCatalog->labelForTag($parsed['l']),
            $parsed['l'],
            $this->languageTokens->formalityLabel($parsed['f']),
        );
    }
}
