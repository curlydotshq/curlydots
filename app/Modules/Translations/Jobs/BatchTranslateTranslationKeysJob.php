<?php

namespace App\Modules\Translations\Jobs;

use App\Modules\AiCredentials\Services\KeyDeployment;
use App\Modules\AiUsage\Contracts\AiCredentialResolver;
use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\AiUsage\Enums\AiProcessingMode;
use App\Modules\AiUsage\Exceptions\AiCredentialsUnavailableException;
use App\Modules\AiUsage\Exceptions\AiSpendAlreadySettledException;
use App\Modules\AiUsage\Exceptions\AiSpendNotAllowedException;
use App\Modules\AiUsage\Exceptions\AiSpendReservationRefusedException;
use App\Modules\AiUsage\Exceptions\UnpricedPlatformModelException;
use App\Modules\Billing\Models\CreditHold;
use App\Modules\Translations\Data\AiTranslationQuestion;
use App\Modules\Translations\Data\AiTranslationResult;
use App\Modules\Translations\Enums\TranslationSyncRunStatus;
use App\Modules\Translations\Exceptions\AiOutputTruncatedException;
use App\Modules\Translations\Exceptions\AiProviderRequestException;
use App\Modules\Translations\Exceptions\RateLimitException;
use App\Modules\Translations\Exceptions\TeamAiCredentialsUnavailableException;
use App\Modules\Translations\Exceptions\TranslationKeyBatchFailureException;
use App\Modules\Translations\Models\AiTranslationBatchItem;
use App\Modules\Translations\Models\AiTranslationOutput;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use App\Modules\Translations\Services\ActiveTranslationTracker;
use App\Modules\Translations\Services\AiBatch\AiTranslationBatchService;
use App\Modules\Translations\Services\AiSpendReservations;
use App\Modules\Translations\Services\AiTranslationBlockNotice;
use App\Modules\Translations\Services\AiTranslationPriceGuard;
use App\Modules\Translations\Services\AiTranslationResultWriter;
use App\Modules\Translations\Services\AiTranslationService;
use App\Modules\Translations\Services\DeferredTranslationJobs;
use App\Modules\Translations\Services\Qa\TranslationRepairService;
use App\Modules\Translations\Services\TranslationDispatchLockService;
use App\Modules\Translations\Services\TranslationGlossaryService;
use App\Modules\Translations\Services\TranslationMicroBatcher;
use App\Modules\Translations\Services\TranslationQuestionService;
use App\Modules\Translations\Services\TranslationSyncRunService;
use App\Modules\Translations\Services\TranslationTruncationService;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Translates translation keys into the target language. In batch mode (bulk work)
 * the keys go to the provider's half-price batch API when their credentials allow
 * it; in standard mode (and for providers without a batch API) each key is one
 * standard request. Work paid with the platform's key needs the team's spend gate.
 */
class BatchTranslateTranslationKeysJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const MAX_PLANNED_KEYS = 500;

    private const MAX_SYNC_RETRIES = 3;

    public int $timeout = 300;

    public bool $failOnTimeout = false;

    public int $tries = 0;

    public int $maxExceptions = 5;

    /** @var list<int> */
    public array $backoff = [10, 30, 120, 300];

    public int $maxDurationSeconds = 120;

    public ?int $syncRunId = null;

    public int $syncRetryCount = 0;

    private ?string $trackingId = null;

    /** Set while the job waits for credit (DeferredTranslationJobs). */
    private ?string $deferralId = null;

    /**
     * Part of every spend reservation key, kept in the payload so a retry of this job
     * reuses its keys instead of holding the same request twice.
     */
    private string $spendKeyPrefix;

    private bool $forceRetranslate = false;

    private bool $overwriteManual = false;

    /** False for jobs queued before grouping existed: their keys may already be paid one by one. */
    private bool $allowMicroBatching = false;

    /** @var list<int> */
    private array $projectIds = [];

    /**
     * Target version per key when the AI job was dispatched, kept in the payload so
     * queue retries and continuations never replace a later edit.
     *
     * @var array<int, int>
     */
    private array $targetVersions = [];

    /** @var list<TranslationKey> what this run stored, for the check that follows */
    private array $storedKeys = [];

    /**
     * @param  list<int>  $translationKeyIds
     * @param  array<int, int>  $targetVersions
     */
    public function __construct(
        public array $translationKeyIds,
        public string $targetLanguage,
        public string $defaultLanguage,
        ?int $maxDurationSeconds = null,
        public AiProcessingMode $processingMode = AiProcessingMode::Batch,
        public int $spendDeferrals = 0,
        ?string $spendKeyPrefix = null,
        array $targetVersions = [],
        ?int $syncRunId = null,
        int $syncRetryCount = 0,
        bool $forceRetranslate = false,
        bool $allowMicroBatching = true,
        bool $overwriteManual = false,
    ) {
        $this->syncRunId = $syncRunId;
        $this->syncRetryCount = $syncRetryCount;
        $this->forceRetranslate = $forceRetranslate;
        $this->overwriteManual = $overwriteManual;
        $this->allowMicroBatching = $allowMicroBatching;
        $this->maxDurationSeconds = $maxDurationSeconds ?? ($syncRunId === null ? 120 : 45);
        $this->targetVersions = $targetVersions;
        $this->trackingId = (string) Str::uuid();
        $this->onQueue(KeyDeployment::workerQueue());
        $this->spendKeyPrefix = $spendKeyPrefix ?? (string) Str::uuid();

        if ($syncRunId !== null) {
            $this->processingMode = AiProcessingMode::Standard;
            $this->timeout = 55;
            $this->failOnTimeout = true;
            $this->tries = 1;
        }
    }

    /**
     * Remembers the current target version of every key that has none yet.
     */
    public function captureTargetVersions(): self
    {
        $keyIds = array_values(array_diff($this->translationKeyIds, array_keys($this->targetVersions)));
        $latestValues = app(TranslationValueRepository::class)->getLatestValuesForKeysByLanguage($keyIds, $this->targetLanguage);

        foreach ($keyIds as $keyId) {
            $this->targetVersions[$keyId] = (int) ($latestValues->get($keyId)->version ?? 0);
        }

        return $this;
    }

    /**
     * Extend only the reservations handed to the next worker, including its queue delay.
     *
     * @param  list<int>  $projectIds
     */
    public function dispatchContinuation(array $projectIds): void
    {
        if (is_array($this->delay)) {
            throw new InvalidArgumentException('Translation continuations require a single queue delay.');
        }

        $locks = app(TranslationDispatchLockService::class);
        $delay = $this->secondsUntil($this->delay ?? 0);
        foreach ($this->translationKeyIds as $keyId) {
            $locks->renew($keyId, $this->targetLanguage, $delay);
        }

        $this->dispatchTracked($projectIds);
    }

    /**
     * Tries the keys again later, or as soon as the team gets credit (or open holds
     * clear when $waitingForHolds is true).
     *
     * @param  list<int>  $projectIds
     */
    public function dispatchDeferred(array $projectIds, bool $waitingForHolds = true): void
    {
        $this->deferralId = (string) Str::uuid();
        $this->delay(now()->addSeconds((int) config('ai_translation.spend_deferral.delay_seconds', 900)));
        $this->dispatchContinuation($projectIds);
        $teamIds = app(DeferredTranslationJobs::class)->remember($this->deferralId, $this, $projectIds, $waitingForHolds);

        // If the last hold settled between reserve() returning Waiting and remember(),
        // resume now so the job does not sit for 15 minutes.
        if ($waitingForHolds && $teamIds !== []) {
            app(AiSpendReservations::class)->resumeDeferredForTeams($teamIds, onlyWhenNoHoldsRemain: true);
        }
    }

    /**
     * Queues a copy of this deferred job without its delay, unless the job already ran.
     * The copy claims the work before it takes over the keys' reservations; if dispatch
     * fails, the claim is released so the delayed copy can still run.
     */
    public function dispatchNowInsteadOfLater(): void
    {
        $copyId = (string) Str::uuid();

        if ($this->deferralId === null || ! app(DeferredTranslationJobs::class)->claim($this->deferralId, $copyId)) {
            return;
        }

        $previousTrackingId = $this->trackingId;
        $previousDelay = $this->delay;
        $this->trackingId = $copyId;
        $this->delay = null;

        try {
            $this->dispatchContinuation($this->projectIds);
        } catch (Throwable $exception) {
            $this->trackingId = $previousTrackingId;
            $this->delay = $previousDelay;
            app(DeferredTranslationJobs::class)->releaseClaim($this->deferralId, $copyId);

            throw $exception;
        }

        $this->trackingId = $previousTrackingId;
        $this->finishTracking();
        $this->trackingId = $copyId;
    }

    /**
     * @param  list<int>  $projectIds
     */
    public function dispatchTracked(array $projectIds): void
    {
        $this->captureTargetVersions();
        $this->projectIds = $projectIds;
        $this->markActive();

        try {
            Bus::dispatch($this);
        } catch (Throwable $exception) {
            $this->finishTracking();

            throw $exception;
        }
    }

    /**
     * @param  Collection<int, TranslationKey>  $keys
     * @return list<int>
     */
    public static function projectIdsFor(Collection $keys): array
    {
        return array_values(array_unique($keys->map(static fn (TranslationKey $key): int => $key->project_id)->all()));
    }

    private function markActive(): void
    {
        $this->trackingId ??= (string) Str::uuid();
        foreach ($this->projectIds as $projectId) {
            app(ActiveTranslationTracker::class)->start($projectId, $this->targetLanguage, $this->trackingId);
        }
    }

    public function handle(
        AiTranslationService $aiTranslationService,
        TranslationValueRepository $translationValueRepository,
        ?TranslationDispatchLockService $translationDispatchLockService = null,
        ?AiTranslationBatchService $aiTranslationBatchService = null,
        ?TranslationSyncRunService $translationSyncRunService = null,
    ): void {
        if ($this->syncRunId !== null && $translationSyncRunService === null) {
            $translationSyncRunService = app(TranslationSyncRunService::class);
        }

        if (trim($this->targetLanguage) === '') {
            throw new InvalidArgumentException('Target language is required for batch translation.');
        }

        if (trim($this->defaultLanguage) === '') {
            throw new InvalidArgumentException('Default language is required for batch translation.');
        }

        if ($this->deferralId !== null && ! app(DeferredTranslationJobs::class)->claim($this->deferralId, (string) $this->trackingId)) {
            return;
        }

        $translationKeyIds = array_values(array_unique($this->translationKeyIds));

        // A translation that waits for its correction is stored by that correction.
        $pendingRepairKeyIds = app(TranslationRepairService::class)->pendingKeyIds($translationKeyIds, $this->targetLanguage);
        if ($this->syncRunId !== null && $pendingRepairKeyIds !== []) {
            $translationSyncRunService->markRunFailed(
                $this->syncRunId,
                sprintf(
                    'Translation key(s) %s are waiting for QA repair and cannot be included in the automatic pull request yet.',
                    implode(', ', array_slice($pendingRepairKeyIds, 0, 3)),
                ),
                TranslationSyncRunStatus::Processing,
            );
            $this->finishTracking();

            return;
        }
        $translationKeyIds = array_values(array_diff($translationKeyIds, $pendingRepairKeyIds));

        if (count($translationKeyIds) === 0) {
            if ($this->syncRunId !== null) {
                $translationSyncRunService->markBatchCompleted($this->syncRunId);
            }
            $this->finishTracking();

            return;
        }

        $translationKeys = TranslationKey::query()
            ->with('project')
            ->whereIn('id', $translationKeyIds)
            ->get()
            ->keyBy('id');

        if ($this->projectIds === []) {
            $this->projectIds = self::projectIdsFor($translationKeys);
        }

        try {
            $this->markActive();
            $this->captureTargetVersions();
            $startedAt = $this->now();
            app(TranslationGlossaryService::class)->prepare($translationKeys, $this->defaultLanguage, $this->targetLanguage, waitForQuill: $this->syncRunId === null);
            if ($this->processingMode === AiProcessingMode::Batch) {
                $this->submitBatch($translationKeyIds, $translationKeys, $aiTranslationService, $translationValueRepository, $translationDispatchLockService, $aiTranslationBatchService ?? app(AiTranslationBatchService::class), $startedAt);
            } else {
                $this->translate($translationKeyIds, $translationKeys, $aiTranslationService, $translationValueRepository, $translationDispatchLockService, $translationSyncRunService, $startedAt);
            }
        } finally {
            $this->finishTracking();
        }
    }

    /**
     * A job that gives up for good ends the holds of its standard requests: a
     * request that was settled stays settled, one that never got a usage record is
     * not charged.
     */
    public function failed(?Throwable $exception): void
    {
        $this->finishTracking();

        foreach ($this->translationKeyIds as $translationKeyId) {
            $this->releaseSpendHolds($translationKeyId);
        }

        $this->releaseGroupSpendHolds();

        if ($this->syncRunId !== null) {
            app(TranslationSyncRunService::class)->markRunFailed(
                $this->syncRunId,
                'Translation batch failed.',
                TranslationSyncRunStatus::Processing,
            );
        }
    }

    /**
     * Writes a translation an earlier run of this job already paid for, without asking
     * the spend gate: it costs nothing more, so a pause or used-up credit must not
     * lose it. It is written against the target version its prompt saw, so a person's
     * later edit wins, and the source and context it was built from decide whether the
     * key is translated again.
     *
     * @return 'recovered'|'locked'|'deferred_for_repair'|'source_changed'
     */
    private function recoverPaidOutput(
        TranslationKey $translationKey,
        AiTranslationOutput $kept,
        AiTranslationService $aiTranslationService,
        AiTranslationResultWriter $resultWriter,
        TranslationValueRepository $translationValueRepository,
        ?TranslationDispatchLockService $translationDispatchLockService,
    ): string {
        if (! $translationKey->acquireAutotranslateLock($this->targetLanguage)) {
            return 'locked';
        }

        try {
            $payload = json_decode((string) $kept->response, true);
            $result = new AiTranslationResult(
                translationKey: $translationKey,
                sourceLanguage: $this->defaultLanguage,
                targetLanguage: $this->targetLanguage,
                translatedValue: trim((string) ($payload['translated_value'] ?? '')),
                targetVersion: $kept->target_version,
                sourceValueId: $kept->source_value_id,
                sourceContextHash: $kept->source_context_hash,
                answeredQuestionId: $kept->answered_question_id,
                question: AiTranslationQuestion::fromPayload($payload['question'] ?? null),
                processingMode: $this->processingMode,
            );

            if ($this->deferForRepair($result, $kept->spend_key)) {
                return 'deferred_for_repair';
            }

            $resultWriter->write($translationKey, $this->targetLanguage, $result->translatedValue, $kept->target_version, $kept->source_value_id, $kept->answered_question_id);
        } catch (ConflictHttpException) {
            // A simultaneous source change must not schedule another write over the human edit.
            $aiTranslationService->forgetOutput($kept->spend_key);
            $translationDispatchLockService?->release($translationKey->id, $this->targetLanguage);

            return 'recovered';
        } finally {
            $translationKey->releaseAutotranslateLock($this->targetLanguage);
        }

        $aiTranslationService->forgetOutput($kept->spend_key);

        if ($this->syncRunId !== null) {
            $currentKey = $translationKey->fresh();
            $latestSource = $currentKey === null
                ? null
                : $translationValueRepository->getLatestValuesForKey($currentKey)->get($this->defaultLanguage);
            $sourceChanged = $currentKey !== null && (
                AiTranslationResultWriter::contextHash($currentKey->context) !== $kept->source_context_hash
                || $latestSource?->id !== $kept->source_value_id
            );

            if ($sourceChanged) {
                return 'source_changed';
            }
        }

        $this->storedKeys[] = $translationKey;
        $resultWriter->finish(
            $translationKey,
            $this->targetLanguage,
            $this->defaultLanguage,
            $kept->source_value_id,
            $kept->source_context_hash,
            $this->processingMode,
            $translationDispatchLockService,
            $result->question,
        );

        return 'recovered';
    }

    /**
     * Hands a translation with a correctable error to its one correction, which stores it.
     */
    private function deferForRepair(AiTranslationResult $result, string $spendKey): bool
    {
        $repairs = app(TranslationRepairService::class);
        $repair = $repairs->defer($result, $spendKey);

        if ($repair === null) {
            return false;
        }

        $repairs->start([$repair]);

        return true;
    }

    /**
     * Ends any hold an earlier attempt of this job left for the key's standard
     * request; a request that was settled stays settled.
     */
    private function releaseSpendHolds(int $translationKeyId): void
    {
        app(AiSpendReservations::class)->release($this->spendKey($translationKeyId));
    }

    /**
     * The key's logical standard request in this job, shared by its attempts and by
     * queue retries of the job.
     */
    private function spendKey(int $translationKeyId): string
    {
        return "standard:{$this->spendKeyPrefix}:{$translationKeyId}";
    }

    /**
     * Ends the holds of this job's micro-batch requests. They are looked up, because a
     * failed job is rebuilt from its queue payload and does not know its groups. Other
     * jobs may share the prefix, but never a key, so a group is this job's when its
     * first key is.
     */
    private function releaseGroupSpendHolds(): void
    {
        $groupPrefix = "standard:{$this->spendKeyPrefix}:group:";
        $heldKeys = CreditHold::query()->held()->where('key', 'like', $groupPrefix.'%')->pluck('key');

        foreach ($heldKeys as $heldKey) {
            $firstKeyId = (int) Str::before(Str::after($heldKey, $groupPrefix), ':');

            if (in_array($firstKeyId, $this->translationKeyIds, true)) {
                app(AiSpendReservations::class)->release($heldKey);
            }
        }
    }

    /**
     * Deterministic spend key for a standard-mode micro-batch group so retries reuse it.
     * It names the group's first key, see releaseGroupSpendHolds.
     *
     * @param  list<int>  $translationKeyIds
     */
    private function groupSpendKey(array $translationKeyIds): string
    {
        sort($translationKeyIds);

        return "standard:{$this->spendKeyPrefix}:group:{$translationKeyIds[0]}:".substr(hash('sha256', implode(',', $translationKeyIds)), 0, 16);
    }

    private function finishTracking(): void
    {
        if ($this->trackingId === null) {
            return;
        }

        foreach ($this->projectIds as $projectId) {
            app(ActiveTranslationTracker::class)->finish($projectId, $this->targetLanguage, $this->trackingId);
        }
    }

    /**
     * @param  list<int>  $translationKeyIds
     * @param  Collection<int, TranslationKey>  $translationKeys
     */
    private function translate(array $translationKeyIds, Collection $translationKeys, AiTranslationService $aiTranslationService, TranslationValueRepository $translationValueRepository, ?TranslationDispatchLockService $translationDispatchLockService, ?TranslationSyncRunService $translationSyncRunService, float $startedAt): void
    {
        $resultWriter = new AiTranslationResultWriter($translationValueRepository);
        $processedKeyIds = [];
        $retryKeyIds = [];
        $sourceChangedRetryKeyIds = [];
        $failureMessages = [];
        $terminalFailureMessages = [];
        /** @var array<int, AiProviderCredentials|null> $credentialsByTeam */
        $credentialsByTeam = [];
        /** @var list<int> $waitingKeyIds */
        $waitingKeyIds = [];
        /** @var list<int> $deferredKeyIds */
        $deferredKeyIds = [];
        /** @var array<int, bool> $deferredTeamIds */
        $deferredTeamIds = [];

        $groups = $this->planStandardGroups($translationKeyIds, $translationKeys, $aiTranslationService, $translationValueRepository);

        foreach ($groups as $groupKeyIds) {
            if ($this->hasReachedTimeLimit($startedAt)) {
                $this->finalizeTranslateExit(
                    translationKeyIds: $translationKeyIds,
                    processedKeyIds: $processedKeyIds,
                    retryKeyIds: $retryKeyIds,
                    sourceChangedRetryKeyIds: $sourceChangedRetryKeyIds,
                    waitingKeyIds: $waitingKeyIds,
                    deferredKeyIds: $deferredKeyIds,
                    failureMessages: $failureMessages,
                    terminalFailureMessages: $terminalFailureMessages,
                    translationKeys: $translationKeys,
                    translationSyncRunService: $translationSyncRunService,
                    includeRemainingFollowUp: true,
                );

                return;
            }

            if (count($groupKeyIds) > 1) {
                $timedOut = false;
                $rateLimitDelay = $this->translateMicroBatchGroup(
                    groupKeyIds: $groupKeyIds,
                    translationKeys: $translationKeys,
                    aiTranslationService: $aiTranslationService,
                    resultWriter: $resultWriter,
                    translationValueRepository: $translationValueRepository,
                    translationDispatchLockService: $translationDispatchLockService,
                    credentialsByTeam: $credentialsByTeam,
                    deferredTeamIds: $deferredTeamIds,
                    processedKeyIds: $processedKeyIds,
                    retryKeyIds: $retryKeyIds,
                    sourceChangedRetryKeyIds: $sourceChangedRetryKeyIds,
                    waitingKeyIds: $waitingKeyIds,
                    deferredKeyIds: $deferredKeyIds,
                    failureMessages: $failureMessages,
                    terminalFailureMessages: $terminalFailureMessages,
                    startedAt: $startedAt,
                    timedOut: $timedOut,
                );

                if ($rateLimitDelay !== null || $timedOut) {
                    $this->finalizeTranslateExit(
                        translationKeyIds: $translationKeyIds,
                        processedKeyIds: $processedKeyIds,
                        retryKeyIds: $retryKeyIds,
                        sourceChangedRetryKeyIds: $sourceChangedRetryKeyIds,
                        waitingKeyIds: $waitingKeyIds,
                        deferredKeyIds: $deferredKeyIds,
                        failureMessages: $failureMessages,
                        terminalFailureMessages: $terminalFailureMessages,
                        translationKeys: $translationKeys,
                        translationSyncRunService: $translationSyncRunService,
                        includeRemainingFollowUp: true,
                        followUpDelaySeconds: $rateLimitDelay,
                    );

                    return;
                }

                continue;
            }

            $rateLimitDelay = $this->translateSingleKey(
                translationKeyId: $groupKeyIds[0],
                translationKeys: $translationKeys,
                aiTranslationService: $aiTranslationService,
                resultWriter: $resultWriter,
                translationValueRepository: $translationValueRepository,
                translationDispatchLockService: $translationDispatchLockService,
                credentialsByTeam: $credentialsByTeam,
                deferredTeamIds: $deferredTeamIds,
                processedKeyIds: $processedKeyIds,
                retryKeyIds: $retryKeyIds,
                sourceChangedRetryKeyIds: $sourceChangedRetryKeyIds,
                waitingKeyIds: $waitingKeyIds,
                deferredKeyIds: $deferredKeyIds,
                failureMessages: $failureMessages,
                terminalFailureMessages: $terminalFailureMessages,
            );

            if ($rateLimitDelay !== null) {
                $this->finalizeTranslateExit(
                    translationKeyIds: $translationKeyIds,
                    processedKeyIds: $processedKeyIds,
                    retryKeyIds: $retryKeyIds,
                    sourceChangedRetryKeyIds: $sourceChangedRetryKeyIds,
                    waitingKeyIds: $waitingKeyIds,
                    deferredKeyIds: $deferredKeyIds,
                    failureMessages: $failureMessages,
                    terminalFailureMessages: $terminalFailureMessages,
                    translationKeys: $translationKeys,
                    translationSyncRunService: $translationSyncRunService,
                    includeRemainingFollowUp: true,
                    followUpDelaySeconds: $rateLimitDelay,
                );

                return;
            }
        }

        $this->finalizeTranslateExit(
            translationKeyIds: $translationKeyIds,
            processedKeyIds: $processedKeyIds,
            retryKeyIds: $retryKeyIds,
            sourceChangedRetryKeyIds: $sourceChangedRetryKeyIds,
            waitingKeyIds: $waitingKeyIds,
            deferredKeyIds: $deferredKeyIds,
            failureMessages: $failureMessages,
            terminalFailureMessages: $terminalFailureMessages,
            translationKeys: $translationKeys,
            translationSyncRunService: $translationSyncRunService,
            includeRemainingFollowUp: false,
        );
    }

    /**
     * Groups standard-mode keys into proximity micro-batches while leaving non-batchable keys solo.
     * Only the first keys are planned, so a huge job does not spend its time on planning. The
     * others come last, and usually reach the follow-up job, which plans them.
     *
     * @param  list<int>  $translationKeyIds
     * @param  Collection<int, TranslationKey>  $translationKeys
     * @return list<list<int>>
     */
    private function planStandardGroups(
        array $translationKeyIds,
        Collection $translationKeys,
        AiTranslationService $aiTranslationService,
        TranslationValueRepository $translationValueRepository,
    ): array {
        if (! $this->allowMicroBatching || count($translationKeyIds) <= 1 || ! (bool) config('ai_translation.micro_batch.enabled', true)) {
            return array_map(static fn (int $id): array => [$id], $translationKeyIds);
        }

        $latestSources = $translationValueRepository->getLatestValuesForKeysByLanguage($translationKeyIds, $this->defaultLanguage);
        $latestTargets = $translationValueRepository->getLatestValuesForKeysByLanguage($translationKeyIds, $this->targetLanguage);
        $questionService = app(TranslationQuestionService::class);
        $truncations = app(TranslationTruncationService::class);

        $candidates = [];
        $unplannedGroups = [];

        foreach ($translationKeyIds as $keyId) {
            $translationKey = $translationKeys->get($keyId);

            if ($translationKey === null || count($candidates) >= self::MAX_PLANNED_KEYS) {
                $unplannedGroups[] = [$keyId];

                continue;
            }

            $sourceValue = (string) ($latestSources->get($keyId)->translation_value ?? '');
            $hasTarget = $latestTargets->has($keyId);
            $wasPaid = $aiTranslationService->wasPaid($this->spendKey($keyId));
            $hasAnswer = $questionService->answerFor($translationKey) !== null;
            $sourceValueId = $latestSources->get($keyId)?->id;
            $cutOffs = $truncations->attempts($keyId, $this->targetLanguage, $sourceValueId, AiTranslationResultWriter::contextHash($translationKey->context), null);

            $candidates[] = [
                'key' => $translationKey,
                'source_value' => $sourceValue,
                'batchable' => ! $hasTarget && ! $wasPaid && ! $hasAnswer && $cutOffs === 0 && $sourceValue !== '',
            ];
        }

        $grouped = app(TranslationMicroBatcher::class)->group($candidates);
        $result = [];

        foreach ($grouped as $group) {
            $result[] = array_map(static fn (array $entry): int => $entry['key']->id, $group);
        }

        foreach ($unplannedGroups as $unplanned) {
            $result[] = $unplanned;
        }

        return $result;
    }

    /**
     * Translates a micro-batch of 2+ related keys in a single standard request, falling back
     * to solo translation for any omitted keys or batch-level truncation/transient failures.
     *
     * @param  list<int>  $groupKeyIds
     * @param  Collection<int, TranslationKey>  $translationKeys
     * @param  array<int, AiProviderCredentials|null>  $credentialsByTeam
     * @param  array<int, bool>  $deferredTeamIds
     * @param  list<int>  $processedKeyIds
     * @param  list<int>  $retryKeyIds
     * @param  list<int>  $sourceChangedRetryKeyIds
     * @param  list<int>  $waitingKeyIds
     * @param  list<int>  $deferredKeyIds
     * @param  list<string>  $failureMessages
     * @param  list<string>  $terminalFailureMessages
     * @return int|null Rate-limit follow-up delay in seconds if rate-limited, otherwise null.
     */
    private function translateMicroBatchGroup(
        array $groupKeyIds,
        Collection $translationKeys,
        AiTranslationService $aiTranslationService,
        AiTranslationResultWriter $resultWriter,
        TranslationValueRepository $translationValueRepository,
        ?TranslationDispatchLockService $translationDispatchLockService,
        array &$credentialsByTeam,
        array &$deferredTeamIds,
        array &$processedKeyIds,
        array &$retryKeyIds,
        array &$sourceChangedRetryKeyIds,
        array &$waitingKeyIds,
        array &$deferredKeyIds,
        array &$failureMessages,
        array &$terminalFailureMessages,
        float $startedAt,
        bool &$timedOut = false,
    ): ?int {
        $sortedKeyIds = $groupKeyIds;
        sort($sortedKeyIds);

        /** @var array<int, TranslationKey> $lockedKeys */
        $lockedKeys = [];
        /** @var list<int> $unavailableKeyIds */
        $unavailableKeyIds = [];
        /** @var list<int> $soloFallbackKeyIds */
        $soloFallbackKeyIds = [];
        /** @var array<int, array{key: TranslationKey, source: TranslationValue|null, source_value_id: int|null, source_context: string|null, context_hash: string|null, target_version: int}> $preparedByKeyId */
        $preparedByKeyId = [];

        $questionService = app(TranslationQuestionService::class);
        $truncations = app(TranslationTruncationService::class);

        try {
            foreach ($sortedKeyIds as $keyId) {
                $translationKey = $translationKeys->get($keyId);

                if ($translationKey !== null && $aiTranslationService->wasPaid($this->spendKey($keyId))) {
                    $soloFallbackKeyIds[] = $keyId;

                    continue;
                }

                if ($translationKey !== null && array_key_exists($translationKey->project->team_id, $deferredTeamIds)) {
                    if ($deferredTeamIds[$translationKey->project->team_id]) {
                        $waitingKeyIds[] = $keyId;
                    } else {
                        $deferredKeyIds[] = $keyId;
                    }
                    $processedKeyIds[] = $keyId;

                    continue;
                }

                if ($translationKey === null || $this->allowedCredentials($translationKey, $credentialsByTeam) === null) {
                    $this->releaseSpendHolds($keyId);
                    $translationDispatchLockService?->release($keyId, $this->targetLanguage);
                    if ($this->syncRunId !== null && $translationKey !== null) {
                        $terminalFailureMessages[] = sprintf('Translation key %d could not be translated because AI credentials or spend are unavailable.', $keyId);
                    }
                    $processedKeyIds[] = $keyId;

                    continue;
                }

                if (! $translationKey->acquireAutotranslateLock($this->targetLanguage)) {
                    if ($this->syncRunId === null) {
                        $processedKeyIds[] = $keyId;
                        $unavailableKeyIds[] = $keyId;
                    } else {
                        $retryKeyIds[] = $keyId;
                    }

                    continue;
                }

                $lockedKeys[$keyId] = $translationKey;
                $latestValues = $translationValueRepository->getLatestValuesForKey($translationKey);
                $sourceValueId = $latestValues->get($this->defaultLanguage)?->id;
                $sourceContext = $translationKey->context;
                $contextHash = AiTranslationResultWriter::contextHash($sourceContext);
                $answer = $questionService->answerFor($translationKey);
                $answeredQuestionId = $answer?->translation_question_id;
                $targetVersion = (int) ($latestValues->get($this->targetLanguage)->version ?? 0);

                if ($this->targetVersions[$keyId] !== $targetVersion) {
                    $this->releaseSpendHolds($keyId);
                    $translationDispatchLockService?->release($keyId, $this->targetLanguage);
                    $processedKeyIds[] = $keyId;

                    continue;
                }

                $previousTranslation = $this->revision(
                    $latestValues->get($this->defaultLanguage),
                    $latestValues->get($this->targetLanguage),
                    $translationValueRepository,
                    $answeredQuestionId,
                );
                $cutOffs = $truncations->attempts($keyId, $this->targetLanguage, $sourceValueId, $contextHash, $answeredQuestionId);

                if ($previousTranslation === false || $cutOffs >= TranslationTruncationService::MAX_ATTEMPTS) {
                    $this->releaseSpendHolds($keyId);
                    $translationDispatchLockService?->release($keyId, $this->targetLanguage);
                    $processedKeyIds[] = $keyId;

                    continue;
                }

                if ($previousTranslation !== null || $answer !== null || $cutOffs > 0) {
                    $soloFallbackKeyIds[] = $keyId;

                    continue;
                }

                $preparedByKeyId[$keyId] = [
                    'key' => $translationKey,
                    'source' => $latestValues->get($this->defaultLanguage),
                    'source_value_id' => $sourceValueId,
                    'source_context' => $sourceContext,
                    'context_hash' => $contextHash,
                    'target_version' => $targetVersion,
                ];
            }

            // On a retry the locks may be left from this job's killed worker, not from another job.
            if ($unavailableKeyIds !== [] && $this->attempts() > 1) {
                $this->continueAfterLocksExpire($unavailableKeyIds, $translationKeys);
            }

            if (count($preparedByKeyId) < 2) {
                foreach (array_keys($preparedByKeyId) as $keyId) {
                    $soloFallbackKeyIds[] = $keyId;
                }
                $preparedByKeyId = [];
            }

            if ($preparedByKeyId !== []) {
                $activeKeyIds = array_keys($preparedByKeyId);
                $activeKeys = array_map(static fn (array $entry): TranslationKey => $entry['key'], array_values($preparedByKeyId));
                $groupSpendKey = $this->groupSpendKey($activeKeyIds);
                $teamId = $activeKeys[0]->project->team_id;

                $perKeyOutputMeta = [];
                foreach ($preparedByKeyId as $keyId => $entry) {
                    $perKeyOutputMeta[$keyId] = [
                        'spend_key' => $this->spendKey($keyId),
                        'source_value_id' => $entry['source_value_id'],
                        'source_context_hash' => $entry['context_hash'],
                        'target_version' => $entry['target_version'],
                    ];
                }

                $batchResults = null;

                try {
                    $batchResults = $aiTranslationService->translateBatchFromLanguage(
                        translationKeys: $activeKeys,
                        sourceLanguage: $this->defaultLanguage,
                        targetLanguage: $this->targetLanguage,
                        spendKey: $groupSpendKey,
                        mayAsk: true,
                        perKeyOutputMeta: $perKeyOutputMeta,
                        sources: array_filter(array_map(static fn (array $entry): ?TranslationValue => $entry['source'], $preparedByKeyId)),
                    );
                } catch (RateLimitException $exception) {
                    return max(0, $exception->retryAfterSeconds() ?? 0) + $this->jitterSeconds();
                } catch (AiSpendAlreadySettledException) {
                    foreach ($activeKeyIds as $keyId) {
                        if ($aiTranslationService->keptOutput($this->spendKey($keyId)) !== null) {
                            $soloFallbackKeyIds[] = $keyId;
                        } else {
                            $translationDispatchLockService?->release($keyId, $this->targetLanguage);
                            $processedKeyIds[] = $keyId;
                        }
                    }
                } catch (AiSpendReservationRefusedException $exception) {
                    foreach ($activeKeyIds as $keyId) {
                        $processedKeyIds[] = $keyId;
                    }

                    if (app(AiSpendReservations::class)->defersRefused($exception->spendKey, $exception->teamId, $this->spendDeferrals, $exception->waiting)) {
                        $deferredTeamIds[$exception->teamId] = $exception->waiting;
                        foreach ($activeKeyIds as $keyId) {
                            if ($exception->waiting) {
                                $waitingKeyIds[] = $keyId;
                            } else {
                                $deferredKeyIds[] = $keyId;
                            }
                        }
                    } else {
                        if ($this->syncRunId !== null) {
                            $terminalFailureMessages[] = sprintf('Translation key %d could not be translated because AI spend was refused.', $activeKeyIds[0]);
                        }
                        $credentialsByTeam[$exception->teamId] = null;
                        foreach ($activeKeyIds as $keyId) {
                            $translationDispatchLockService?->release($keyId, $this->targetLanguage);
                        }
                    }
                } catch (AiSpendNotAllowedException $exception) {
                    if ($this->syncRunId !== null) {
                        $terminalFailureMessages[] = sprintf('Translation key %d could not be translated because AI spend is not allowed.', $activeKeyIds[0]);
                    }
                    $credentialsByTeam[$exception->teamId] = null;
                    foreach ($activeKeyIds as $keyId) {
                        $translationDispatchLockService?->release($keyId, $this->targetLanguage);
                        $processedKeyIds[] = $keyId;
                    }
                } catch (UnpricedPlatformModelException) {
                    if ($this->syncRunId !== null) {
                        $terminalFailureMessages[] = sprintf('Translation key %d could not be translated with an unpriced platform model.', $activeKeyIds[0]);
                    }
                    $credentialsByTeam[$teamId] = null;
                    foreach ($activeKeyIds as $keyId) {
                        $translationDispatchLockService?->release($keyId, $this->targetLanguage);
                        $processedKeyIds[] = $keyId;
                    }
                } catch (AiProviderRequestException $exception) {
                    report(new TranslationKeyBatchFailureException($activeKeyIds[0], $this->targetLanguage, $this->defaultLanguage, $exception));
                    if (in_array($exception->errorCode, ['http_401', 'http_403'], true)) {
                        $credentialsByTeam[$teamId] = null;
                        if ($this->syncRunId !== null) {
                            $terminalFailureMessages[] = sprintf('Translation key %d could not be translated because team credentials were rejected.', $activeKeyIds[0]);
                        }
                        foreach ($activeKeyIds as $keyId) {
                            $translationDispatchLockService?->release($keyId, $this->targetLanguage);
                            $processedKeyIds[] = $keyId;
                        }
                    } else {
                        foreach ($activeKeyIds as $keyId) {
                            $soloFallbackKeyIds[] = $keyId;
                        }
                    }
                } catch (Throwable $exception) {
                    report(new TranslationKeyBatchFailureException($activeKeyIds[0], $this->targetLanguage, $this->defaultLanguage, $exception));

                    // Fall back to solo translation so a batch-level truncation or transient error never blocks individual keys.
                    foreach ($activeKeyIds as $keyId) {
                        $soloFallbackKeyIds[] = $keyId;
                    }
                }

                if ($batchResults !== null) {
                    foreach ($preparedByKeyId as $keyId => $entry) {
                        $translationKey = $entry['key'];
                        $itemResult = $batchResults[$keyId] ?? null;

                        if ($itemResult === null) {
                            $soloFallbackKeyIds[] = $keyId;

                            continue;
                        }

                        $soloSpendKey = $this->spendKey($keyId);

                        try {
                            if ($this->deferForRepair(new AiTranslationResult(
                                translationKey: $translationKey,
                                sourceLanguage: $this->defaultLanguage,
                                targetLanguage: $this->targetLanguage,
                                translatedValue: $itemResult['translated_value'],
                                targetVersion: $entry['target_version'],
                                sourceValueId: $entry['source_value_id'],
                                sourceContextHash: $entry['context_hash'],
                                answeredQuestionId: null,
                                question: $itemResult['question'],
                                processingMode: $this->processingMode,
                            ), $soloSpendKey)) {
                                if ($this->syncRunId !== null) {
                                    $terminalFailureMessages[] = sprintf('Translation key %d requires QA repair before sync PR creation.', $keyId);
                                }
                                $processedKeyIds[] = $keyId;

                                continue;
                            }

                            $resultWriter->write(
                                $translationKey,
                                $this->targetLanguage,
                                $itemResult['translated_value'],
                                $entry['target_version'],
                                $entry['source_value_id'],
                                null,
                            );
                            $aiTranslationService->forgetOutput($soloSpendKey);

                        } catch (ConflictHttpException) {
                            $aiTranslationService->forgetOutput($soloSpendKey);
                            $translationDispatchLockService?->release($keyId, $this->targetLanguage);
                            $processedKeyIds[] = $keyId;

                            continue;
                        } catch (Throwable $exception) {
                            if ($aiTranslationService->keptOutput($soloSpendKey) !== null) {
                                throw $exception;
                            }

                            report(new TranslationKeyBatchFailureException($keyId, $this->targetLanguage, $this->defaultLanguage, $exception));
                            if ($this->syncRunId === null) {
                                $processedKeyIds[] = $keyId;
                            } else {
                                $retryKeyIds[] = $keyId;
                                $failureMessages[] = sprintf('Translation key %d: %s', $keyId, $this->customerFailureMessage($exception));
                            }

                            continue;
                        }

                        // Finished before the next sibling is written, so a crash there cannot lose
                        // it, and without the lock, so a new translation it starts can take it.
                        $translationKey->releaseAutotranslateLock($this->targetLanguage);
                        unset($lockedKeys[$keyId]);

                        if ($this->syncRunId !== null) {
                            $currentKey = $translationKey->fresh();
                            $sourceChanged = $currentKey !== null && (
                                $currentKey->context !== $entry['source_context']
                                || $translationValueRepository->getLatestValuesForKey($currentKey)->get($this->defaultLanguage)?->id !== $entry['source_value_id']
                            );

                            if ($sourceChanged) {
                                $sourceChangedRetryKeyIds[] = $keyId;
                                $failureMessages[] = sprintf('Source translation or context changed for key %d.', $keyId);

                                continue;
                            }
                        }

                        $this->storedKeys[] = $translationKey;
                        $resultWriter->finish(
                            $translationKey,
                            $this->targetLanguage,
                            $this->defaultLanguage,
                            $entry['source_value_id'],
                            $entry['context_hash'],
                            $this->processingMode,
                            $translationDispatchLockService,
                            $itemResult['question'],
                        );
                        $processedKeyIds[] = $keyId;
                    }
                }
            }
        } finally {
            foreach ($lockedKeys as $lockedKey) {
                $lockedKey->releaseAutotranslateLock($this->targetLanguage);
            }
        }

        foreach (array_values(array_unique($soloFallbackKeyIds)) as $fallbackKeyId) {
            if ($this->hasReachedTimeLimit($startedAt)) {
                $timedOut = true;

                return null;
            }

            $delay = $this->translateSingleKey(
                translationKeyId: $fallbackKeyId,
                translationKeys: $translationKeys,
                aiTranslationService: $aiTranslationService,
                resultWriter: $resultWriter,
                translationValueRepository: $translationValueRepository,
                translationDispatchLockService: $translationDispatchLockService,
                credentialsByTeam: $credentialsByTeam,
                deferredTeamIds: $deferredTeamIds,
                processedKeyIds: $processedKeyIds,
                retryKeyIds: $retryKeyIds,
                sourceChangedRetryKeyIds: $sourceChangedRetryKeyIds,
                waitingKeyIds: $waitingKeyIds,
                deferredKeyIds: $deferredKeyIds,
                failureMessages: $failureMessages,
                terminalFailureMessages: $terminalFailureMessages,
            );

            if ($delay !== null) {
                return $delay;
            }
        }

        return null;
    }

    /**
     * Tries keys again once a lock left by a killed worker has expired. Keys another job
     * translated meanwhile have a newer target version and are skipped then.
     *
     * @param  list<int>  $keyIds
     * @param  Collection<int, TranslationKey>  $translationKeys
     */
    private function continueAfterLocksExpire(array $keyIds, Collection $translationKeys): void
    {
        $this->continuation($keyIds, AiProcessingMode::Standard, $this->spendDeferrals)
            ->delay(now()->addSeconds(TranslationKey::AUTOTRANSLATE_LOCK_TTL_SECONDS))
            ->dispatchContinuation(self::projectIdsFor($translationKeys->only($keyIds)));
    }

    /**
     * Translates a single key in standard mode.
     *
     * @param  Collection<int, TranslationKey>  $translationKeys
     * @param  array<int, AiProviderCredentials|null>  $credentialsByTeam
     * @param  array<int, bool>  $deferredTeamIds
     * @param  list<int>  $processedKeyIds
     * @param  list<int>  $retryKeyIds
     * @param  list<int>  $sourceChangedRetryKeyIds
     * @param  list<int>  $waitingKeyIds
     * @param  list<int>  $deferredKeyIds
     * @param  list<string>  $failureMessages
     * @param  list<string>  $terminalFailureMessages
     * @return int|null Rate-limit follow-up delay in seconds if rate-limited, otherwise null.
     */
    private function translateSingleKey(
        int $translationKeyId,
        Collection $translationKeys,
        AiTranslationService $aiTranslationService,
        AiTranslationResultWriter $resultWriter,
        TranslationValueRepository $translationValueRepository,
        ?TranslationDispatchLockService $translationDispatchLockService,
        array &$credentialsByTeam,
        array &$deferredTeamIds,
        array &$processedKeyIds,
        array &$retryKeyIds,
        array &$sourceChangedRetryKeyIds,
        array &$waitingKeyIds,
        array &$deferredKeyIds,
        array &$failureMessages,
        array &$terminalFailureMessages,
    ): ?int {
        $translationKey = $translationKeys->get($translationKeyId);

        $kept = $translationKey === null ? null : $aiTranslationService->keptOutput($this->spendKey($translationKeyId));

        if ($kept !== null) {
            $recoveryStatus = $this->recoverPaidOutput($translationKey, $kept, $aiTranslationService, $resultWriter, $translationValueRepository, $translationDispatchLockService);
            if ($recoveryStatus === 'locked' && $this->syncRunId !== null) {
                $retryKeyIds[] = $translationKeyId;
            } elseif ($recoveryStatus === 'source_changed' && $this->syncRunId !== null) {
                $sourceChangedRetryKeyIds[] = $translationKeyId;
                $failureMessages[] = sprintf('Source translation or context changed for key %d.', $translationKeyId);
            } else {
                if ($recoveryStatus === 'locked') {
                    $this->continueAfterLocksExpire([$translationKeyId], $translationKeys);
                }
                if ($recoveryStatus === 'deferred_for_repair' && $this->syncRunId !== null) {
                    $terminalFailureMessages[] = sprintf('Translation key %d requires QA repair before sync PR creation.', $translationKeyId);
                }
                $processedKeyIds[] = $translationKeyId;
            }

            return null;
        }

        if ($translationKey !== null && array_key_exists($translationKey->project->team_id, $deferredTeamIds)) {
            if ($deferredTeamIds[$translationKey->project->team_id]) {
                $waitingKeyIds[] = $translationKeyId;
            } else {
                $deferredKeyIds[] = $translationKeyId;
            }
            $processedKeyIds[] = $translationKeyId;

            return null;
        }

        if ($translationKey === null || $this->allowedCredentials($translationKey, $credentialsByTeam) === null) {
            $this->releaseSpendHolds($translationKeyId);

            if ($translationDispatchLockService !== null) {
                $translationDispatchLockService->release($translationKeyId, $this->targetLanguage);
            }

            if ($this->syncRunId !== null && $translationKey !== null) {
                $terminalFailureMessages[] = sprintf('Translation key %d could not be translated because AI credentials or spend are unavailable.', $translationKeyId);
            }

            $processedKeyIds[] = $translationKeyId;

            return null;
        }

        $lockAcquired = $translationKey->acquireAutotranslateLock($this->targetLanguage);

        if (! $lockAcquired) {
            if ($this->syncRunId === null) {
                $processedKeyIds[] = $translationKeyId;
                if ($this->attempts() > 1) {
                    $this->continueAfterLocksExpire([$translationKeyId], $translationKeys);
                }
            } else {
                $retryKeyIds[] = $translationKeyId;
            }

            return null;
        }

        $latestValues = $translationValueRepository->getLatestValuesForKey($translationKey);
        $sourceValueId = $latestValues->get($this->defaultLanguage)?->id;
        $sourceContext = $translationKey->context;
        $answer = app(TranslationQuestionService::class)->answerFor($translationKey);
        $answeredQuestionId = $answer?->translation_question_id;
        $contextHash = AiTranslationResultWriter::contextHash($sourceContext);
        $truncations = app(TranslationTruncationService::class);
        $question = null;
        $translationCompleted = false;
        $targetVersion = (int) ($latestValues->get($this->targetLanguage)->version ?? 0);

        try {
            if ($this->targetVersions[$translationKeyId] !== $targetVersion) {
                $this->releaseSpendHolds($translationKeyId);
                $translationDispatchLockService?->release($translationKeyId, $this->targetLanguage);
                $processedKeyIds[] = $translationKeyId;

                return null;
            }

            $previousTranslation = $this->revision(
                $latestValues->get($this->defaultLanguage),
                $latestValues->get($this->targetLanguage),
                $translationValueRepository,
                $answeredQuestionId,
            );
            $cutOffs = $truncations->attempts($translationKeyId, $this->targetLanguage, $sourceValueId, $contextHash, $answeredQuestionId);
            if ($previousTranslation === false || $cutOffs >= TranslationTruncationService::MAX_ATTEMPTS) {
                $this->releaseSpendHolds($translationKeyId);
                $processedKeyIds[] = $translationKeyId;
                $translationDispatchLockService?->release($translationKeyId, $this->targetLanguage);

                return null;
            }

            $aiTranslationService->bindOutput($this->spendKey($translationKeyId), $sourceValueId, $contextHash, $targetVersion, $answeredQuestionId);
            $translationResult = $aiTranslationService->translateFromLanguage(
                translationKey: $translationKey,
                sourceLanguage: $this->defaultLanguage,
                targetLanguage: $this->targetLanguage,
                spendKey: $this->spendKey($translationKeyId),
                previousTranslation: $previousTranslation,
                answer: $answer,
                mayAsk: $cutOffs === 0,
            );

            $question = $translationResult['question'] ?? null;

            if ($this->deferForRepair(new AiTranslationResult(
                translationKey: $translationKey,
                sourceLanguage: $this->defaultLanguage,
                targetLanguage: $this->targetLanguage,
                translatedValue: $translationResult['translated_value'],
                targetVersion: $targetVersion,
                sourceValueId: $sourceValueId,
                sourceContextHash: $contextHash,
                answeredQuestionId: $answeredQuestionId,
                question: $question,
                processingMode: $this->processingMode,
            ), $this->spendKey($translationKeyId))) {
                if ($this->syncRunId !== null) {
                    $terminalFailureMessages[] = sprintf('Translation key %d requires QA repair before sync PR creation.', $translationKeyId);
                }
                $processedKeyIds[] = $translationKeyId;

                return null;
            }

            $resultWriter->write($translationKey, $this->targetLanguage, $translationResult['translated_value'], $targetVersion, $sourceValueId, $answeredQuestionId);
            $aiTranslationService->forgetOutput($this->spendKey($translationKeyId));

            $translationCompleted = true;
        } catch (RateLimitException $exception) {
            return max(0, $exception->retryAfterSeconds() ?? 0) + $this->jitterSeconds();
        } catch (AiSpendAlreadySettledException) {
            $translationDispatchLockService?->release($translationKeyId, $this->targetLanguage);
            $processedKeyIds[] = $translationKeyId;
        } catch (AiSpendReservationRefusedException $exception) {
            $processedKeyIds[] = $translationKeyId;

            if (app(AiSpendReservations::class)->defersRefused($exception->spendKey, $exception->teamId, $this->spendDeferrals, $exception->waiting)) {
                $deferredTeamIds[$exception->teamId] = $exception->waiting;
                if ($exception->waiting) {
                    $waitingKeyIds[] = $translationKeyId;
                } else {
                    $deferredKeyIds[] = $translationKeyId;
                }
            } else {
                if ($this->syncRunId !== null) {
                    $terminalFailureMessages[] = sprintf('Translation key %d could not be translated because AI spend was refused.', $translationKeyId);
                }
                $credentialsByTeam[$exception->teamId] = null;
                $translationDispatchLockService?->release($translationKeyId, $this->targetLanguage);
            }
        } catch (AiSpendNotAllowedException $exception) {
            if ($this->syncRunId !== null) {
                $terminalFailureMessages[] = sprintf('Translation key %d could not be translated because AI spend is not allowed.', $translationKeyId);
            }
            $credentialsByTeam[$exception->teamId] = null;
            $translationDispatchLockService?->release($translationKeyId, $this->targetLanguage);
            $processedKeyIds[] = $translationKeyId;
        } catch (AiOutputTruncatedException) {
            $truncations->record($translationKeyId, $this->targetLanguage, $sourceValueId, $contextHash, $answeredQuestionId);
            report(new AiOutputTruncatedException($translationKeyId, $this->targetLanguage));
            if ($this->syncRunId !== null) {
                $terminalFailureMessages[] = sprintf('Translation key %d output was truncated.', $translationKeyId);
            }
            $translationDispatchLockService?->release($translationKeyId, $this->targetLanguage);
            $processedKeyIds[] = $translationKeyId;
        } catch (UnpricedPlatformModelException) {
            if ($this->syncRunId !== null) {
                $terminalFailureMessages[] = sprintf('Translation key %d could not be translated with an unpriced platform model.', $translationKeyId);
            }
            $credentialsByTeam[$translationKey->project->team_id] = null;
            $translationDispatchLockService?->release($translationKeyId, $this->targetLanguage);
            $processedKeyIds[] = $translationKeyId;
        } catch (ConflictHttpException) {
            $aiTranslationService->forgetOutput($this->spendKey($translationKeyId));
            $translationDispatchLockService?->release($translationKeyId, $this->targetLanguage);
            $processedKeyIds[] = $translationKeyId;
        } catch (Throwable $exception) {
            if ($aiTranslationService->keptOutput($this->spendKey($translationKeyId)) !== null) {
                throw $exception;
            }

            report(new TranslationKeyBatchFailureException(
                $translationKey->id,
                $this->targetLanguage,
                $this->defaultLanguage,
                $exception,
            ));
            if ($this->syncRunId === null) {
                $processedKeyIds[] = $translationKeyId;
            } else {
                $retryKeyIds[] = $translationKeyId;
                $failureMessages[] = sprintf(
                    'Translation key %d: %s',
                    $translationKeyId,
                    $this->customerFailureMessage($exception),
                );
            }
        } finally {
            $translationKey->releaseAutotranslateLock($this->targetLanguage);
        }

        if ($translationCompleted) {
            if ($this->syncRunId !== null) {
                $currentKey = $translationKey->fresh();
                $sourceChanged = $currentKey !== null && (
                    $currentKey->context !== $sourceContext
                    || $translationValueRepository->getLatestValuesForKey($currentKey)->get($this->defaultLanguage)?->id !== $sourceValueId
                );

                if ($sourceChanged) {
                    $sourceChangedRetryKeyIds[] = $translationKeyId;
                    $failureMessages[] = sprintf('Source translation or context changed for key %d.', $translationKeyId);

                    return null;
                }
            }

            $this->storedKeys[] = $translationKey;
            $resultWriter->finish(
                $translationKey,
                $this->targetLanguage,
                $this->defaultLanguage,
                $sourceValueId,
                $contextHash,
                $this->processingMode,
                $translationDispatchLockService,
                $question,
            );
            $processedKeyIds[] = $translationKeyId;
        }

        return null;
    }

    /**
     * @param  list<int>  $translationKeyIds
     * @param  list<int>  $processedKeyIds
     * @param  list<int>  $retryKeyIds
     * @param  list<int>  $sourceChangedRetryKeyIds
     * @param  list<int>  $waitingKeyIds
     * @param  list<int>  $deferredKeyIds
     * @param  list<string>  $failureMessages
     * @param  list<string>  $terminalFailureMessages
     * @param  Collection<int, TranslationKey>  $translationKeys
     */
    private function finalizeTranslateExit(
        array $translationKeyIds,
        array $processedKeyIds,
        array $retryKeyIds,
        array $sourceChangedRetryKeyIds,
        array $waitingKeyIds,
        array $deferredKeyIds,
        array $failureMessages,
        array $terminalFailureMessages,
        Collection $translationKeys,
        ?TranslationSyncRunService $translationSyncRunService,
        bool $includeRemainingFollowUp,
        ?int $followUpDelaySeconds = null,
    ): void {
        // Any group hold still open now is from an interrupted attempt with other members.
        $this->releaseGroupSpendHolds();
        CheckTranslationQualityJob::dispatchFor($this->storedKeys, $this->defaultLanguage, $this->targetLanguage, aiTranslations: true);

        $retryKeyIds = array_values(array_unique($retryKeyIds));
        $sourceChangedRetryKeyIds = array_values(array_unique($sourceChangedRetryKeyIds));
        $allRetryKeyIds = array_values(array_unique([...$retryKeyIds, ...$sourceChangedRetryKeyIds]));
        $remainingKeyIds = $includeRemainingFollowUp
            ? $this->remainingKeyIds($translationKeyIds, array_values(array_unique([...$processedKeyIds, ...$allRetryKeyIds])))
            : [];

        if ($this->syncRunId !== null) {
            if ($terminalFailureMessages !== []) {
                $translationSyncRunService?->markRunFailed(
                    $this->syncRunId,
                    implode(' ', array_slice($terminalFailureMessages, 0, 3)),
                    TranslationSyncRunStatus::Processing,
                );

                return;
            }

            if ($allRetryKeyIds !== [] && $this->syncRetryCount >= self::MAX_SYNC_RETRIES) {
                $translationSyncRunService?->markRunFailed(
                    $this->syncRunId,
                    $this->syncFailureReason($allRetryKeyIds, $failureMessages),
                    TranslationSyncRunStatus::Processing,
                );

                return;
            }
        }

        $continuationCount = ($remainingKeyIds !== [] ? 1 : 0)
            + ($waitingKeyIds !== [] ? 1 : 0)
            + ($deferredKeyIds !== [] ? 1 : 0)
            + ($this->syncRunId !== null && $retryKeyIds !== [] ? 1 : 0)
            + ($this->syncRunId !== null && $sourceChangedRetryKeyIds !== [] ? 1 : 0);

        if ($this->syncRunId !== null && $continuationCount > 1) {
            $translationSyncRunService?->incrementPendingBatchJobs($this->syncRunId, $continuationCount - 1);
        }

        if ($remainingKeyIds !== []) {
            $this->dispatchFollowUp($translationKeyIds, array_values(array_unique([...$processedKeyIds, ...$allRetryKeyIds])), $translationKeys, $followUpDelaySeconds);
        }

        $this->deferForCredit($waitingKeyIds, $translationKeys, waiting: true);
        $this->deferForCredit($deferredKeyIds, $translationKeys, waiting: false);

        if ($this->syncRunId !== null && $retryKeyIds !== []) {
            $job = $this->continuation($retryKeyIds, AiProcessingMode::Standard, $this->spendDeferrals, $this->syncRetryCount + 1, freshTargetVersions: true);
            $job->delay(now()->addSeconds($this->retryDelaySeconds()));
            $job->dispatchContinuation(self::projectIdsFor($translationKeys->only($retryKeyIds)));
        }

        if ($this->syncRunId !== null && $sourceChangedRetryKeyIds !== []) {
            $job = $this->continuation($sourceChangedRetryKeyIds, AiProcessingMode::Standard, $this->spendDeferrals, $this->syncRetryCount + 1, freshTargetVersions: true, freshSpendKeyPrefix: true, forceRetranslate: true);
            $job->delay(now()->addSeconds($this->retryDelaySeconds()));
            $job->dispatchContinuation(self::projectIdsFor($translationKeys->only($sourceChangedRetryKeyIds)));
        }

        if ($this->syncRunId !== null && $continuationCount === 0) {
            $translationSyncRunService?->markBatchCompleted($this->syncRunId);
        }
    }

    /**
     * Builds the prompts and hands them to the batch API. Keys whose credentials do
     * not use batch requests are translated with standard requests instead.
     *
     * @param  list<int>  $translationKeyIds
     * @param  Collection<int, TranslationKey>  $translationKeys
     */
    private function submitBatch(
        array $translationKeyIds,
        Collection $translationKeys,
        AiTranslationService $aiTranslationService,
        TranslationValueRepository $translationValueRepository,
        ?TranslationDispatchLockService $translationDispatchLockService,
        AiTranslationBatchService $aiTranslationBatchService,
        float $startedAt,
    ): void {
        $maxRequests = max(1, (int) config('ai_translation.batch.max_requests', 1000));
        $inFlightKeyIds = $aiTranslationBatchService->inFlightKeyIds($translationKeyIds, $this->targetLanguage, $this->spendKeyPrefix);
        /** @var array<int, AiProviderCredentials|null> $credentialsByTeam */
        $credentialsByTeam = [];
        $processedKeyIds = [];
        $standardKeyIds = [];
        $items = [];

        foreach ($translationKeyIds as $translationKeyId) {
            if (count($items) >= $maxRequests || $this->hasReachedTimeLimit($startedAt)) {
                break;
            }

            $processedKeyIds[] = $translationKeyId;
            $translationKey = $translationKeys->get($translationKeyId);

            if (in_array($translationKeyId, $inFlightKeyIds, true)) {
                continue;
            }

            $credentials = $translationKey === null ? null : $this->allowedCredentials($translationKey, $credentialsByTeam);

            if ($translationKey === null || $credentials === null) {
                $translationDispatchLockService?->release($translationKeyId, $this->targetLanguage);

                continue;
            }

            // A key an earlier run paid for with a standard request is recovered or skipped there.
            if (! $aiTranslationBatchService->usesBatch($credentials) || $aiTranslationService->wasPaid($this->spendKey($translationKeyId))) {
                $standardKeyIds[] = $translationKeyId;

                continue;
            }

            try {
                $latestValues = $translationValueRepository->getLatestValuesForKey($translationKey);
                $targetVersion = (int) ($latestValues->get($this->targetLanguage)->version ?? 0);

                if ($this->targetVersions[$translationKeyId] !== $targetVersion) {
                    $translationDispatchLockService?->release($translationKeyId, $this->targetLanguage);

                    continue;
                }

                $answer = app(TranslationQuestionService::class)->answerFor($translationKey);
                $answeredQuestionId = $answer?->translation_question_id;
                $sourceValueId = $latestValues->get($this->defaultLanguage)?->id;
                $cutOffs = app(TranslationTruncationService::class)->attempts($translationKeyId, $this->targetLanguage, $sourceValueId, AiTranslationResultWriter::contextHash($translationKey->context), $answeredQuestionId);
                $previousTranslation = $this->revision(
                    $latestValues->get($this->defaultLanguage),
                    $latestValues->get($this->targetLanguage),
                    $translationValueRepository,
                    $answeredQuestionId,
                );
                if ($previousTranslation === false || $cutOffs >= TranslationTruncationService::MAX_ATTEMPTS) {
                    $translationDispatchLockService?->release($translationKeyId, $this->targetLanguage);

                    continue;
                }

                $sourceValue = (string) ($latestValues->get($this->defaultLanguage)->translation_value ?? '');
                $batchable = $this->allowMicroBatching
                    && AiTranslationBatchItem::supportsMicroBatching()
                    && (bool) config('ai_translation.micro_batch.enabled', true)
                    && $previousTranslation === null
                    && $answer === null
                    && $cutOffs === 0
                    && $sourceValue !== '';

                $items[] = [
                    'answered_question_id' => $answeredQuestionId,
                    'key' => $translationKey,
                    'team_id' => $translationKey->project->team_id,
                    'credentials' => $credentials,
                    'prompt' => $batchable ? null : $aiTranslationService->preparePrompt($translationKey, $this->defaultLanguage, $this->targetLanguage, $previousTranslation, $answer, $cutOffs === 0),
                    'source_value' => $sourceValue,
                    'source' => $latestValues->get($this->defaultLanguage),
                    'source_value_id' => $sourceValueId,
                    'target_version' => $targetVersion,
                    'force_retranslate' => $this->forceRetranslate,
                    'batchable' => $batchable,
                    'may_ask' => $cutOffs === 0,
                ];
            } catch (Throwable $exception) {
                report(new TranslationKeyBatchFailureException($translationKey->id, $this->targetLanguage, $this->defaultLanguage, $exception));
            }
        }

        $readyItems = [];
        foreach (app(TranslationMicroBatcher::class)->group($items) as $group) {
            $needsPrompt = $group[0]['prompt'] === null;

            // At least one group is sent per job, so a slow project still gets done.
            if ($needsPrompt && $readyItems !== [] && $this->hasReachedTimeLimit($startedAt)) {
                $processedKeyIds = array_values(array_diff($processedKeyIds, array_map(static fn (array $entry): int => $entry['key']->id, $group)));

                continue;
            }

            array_push($readyItems, ...($needsPrompt ? $this->withPrompts($group, $aiTranslationService, $translationDispatchLockService) : $group));
        }
        $items = $readyItems;

        if ($standardKeyIds !== []) {
            $this->continuation($standardKeyIds, AiProcessingMode::Standard, 0)
                ->dispatchContinuation(self::projectIdsFor($translationKeys->only($standardKeyIds)));
        }

        $aiTranslationBatchService->submit($items, $this->targetLanguage, $this->defaultLanguage, $this->spendKeyPrefix, $this->spendDeferrals);

        $this->dispatchFollowUp($translationKeyIds, $processedKeyIds, $translationKeys);
    }

    /**
     * Adds the shared prompt of a group. When it cannot be built, every key gets its own,
     * so one unusable key does not take its siblings with it.
     *
     * @param  non-empty-list<array{key: TranslationKey, team_id: int, credentials: AiProviderCredentials, prompt: string|null, source_value: string, source: TranslationValue|null, source_value_id: int|null, answered_question_id: int|null, target_version: int, batchable: bool, may_ask: bool}>  $group
     * @return list<array{key: TranslationKey, team_id: int, credentials: AiProviderCredentials, prompt: string|null, source_value: string, source: TranslationValue|null, source_value_id: int|null, answered_question_id: int|null, target_version: int, batchable: bool, may_ask: bool, batch_group_key_ids?: list<int>, batch_prompt?: string, batch_combined_source?: string}>
     */
    private function withPrompts(array $group, AiTranslationService $aiTranslationService, ?TranslationDispatchLockService $translationDispatchLockService): array
    {
        if (count($group) > 1) {
            $keys = array_column($group, 'key');
            $keyIds = array_map(static fn (TranslationKey $key): int => $key->id, $keys);
            $sources = array_filter(array_combine($keyIds, array_map(static fn (array $entry): ?TranslationValue => $entry['source'], $group)));
            sort($keyIds);

            try {
                $prepared = $aiTranslationService->prepareBatchPrompt(
                    $keys,
                    $this->defaultLanguage,
                    $this->targetLanguage,
                    sources: $sources,
                );

                return array_map(static fn (array $entry): array => [
                    ...$entry,
                    'batch_group_key_ids' => $keyIds,
                    'batch_prompt' => $prepared['prompt'],
                    'batch_combined_source' => $prepared['combined_source'],
                ], $group);
            } catch (Throwable $exception) {
                report(new TranslationKeyBatchFailureException($keyIds[0], $this->targetLanguage, $this->defaultLanguage, $exception));
            }
        }

        $ready = [];
        foreach ($group as $entry) {
            try {
                $ready[] = [
                    ...$entry,
                    'batchable' => false,
                    'prompt' => $aiTranslationService->preparePrompt($entry['key'], $this->defaultLanguage, $this->targetLanguage, mayAsk: $entry['may_ask']),
                ];
            } catch (Throwable $exception) {
                report(new TranslationKeyBatchFailureException($entry['key']->id, $this->targetLanguage, $this->defaultLanguage, $exception));
                $translationDispatchLockService?->release($entry['key']->id, $this->targetLanguage);
            }
        }

        return $ready;
    }

    /**
     * The credentials to translate this key with, or null when its team may not
     * start AI work paid with the platform's key (spend gate, or a model without a
     * price on the hosted version) or its own key is unusable. An
     * unusable key is reported once per job and its team's keys are skipped, not
     * retried. Credentials stay in local variables: job properties end up in the
     * queue payload.
     *
     * @param  array<int, AiProviderCredentials|null>  $credentialsByTeam
     */
    private function allowedCredentials(TranslationKey $translationKey, array &$credentialsByTeam): ?AiProviderCredentials
    {
        $teamId = $translationKey->project->team_id;

        if (! array_key_exists($teamId, $credentialsByTeam)) {
            try {
                $credentials = app(AiCredentialResolver::class)->forTeam($teamId);
            } catch (AiCredentialsUnavailableException $exception) {
                report(new TeamAiCredentialsUnavailableException($teamId, $this->targetLanguage, $exception));

                return $credentialsByTeam[$teamId] = null;
            }

            if (! app(AiTranslationPriceGuard::class)->allows($credentials, $teamId)) {
                return $credentialsByTeam[$teamId] = null;
            }

            $mayStart = app(AiSpendReservations::class)->mayStart($teamId, $credentials->source);
            $credentialsByTeam[$teamId] = $mayStart ? $credentials : null;
            if ($mayStart) {
                app(AiTranslationBlockNotice::class)->clear($teamId);
            }
        }

        return $credentialsByTeam[$teamId];
    }

    /**
     * Fills a missing target, revises one whose source text changed since it was made, or
     * renews an AI translation made without the newest answer to a question about the
     * key, or with an undone one. Every other target is left alone, whoever wrote it.
     *
     * @return array{source_value: string, target_value: string}|false|null False skips the key.
     */
    private function revision(
        ?TranslationValue $source,
        ?TranslationValue $target,
        TranslationValueRepository $translationValueRepository,
        ?int $answeredQuestionId,
    ): array|false|null {
        $previousTranslation = null;

        if ($target !== null) {
            $previousSource = $translationValueRepository->recordedSource($target, $this->defaultLanguage);

            if ($source === null) {
                return false;
            }

            $unchangedSource = app(TranslationQuestionService::class)->isOutdated($target, $answeredQuestionId) ? null : false;

            if ($previousSource === null || $previousSource->id === $source->id) {
                if ($this->forceRetranslate && ($target->is_ai_translation || $this->overwriteManual)) {
                    return null;
                }

                return $unchangedSource;
            }

            if ($previousSource->translation_value === $source->translation_value) {
                $target->source_value_id = $source->id;
                $target->save();

                if ($this->forceRetranslate && ($target->is_ai_translation || $this->overwriteManual)) {
                    return null;
                }

                return $unchangedSource;
            }

            $previousTranslation = [
                'source_value' => $previousSource->translation_value,
                'target_value' => $target->translation_value,
            ];
        }

        return $previousTranslation;
    }

    /**
     * @param  list<int>  $translationKeyIds
     * @param  list<int>  $processedKeyIds
     * @param  Collection<int, TranslationKey>  $translationKeys
     */
    private function dispatchFollowUp(array $translationKeyIds, array $processedKeyIds, Collection $translationKeys, ?int $delaySeconds = null): void
    {
        $remainingKeyIds = $this->remainingKeyIds($translationKeyIds, $processedKeyIds);

        if ($remainingKeyIds === []) {
            return;
        }

        $job = $this->continuation($remainingKeyIds, $this->processingMode, $this->spendDeferrals);
        if ($delaySeconds !== null) {
            $job->delay(now()->addSeconds($delaySeconds));
        }
        $job->dispatchContinuation(self::projectIdsFor($translationKeys->only($remainingKeyIds)));
    }

    /**
     * @param  list<int>  $retryKeyIds
     * @param  list<string>  $failureMessages
     */
    private function syncFailureReason(array $retryKeyIds, array $failureMessages): string
    {
        $reason = sprintf(
            'Translation sync could not translate keys after %d attempts: %s.',
            self::MAX_SYNC_RETRIES + 1,
            implode(', ', $retryKeyIds),
        );

        if ($failureMessages === []) {
            return $reason.' Concurrent translation locks did not become available.';
        }

        return $reason.' '.implode(' ', array_slice($failureMessages, 0, 3));
    }

    /**
     * Teams can read why a sync run failed. Provider errors may name the model CurlyDots
     * runs, so only messages written for people are passed on; the original is reported.
     */
    private function customerFailureMessage(Throwable $exception): string
    {
        return $exception instanceof HttpExceptionInterface
            ? $exception->getMessage()
            : 'The AI request failed.';
    }

    /**
     * The deferred keys keep their dispatch reservations and this job's start, so
     * they are charged at the same rate when they run.
     *
     * @param  list<int>  $deferredKeyIds
     * @param  Collection<int, TranslationKey>  $translationKeys
     */
    private function deferForCredit(array $deferredKeyIds, Collection $translationKeys, bool $waiting = true): void
    {
        if ($deferredKeyIds === []) {
            return;
        }

        $nextDeferrals = $waiting ? $this->spendDeferrals : $this->spendDeferrals + 1;

        $this->continuation($deferredKeyIds, AiProcessingMode::Standard, $nextDeferrals)
            ->dispatchDeferred(self::projectIdsFor($translationKeys->only($deferredKeyIds)), waitingForHolds: $waiting);
    }

    /**
     * @param  list<int>  $keyIds
     */
    private function continuation(array $keyIds, AiProcessingMode $mode, int $spendDeferrals, ?int $syncRetryCount = null, bool $freshTargetVersions = false, bool $freshSpendKeyPrefix = false, bool $forceRetranslate = false): self
    {
        return new self(
            translationKeyIds: $keyIds,
            targetLanguage: $this->targetLanguage,
            defaultLanguage: $this->defaultLanguage,
            maxDurationSeconds: $this->maxDurationSeconds,
            processingMode: $mode,
            spendDeferrals: $spendDeferrals,
            spendKeyPrefix: $freshSpendKeyPrefix ? null : $this->spendKeyPrefix,
            targetVersions: $freshTargetVersions ? [] : array_intersect_key($this->targetVersions, array_flip($keyIds)),
            syncRunId: $this->syncRunId,
            syncRetryCount: $syncRetryCount ?? $this->syncRetryCount,
            forceRetranslate: $forceRetranslate || $this->forceRetranslate,
            allowMicroBatching: $this->allowMicroBatching,
            overwriteManual: $this->overwriteManual,
        );
    }

    /**
     * @param  list<int>  $translationKeyIds
     * @param  list<int>  $processedKeyIds
     * @return list<int>
     */
    private function remainingKeyIds(array $translationKeyIds, array $processedKeyIds): array
    {
        return array_values(array_diff($translationKeyIds, $processedKeyIds));
    }

    private function hasReachedTimeLimit(float $startedAt): bool
    {
        return ($this->now() - $startedAt) >= $this->maxDurationSeconds;
    }

    protected function now(): float
    {
        return microtime(true);
    }

    protected function jitterSeconds(): int
    {
        return random_int(0, 60);
    }

    protected function retryDelaySeconds(): int
    {
        return [5, 30, 120][$this->syncRetryCount] ?? 120;
    }
}
