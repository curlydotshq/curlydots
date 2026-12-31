<?php

namespace App\Modules\Translations\Services\AiBatch;

use App\Modules\AiUsage\Contracts\AiCredentialResolver;
use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\AiUsage\Data\AiUsageContext;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Enums\AiProcessingMode;
use App\Modules\AiUsage\Enums\AiSpendReservation;
use App\Modules\AiUsage\Enums\AiUsageStatus;
use App\Modules\AiUsage\Exceptions\AiCredentialsUnavailableException;
use App\Modules\AiUsage\Exceptions\UnpricedPlatformModelException;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\AiUsage\Services\AiUsageRecorder;
use App\Modules\Billing\Enums\CreditHoldStatus;
use App\Modules\Billing\Models\CreditHold;
use App\Modules\Translations\Data\AiTranslationResult;
use App\Modules\Translations\Enums\AiTranslationBatchItemStatus;
use App\Modules\Translations\Enums\AiTranslationBatchStatus;
use App\Modules\Translations\Exceptions\AiBatchSubmissionUncertainException;
use App\Modules\Translations\Exceptions\AiOutputTruncatedException;
use App\Modules\Translations\Exceptions\AiProviderRequestException;
use App\Modules\Translations\Exceptions\RateLimitException;
use App\Modules\Translations\Exceptions\TranslationKeyBatchFailureException;
use App\Modules\Translations\Jobs\BatchTranslateTranslationKeysJob;
use App\Modules\Translations\Jobs\CheckTranslationQualityJob;
use App\Modules\Translations\Jobs\PollAiTranslationBatchJob;
use App\Modules\Translations\Models\AiTranslationBatch;
use App\Modules\Translations\Models\AiTranslationBatchItem;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationRepair;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Services\ActiveTranslationTracker;
use App\Modules\Translations\Services\AiSpendReservations;
use App\Modules\Translations\Services\AiTranslationPriceGuard;
use App\Modules\Translations\Services\AiTranslationRequestFactory;
use App\Modules\Translations\Services\AiTranslationResultWriter;
use App\Modules\Translations\Services\AiTranslationService;
use App\Modules\Translations\Services\Qa\TranslationRepairService;
use App\Modules\Translations\Services\TranslationDispatchLockService;
use App\Modules\Translations\Services\TranslationMicroBatcher;
use App\Modules\Translations\Services\TranslationTruncationService;
use Illuminate\Support\Facades\DB;
use Prism\Prism\Schema\ObjectSchema;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * Sends bulk translations through the provider's half-price batch API.
 *
 * A batch that has not ended after ai_translation.batch.fallback_after_seconds is
 * cancelled. Once it has ended, every finished result is used and recorded first;
 * only keys without a usable result are then sent as standard requests, so no
 * translation is paid for twice. If the provider has not settled
 * cancel_grace_seconds after the cancel, the results that exist are read and the
 * rest falls back. The provider may still finish (and charge) some of those
 * requests afterwards, so the batch is watched until its processing window ends:
 * such late results are recorded with their cost, never billed and never stored,
 * because the customer already pays for the fallback.
 */
class AiTranslationBatchService
{
    /**
     * A batch item's hold lasts the providers' 24-hour processing window plus a
     * margin, so a result that arrives late is still covered.
     */
    private const BATCH_HOLD_SECONDS = 25 * 3600;

    /**
     * How often a given-up batch is checked for results the provider still finishes.
     */
    private const LATE_POLL_SECONDS = 900;

    public function __construct(
        private AiTranslationRequestFactory $requests,
        private AiBatchGatewayFactory $gateways,
        private AiCredentialResolver $credentialResolver,
        private AiUsageRecorder $usageRecorder,
        private AiTranslationResultWriter $resultWriter,
        private TranslationDispatchLockService $translationDispatchLockService,
        private ActiveTranslationTracker $activeTranslationTracker,
        private AiTranslationPriceGuard $priceGuard,
        private AiSpendReservations $spendReservations,
        private TranslationRepairService $repairs,
        private ?TranslationMicroBatcher $microBatcher = null,
    ) {}

    /**
     * The one place that decides between batch and standard requests for new work.
     */
    public function usesBatch(AiProviderCredentials $credentials): bool
    {
        return $this->gateways->supports($credentials->provider);
    }

    /**
     * Keys that wait in a live batch for this language and must not be sent again.
     * A batch that may exist at the provider (unconfirmed) counts until it is
     * resolved, however long that takes.
     *
     * @param  list<int>  $translationKeyIds
     * @return list<int>
     */
    public function inFlightKeyIds(array $translationKeyIds, string $targetLanguage, string $logicalJobId): array
    {
        $claimed = AiTranslationBatchItem::query()
            ->whereIn('translation_key_id', $translationKeyIds)
            ->where('status', '!=', AiTranslationBatchItemStatus::Requeued)
            ->whereHas('batch', fn ($query) => $query->where('logical_job_id', $logicalJobId));

        /** @var list<int> */
        return AiTranslationBatchItem::query()
            ->whereIn('translation_key_id', $translationKeyIds)
            ->where('status', AiTranslationBatchItemStatus::Pending)
            ->whereHas('batch', fn ($query) => $query
                ->where('target_language', $targetLanguage)
                ->where(fn ($query) => $query
                    ->where('status', AiTranslationBatchStatus::Unconfirmed)
                    ->orWhere(fn ($query) => $query
                        ->where('status', AiTranslationBatchStatus::Submitted)
                        ->where('updated_at', '>=', now()->subSeconds((int) config('ai_translation.batch.in_flight_window_seconds', 1800))))))
            ->select('translation_key_id')->union($claimed->select('translation_key_id'))
            ->pluck('translation_key_id')
            ->all();
    }

    /**
     * Sends one batch per key owner: all platform-key work together, and each team
     * with its own key separately. Every item carries the credentials its job
     * authorized, and the batch is sent with exactly those: asking for the team's
     * credentials again here could return other ones (a key removed in between
     * would turn into the platform's key without a spending check).
     *
     * @param  list<array{key: TranslationKey, team_id: int, credentials: AiProviderCredentials, prompt: string|null, source_value: string, source_value_id: int|null, answered_question_id: int|null, target_version: int, force_retranslate?: bool, source?: TranslationValue|null, batchable?: bool, may_ask?: bool, batch_group_key_ids?: list<int>, batch_prompt?: string|null, batch_combined_source?: string|null}>  $items
     */
    public function submit(array $items, string $targetLanguage, string $sourceLanguage, string $logicalJobId, int $spendDeferrals): void
    {
        $groups = [];

        foreach ($items as $item) {
            $credentials = $item['credentials'];
            $groupKey = $credentials->source === AiCredentialSource::Team
                ? 'team:'.$item['team_id'].':'.$credentials->version
                : 'platform:'.$credentials->provider;
            $groups[$groupKey]['credentials'] ??= $credentials;
            $groups[$groupKey]['items'][] = $item;
        }

        foreach ($groups as $group) {
            $batch = $this->createBatch($group['items'], $group['credentials'], $targetLanguage, $sourceLanguage, $logicalJobId);
            if ($batch !== null) {
                $this->send($batch, $group['items'], $group['credentials'], $spendDeferrals);
            }
        }
    }

    /**
     * @return int|null seconds until the next poll, or null once the batch is finished
     */
    public function poll(AiTranslationBatch $batch): ?int
    {
        $batch->refresh();
        if ($batch->fallback_pending) {
            $this->dispatchPendingFallback($batch);
        }
        if ($batch->status === AiTranslationBatchStatus::Finished) {
            return null;
        }

        $batch->touch();

        if ($batch->status === AiTranslationBatchStatus::Unconfirmed) {
            return $this->reconcile($batch);
        }

        if ($batch->provider_batch_id === null) {
            return $this->recoverUnsent($batch);
        }

        if ($batch->status === AiTranslationBatchStatus::Submitted) {
            $this->markActive($batch);
        }

        try {
            $credentials = $this->credentialResolver->forSource($batch->team_id, $batch->credential_source, $batch->provider, $batch->credential_version);
        } catch (AiCredentialsUnavailableException $exception) {
            // The key this batch was submitted with is gone or was replaced. The batch
            // is given up without another provider request: a replacement key may
            // belong to another account. Its keys are sent again as standard requests,
            // which resolve and authorize the team's current credentials afresh.
            report($exception);
            if ($batch->status === AiTranslationBatchStatus::AwaitingLateResults) {
                return $this->collectLate($batch, $this->gateways->gateway($batch->provider), null, null);
            }
            $hosted = $batch->credential_source === AiCredentialSource::Platform;
            $this->complete($batch, [], awaitLateResults: $hosted);

            return $hosted ? self::LATE_POLL_SECONDS : null;
        }

        $gateway = $this->gateways->gateway($batch->provider, $credentials);

        try {
            $state = $gateway->state($credentials, $batch->provider_batch_id);
        } catch (RateLimitException) {
            $state = null;
        } catch (AiProviderRequestException $exception) {
            $this->reportProviderError($exception, $credentials);
            $state = null;
        }

        if ($batch->status === AiTranslationBatchStatus::AwaitingLateResults) {
            return $this->collectLate($batch, $gateway, $credentials, $state);
        }

        $fallbackDue = $batch->submitted_at !== null
            && $batch->submitted_at->lte(now()->subSeconds((int) config('ai_translation.batch.fallback_after_seconds', 3600)));

        if ($state === AiBatchState::Ended) {
            if ($this->collect($batch, $gateway, $credentials, givingUp: false)) {
                return null;
            }
            if ($fallbackDue) {
                $this->complete($batch, [], awaitLateResults: true);

                return self::LATE_POLL_SECONDS;
            }

            return $this->pollIntervalSeconds();
        }

        if ($batch->cancel_requested_at === null && ($state === AiBatchState::Cancelling || $fallbackDue)) {
            if ($state !== AiBatchState::Cancelling) {
                $this->cancel($batch, $gateway, $credentials);
            }

            $batch->update(['cancel_requested_at' => now()]);
        }

        if ($batch->cancel_requested_at?->lte(now()->subSeconds((int) config('ai_translation.batch.cancel_grace_seconds', 900)))) {
            $this->collect($batch, $gateway, $credentials, givingUp: true);

            return self::LATE_POLL_SECONDS;
        }

        return $this->pollIntervalSeconds();
    }

    /**
     * @param  list<array{key: TranslationKey, team_id: int, credentials: AiProviderCredentials, prompt: string|null, source_value: string, source_value_id: int|null, answered_question_id: int|null, target_version: int, force_retranslate?: bool, source?: TranslationValue|null, batchable?: bool, may_ask?: bool, batch_group_key_ids?: list<int>, batch_prompt?: string|null, batch_combined_source?: string|null}>  $items
     */
    private function createBatch(array $items, AiProviderCredentials $credentials, string $targetLanguage, string $sourceLanguage, string $logicalJobId): ?AiTranslationBatch
    {
        return DB::transaction(function () use ($items, $credentials, $targetLanguage, $sourceLanguage, $logicalJobId): ?AiTranslationBatch {
            // Serialize the claim with any worker replaying the same job. Release before provider I/O.
            $ids = array_map(static fn (array $item): int => $item['key']->id, $items);
            $locked = TranslationKey::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->pluck('id')->all();
            $available = array_flip(array_diff($locked, $this->inFlightKeyIds($ids, $targetLanguage, $logicalJobId)));
            if ($available === []) {
                return null;
            }
            $batch = AiTranslationBatch::query()->create([
                'logical_job_id' => $logicalJobId,
                'team_id' => $credentials->source === AiCredentialSource::Team ? $credentials->teamId : null,
                'provider' => $credentials->provider,
                'model' => $this->requests->model($credentials),
                'credential_source' => $credentials->source,
                'credential_version' => $credentials->version,
                'source_language' => $sourceLanguage,
                'target_language' => $targetLanguage,
                'status' => AiTranslationBatchStatus::Submitted,
            ]);

            $supportsForceRetranslate = AiTranslationBatchItem::supportsForceRetranslate();
            foreach ($items as $item) {
                if (! isset($available[$item['key']->id])) {
                    continue;
                }
                $attributes = [
                    'translation_key_id' => $item['key']->id,
                    'project_id' => $item['key']->project_id,
                    'team_id' => $item['team_id'],
                    'source_value_id' => $item['source_value_id'],
                    'source_context_hash' => AiTranslationResultWriter::contextHash($item['key']->context),
                    'answered_question_id' => $item['answered_question_id'],
                    'target_version' => $item['target_version'],
                    'status' => AiTranslationBatchItemStatus::Pending,
                ];
                if ($supportsForceRetranslate) {
                    $attributes['force_retranslate'] = (bool) ($item['force_retranslate'] ?? false);
                }
                $batch->items()->create($attributes);
            }

            return $batch;
        });
    }

    /**
     * @param  list<array{key: TranslationKey, team_id: int, credentials: AiProviderCredentials, prompt: string|null, source_value: string, source_value_id: int|null, answered_question_id: int|null, target_version: int, force_retranslate?: bool, source?: TranslationValue|null, batchable?: bool, may_ask?: bool, batch_group_key_ids?: list<int>, batch_prompt?: string|null, batch_combined_source?: string|null}>  $items
     */
    private function send(AiTranslationBatch $batch, array $items, AiProviderCredentials $authorized, int $spendDeferrals): void
    {
        $credentials = $authorized;
        $waitingItems = [];
        $deferredItems = [];
        $standardItems = [];
        $reroutedItems = [];
        /** @var array<int, bool> $onBatchCredentials */
        $onBatchCredentials = [];
        $sending = false;

        try {
            // Submitting is new work, so a team's credentials are first asked for as
            // new work: that refuses a team whose plan stopped including its own key
            // since the job authorized it. Polling a submitted batch does not ask.
            if ($batch->credential_source === AiCredentialSource::Team && $batch->team_id !== null) {
                $this->credentialResolver->forTeam($batch->team_id);
            }

            // Then pinned to the authorized key: a team that removed or replaced its
            // key in the meantime gets no batch on another one.
            $credentials = $this->credentialResolver->forSource($batch->team_id, $batch->credential_source, $batch->provider, $batch->credential_version);
            // The team may have chosen another model since the batch was created.
            $batch->update(['model' => $this->requests->model($credentials)]);
            $this->priceGuard->ensurePriced($credentials, $batch->team_id);
            $requests = [];
            $itemDataByKeyId = [];
            $deleteItemIds = [];
            /** @var array<int, bool> $waitingTeams */
            $waitingTeams = [];
            foreach ($items as $item) {
                $itemDataByKeyId[$item['key']->id] = $item;
            }

            $microBatchingSupported = AiTranslationBatchItem::supportsMicroBatching();
            $eligibleEntries = [];
            foreach ($batch->items()->with('translationKey.project')->orderBy('id')->get() as $batchItem) {
                $itemData = $itemDataByKeyId[(int) $batchItem->translation_key_id] ?? null;

                if ($itemData === null || $batchItem->translationKey === null) {
                    continue;
                }

                if (! $this->stillOnBatchCredentials($batch, $batchItem, $onBatchCredentials)) {
                    $reroutedItems[] = $batchItem;
                    $deleteItemIds[] = $batchItem->id;

                    continue;
                }

                $eligibleEntries[] = [
                    'batch_item' => $batchItem,
                    'key' => $batchItem->translationKey,
                    'prompt' => $itemData['prompt'],
                    'source_value' => $itemData['source_value'],
                    'source' => $itemData['source'] ?? null,
                    'batchable' => $microBatchingSupported && (bool) ($itemData['batchable'] ?? false),
                    'may_ask' => (bool) ($itemData['may_ask'] ?? true),
                    'batch_group_key_ids' => $itemData['batch_group_key_ids'] ?? null,
                    'batch_prompt' => $itemData['batch_prompt'] ?? null,
                    'batch_combined_source' => $itemData['batch_combined_source'] ?? null,
                ];
            }

            $microBatcher = $this->microBatcher ?? app(TranslationMicroBatcher::class);
            $aiTranslationService = app(AiTranslationService::class);
            $groupedEntries = $microBatchingSupported
                ? $microBatcher->group($eligibleEntries)
                : array_map(static fn (array $entry): array => [$entry], $eligibleEntries);

            foreach ($groupedEntries as $group) {
                $leaderEntry = $group[0];
                $leaderItem = $leaderEntry['batch_item'];
                $groupBatchItems = array_map(static fn (array $entry): AiTranslationBatchItem => $entry['batch_item'], $group);

                if ($leaderItem->team_id !== null && isset($waitingTeams[$leaderItem->team_id])) {
                    foreach ($groupBatchItems as $groupItem) {
                        $waitingItems[] = $groupItem;
                        $deleteItemIds[] = $groupItem->id;
                    }

                    continue;
                }

                try {
                    if (count($group) === 1) {
                        $prompt = $leaderEntry['prompt'] ?? $aiTranslationService->preparePrompt(
                            $leaderEntry['key'],
                            $batch->source_language,
                            $batch->target_language,
                            mayAsk: $leaderEntry['may_ask'],
                        );
                        $sourceText = $leaderEntry['source_value'];
                        $schema = null;
                    } else {
                        $groupKeyIds = array_map(static fn (array $entry): int => $entry['key']->id, $group);
                        sort($groupKeyIds);
                        $prebuiltIds = $leaderEntry['batch_group_key_ids'];

                        if (is_array($prebuiltIds) && $prebuiltIds === $groupKeyIds && is_string($leaderEntry['batch_prompt']) && is_string($leaderEntry['batch_combined_source'])) {
                            $prompt = $leaderEntry['batch_prompt'];
                            $sourceText = $leaderEntry['batch_combined_source'];
                        } else {
                            $groupKeys = array_map(static fn (array $entry): TranslationKey => $entry['key'], $group);
                            $mayAsk = ! in_array(false, array_map(static fn (array $entry): bool => $entry['may_ask'], $group), true);
                            $prepared = $aiTranslationService->prepareBatchPrompt(
                                $groupKeys,
                                $batch->source_language,
                                $batch->target_language,
                                $mayAsk,
                                array_filter(array_combine(array_map(static fn (TranslationKey $key): int => $key->id, $groupKeys), array_column($group, 'source'))),
                            );
                            $prompt = $prepared['prompt'];
                            $sourceText = $prepared['combined_source'];
                        }
                        $schema = $this->requests->batchSchema();
                    }
                } catch (Throwable $exception) {
                    report(new TranslationKeyBatchFailureException((int) $leaderItem->translation_key_id, $batch->target_language, $batch->source_language, $exception));
                    foreach ($groupBatchItems as $groupItem) {
                        $deleteItemIds[] = $groupItem->id;
                        if (count($group) > 1) {
                            // One unusable key must not take its siblings with it.
                            $standardItems[] = $groupItem;
                        } elseif ($groupItem->translation_key_id !== null) {
                            $this->translationDispatchLockService->release((int) $groupItem->translation_key_id, $batch->target_language);
                        }
                    }

                    continue;
                }
                $waitingForCredit = false;
                $reservation = $this->reserveItem($leaderItem, $credentials, $prompt, $spendDeferrals, $waitingForCredit, $sourceText, $schema, $groupBatchItems);

                if ($reservation !== AiSpendReservation::Held) {
                    if ($reservation === null) {
                        if ($waitingForCredit) {
                            foreach ($groupBatchItems as $groupItem) {
                                $waitingItems[] = $groupItem;
                            }
                            if ($leaderItem->team_id !== null) {
                                $waitingTeams[$leaderItem->team_id] = true;
                            }
                        } else {
                            foreach ($groupBatchItems as $groupItem) {
                                $deferredItems[] = $groupItem;
                            }
                        }
                    } elseif ($reservation === AiSpendReservation::StandardOnly) {
                        foreach ($groupBatchItems as $groupItem) {
                            $standardItems[] = $groupItem;
                        }
                    }
                    foreach ($groupBatchItems as $groupItem) {
                        $deleteItemIds[] = $groupItem->id;
                    }

                    continue;
                }

                if (count($group) > 1) {
                    $groupIds = array_map(static fn (AiTranslationBatchItem $groupItem): int => $groupItem->id, $groupBatchItems);
                    AiTranslationBatchItem::query()->whereIn('id', $groupIds)->update(['request_leader_id' => $leaderItem->id]);
                    foreach ($groupBatchItems as $groupItem) {
                        $groupItem->request_leader_id = $leaderItem->id;
                    }
                }

                $requests[$leaderItem->customId()] = $this->requests
                    ->pendingRequest($prompt, $credentials, $schema)
                    ->toRequest();
            }

            if ($deleteItemIds !== []) {
                AiTranslationBatchItem::query()->whereIn('id', $deleteItemIds)->delete();
            }

            $this->deferForCredit($batch, $waitingItems, $spendDeferrals, waiting: true);
            $this->deferForCredit($batch, $deferredItems, $spendDeferrals, waiting: false);
            $this->requeue($batch, $reroutedItems, $spendDeferrals);
            $this->requeue($batch, $standardItems, $spendDeferrals, mode: AiProcessingMode::Standard);

            if ($requests === []) {
                $batch->update(['status' => AiTranslationBatchStatus::Finished, 'finished_at' => now()]);

                return;
            }

            if (! $this->startSubmission($batch)) {
                return;
            }

            $sending = true;
            $providerBatchId = $this->gateways->gateway($batch->provider, $credentials)->submit($credentials, $requests, (string) $batch->submission_token);
        } catch (RateLimitException $exception) {
            $pendingItems = $this->pendingItems($batch);
            // Do not immediately wake deferred jobs against a rate-limited provider.
            $this->finishUnsent($batch, 'rate_limited', AiTranslationBatchItemStatus::Requeued, resumeDeferred: false);
            $this->requeue($batch, $pendingItems, $spendDeferrals, max(0, $exception->retryAfterSeconds() ?? 0) + random_int(0, 60));

            return;
        } catch (UnpricedPlatformModelException) {
            // Unpriced models fail before reserving holds and would fail again if woken.
            $this->finishUnsent($batch, null, AiTranslationBatchItemStatus::Fallback, resumeDeferred: false);
            $this->dispatchPendingFallback($batch);

            return;
        } catch (Throwable $exception) {
            if ($sending && ! $exception instanceof AiProviderRequestException) {
                $this->awaitConfirmation($batch, $exception);

                return;
            }

            $exception instanceof AiProviderRequestException
                ? $this->reportProviderError($exception, $credentials)
                : report($exception);
            $errorCode = $exception instanceof AiProviderRequestException || $exception instanceof AiCredentialsUnavailableException
                ? $exception->errorCode
                : 'submit_failed';
            $this->finishUnsent($batch, $errorCode, AiTranslationBatchItemStatus::Fallback);
            $this->dispatchPendingFallback($batch);

            return;
        }

        $confirmed = AiTranslationBatch::query()
            ->whereKey($batch->id)
            ->where('status', AiTranslationBatchStatus::Unconfirmed)
            ->update(['provider_batch_id' => $providerBatchId, 'status' => AiTranslationBatchStatus::Submitted, 'submitted_at' => now(), 'updated_at' => now()]);
        $batch->refresh();

        if ($confirmed === 0) {
            return;
        }

        $this->markActive($batch);
        PollAiTranslationBatchJob::dispatch($batch->id)->delay(now()->addSeconds($this->pollIntervalSeconds()));
    }

    /**
     * A platform-key batch spends the hosted credit of every team in it, so each
     * team's credentials are asked for again right before its items are reserved:
     * a team that added its own key (or whose platform provider changed) since the
     * job authorized it is taken out and sent again with its current credentials.
     *
     * @param  array<int, bool>  $checkedTeams
     */
    private function stillOnBatchCredentials(AiTranslationBatch $batch, AiTranslationBatchItem $item, array &$checkedTeams): bool
    {
        if ($batch->credential_source !== AiCredentialSource::Platform || $item->team_id === null) {
            return true;
        }

        if (! isset($checkedTeams[$item->team_id])) {
            try {
                $current = $this->credentialResolver->forTeam($item->team_id);
                $checkedTeams[$item->team_id] = $current->source === AiCredentialSource::Platform && $current->provider === $batch->provider;
            } catch (AiCredentialsUnavailableException) {
                $checkedTeams[$item->team_id] = false;
            }
        }

        return $checkedTeams[$item->team_id];
    }

    /**
     * Durably marks the batch as possibly sent before its create request goes out,
     * so a crash or a lost answer leaves a record that is looked up, not resent.
     *
     * @return bool false when the batch was already given up as never sent
     */
    private function startSubmission(AiTranslationBatch $batch): bool
    {
        $attributes = [
            'status' => AiTranslationBatchStatus::Unconfirmed,
            'submission_started_at' => now(),
        ];

        $started = AiTranslationBatch::query()
            ->whereKey($batch->id)
            ->where('status', AiTranslationBatchStatus::Submitted)
            ->whereNull('submission_started_at')
            ->update([...$attributes, 'updated_at' => now()]);

        if ($started === 0) {
            $items = $batch->items;
            $releasedTeamIds = $this->heldTeamIds($batch, $items);
            foreach ($items as $item) {
                if ($item->isRequestLeader()) {
                    $this->spendReservations->release($item->spendKey());
                }
            }
            $this->spendReservations->resumeDeferredForTeams($releasedTeamIds);

            return false;
        }

        $batch->forceFill($attributes)->syncOriginal();

        return true;
    }

    /**
     * The create request may have started a batch: its items keep their holds and
     * stay in flight, and the batch is looked up after reconcile_after_seconds.
     */
    private function awaitConfirmation(AiTranslationBatch $batch, Throwable $exception): void
    {
        if (! $exception instanceof AiBatchSubmissionUncertainException) {
            report($exception);
        }

        report(new AiBatchSubmissionUncertainException(
            $exception instanceof AiBatchSubmissionUncertainException ? $exception->errorCode : 'submit_interrupted',
            sprintf('AI translation batch %d may have been created at %s without a usable batch ID; its keys stay held until it is found or shown not to exist.', $batch->id, $batch->provider),
        ));

        $this->markActive($batch);
        PollAiTranslationBatchJob::dispatch($batch->id)->delay(now()->addSeconds($this->reconcileAfterSeconds()));
    }

    /**
     * Looks up a batch whose create request may have reached the provider. Found:
     * it is polled like any submitted batch, timed from its create request. Not
     * found: nothing was created, so its holds are released and its keys sent
     * again. Unknown: it is asked again until the provider's processing window has
     * passed; then its keys fall back without a hold, and operators are told.
     *
     * @return int|null seconds until the next poll, or null once the batch is finished
     */
    private function reconcile(AiTranslationBatch $batch): ?int
    {
        $startedAt = $batch->submission_started_at ?? $batch->created_at;

        if ($startedAt->gt(now()->subSeconds($this->reconcileAfterSeconds()))) {
            $this->markActive($batch);

            return $this->reconcileAfterSeconds();
        }

        try {
            $credentials = $this->credentialResolver->forSource($batch->team_id, $batch->credential_source, $batch->provider, $batch->credential_version);
        } catch (AiCredentialsUnavailableException $exception) {
            report($exception);
            if ($batch->credential_source === AiCredentialSource::Platform && $startedAt->copy()->addSeconds(self::BATCH_HOLD_SECONDS)->isFuture()) {
                return self::LATE_POLL_SECONDS;
            }
            $this->giveUpUnconfirmed($batch, $exception->errorCode);

            return null;
        }

        $reconcileQuery = $batch->items()->where('status', AiTranslationBatchItemStatus::Pending);
        if (AiTranslationBatchItem::supportsMicroBatching()) {
            $reconcileQuery->where(fn ($query) => $query->whereNull('request_leader_id')->orWhereColumn('request_leader_id', 'id'));
        }

        /** @var list<string> $customIds */
        $customIds = $reconcileQuery->get()
            ->map(static fn (AiTranslationBatchItem $item): string => $item->customId())->all();

        try {
            $providerBatchId = $this->gateways->gateway($batch->provider, $credentials)->findSubmitted($credentials, (string) $batch->submission_token, $startedAt, $customIds);
        } catch (RateLimitException|AiProviderRequestException|AiBatchSubmissionUncertainException $exception) {
            if ($exception instanceof AiProviderRequestException) {
                $this->reportProviderError($exception, $credentials);
            }

            if ($startedAt->copy()->addSeconds(self::BATCH_HOLD_SECONDS)->isPast()) {
                $this->giveUpUnconfirmed($batch, 'submission_unconfirmed');

                return null;
            }

            $this->markActive($batch);

            return self::LATE_POLL_SECONDS;
        }

        if ($providerBatchId === null) {
            $pendingItems = $this->pendingItems($batch);

            if ($this->finishLocked($batch, AiTranslationBatchStatus::Unconfirmed, null, AiTranslationBatchItemStatus::Requeued)) {
                $this->finishActive($batch);
                $this->requeue($batch, $pendingItems);
            }

            return null;
        }

        AiTranslationBatch::query()
            ->whereKey($batch->id)
            ->where('status', AiTranslationBatchStatus::Unconfirmed)
            ->update(['provider_batch_id' => $providerBatchId, 'status' => AiTranslationBatchStatus::Submitted, 'submitted_at' => $startedAt, 'updated_at' => now()]);
        $batch->refresh();
        $this->markActive($batch);

        return $this->pollIntervalSeconds();
    }

    /**
     * The batch could not be confirmed while the provider could still process it.
     * Its items are recorded as failed and unbilled, their holds released, and
     * their keys sent as standard requests; operators can check the provider.
     */
    private function giveUpUnconfirmed(AiTranslationBatch $batch, string $errorCode): void
    {
        if (! $this->finishLocked($batch, AiTranslationBatchStatus::Unconfirmed, $errorCode, AiTranslationBatchItemStatus::Fallback)) {
            return;
        }

        report(new AiBatchSubmissionUncertainException($errorCode, sprintf(
            'AI translation batch %d could not be confirmed at %s (create request sent %s); its keys fall back to standard requests and any charge for it is not billed.',
            $batch->id,
            $batch->provider,
            ($batch->submission_started_at ?? $batch->created_at)->toIso8601String(),
        )));
        $this->finishActive($batch);
        $this->dispatchPendingFallback($batch);
    }

    /**
     * A batch whose worker died before its create request: nothing was sent, so its
     * holds are released and its keys sent again, once the job that built it has
     * surely stopped.
     *
     * @return int|null seconds until the next poll, or null once the batch is finished
     */
    private function recoverUnsent(AiTranslationBatch $batch): ?int
    {
        if ($batch->created_at->gt(now()->subSeconds((int) config('ai_translation.batch.unsent_after_seconds', 900)))) {
            return $this->pollIntervalSeconds();
        }

        $pendingItems = $this->pendingItems($batch);

        if (! $this->finishLocked($batch, AiTranslationBatchStatus::Submitted, null, AiTranslationBatchItemStatus::Requeued)) {
            return $batch->refresh()->status === AiTranslationBatchStatus::Finished ? null : $this->pollIntervalSeconds();
        }

        report(new AiBatchSubmissionUncertainException('never_sent', sprintf('AI translation batch %d was built but never sent; its holds were released and its keys queued again.', $batch->id)));
        $this->finishActive($batch);
        $this->requeue($batch, $pendingItems);

        return null;
    }

    /**
     * finishUnsent() for a batch still in $status without a provider batch ID,
     * under a row lock so a concurrent submission or lookup cannot also finish it.
     */
    private function finishLocked(AiTranslationBatch $batch, AiTranslationBatchStatus $status, ?string $errorCode, AiTranslationBatchItemStatus $itemStatus): bool
    {
        return DB::transaction(function () use ($batch, $status, $errorCode, $itemStatus): bool {
            $locked = AiTranslationBatch::query()->whereKey($batch->id)->lockForUpdate()->first();

            if ($locked === null || $locked->status !== $status || $locked->provider_batch_id !== null
                || ($status === AiTranslationBatchStatus::Submitted && $locked->submission_started_at !== null)) {
                return false;
            }

            $this->finishUnsent($locked, $errorCode, $itemStatus);
            $batch->refresh();

            return true;
        });
    }

    /**
     * @return list<AiTranslationBatchItem>
     */
    private function pendingItems(AiTranslationBatch $batch): array
    {
        /** @var list<AiTranslationBatchItem> */
        return $batch->items()->where('status', AiTranslationBatchItemStatus::Pending)->with('translationKey')->get()->all();
    }

    /**
     * The provider refused the whole batch, so nothing was processed or charged. A
     * batch that was never sent ($errorCode null) leaves no usage rows.
     */
    private function finishUnsent(AiTranslationBatch $batch, ?string $errorCode, AiTranslationBatchItemStatus $itemStatus, bool $resumeDeferred = true): void
    {
        $releasedTeamIds = [];

        DB::transaction(function () use ($batch, $errorCode, $itemStatus, $resumeDeferred, &$releasedTeamIds): void {
            $items = $batch->items()->get();
            if ($resumeDeferred) {
                $releasedTeamIds = $this->heldTeamIds($batch, $items);
            }

            foreach ($items as $item) {
                if ($item->isRequestLeader()) {
                    if ($errorCode !== null) {
                        $this->recordUsage($batch, $item, AiBatchItemResult::failed($errorCode));
                    } else {
                        $this->spendReservations->release($item->spendKey());
                    }
                }
                $item->update(['status' => $itemStatus]);
            }

            $batch->update([
                'status' => AiTranslationBatchStatus::Finished,
                'finished_at' => now(),
                'fallback_pending' => $itemStatus === AiTranslationBatchItemStatus::Fallback,
            ]);
        });

        if ($releasedTeamIds !== []) {
            $this->spendReservations->resumeDeferredForTeams($releasedTeamIds);
        }
    }

    private function cancel(AiTranslationBatch $batch, AiBatchGateway $gateway, AiProviderCredentials $credentials): void
    {
        try {
            $gateway->cancel($credentials, (string) $batch->provider_batch_id);
        } catch (RateLimitException) {
            // The grace period still ends the wait.
        } catch (AiProviderRequestException $exception) {
            $this->reportProviderError($exception, $credentials);
        }
    }

    /**
     * @return bool false when the results could not be read yet and the batch should be polled again
     */
    private function collect(AiTranslationBatch $batch, AiBatchGateway $gateway, AiProviderCredentials $credentials, bool $givingUp): bool
    {
        try {
            $results = $gateway->results($credentials, (string) $batch->provider_batch_id);
        } catch (RateLimitException|AiProviderRequestException $exception) {
            if ($exception instanceof AiProviderRequestException) {
                $this->reportProviderError($exception, $credentials);
            }

            if (! $givingUp) {
                return false;
            }

            $results = [];
        }

        $this->complete($batch, $results, awaitLateResults: $givingUp);

        if ($batch->refresh()->status === AiTranslationBatchStatus::Finished) {
            $gateway->discard($credentials, (string) $batch->provider_batch_id);
        }

        return true;
    }

    /**
     * Records what the provider still charged for requests of a given-up batch once
     * it has ended, then deletes the batch at the provider. A request counts as late
     * when its item fell back with nothing charged at give-up and its late result
     * used tokens. After the processing window the batch is closed without them.
     *
     * @return int|null seconds until the next poll, or null once the batch is finished
     */
    private function collectLate(AiTranslationBatch $batch, AiBatchGateway $gateway, ?AiProviderCredentials $credentials, ?AiBatchState $state): ?int
    {
        $windowOver = ($batch->submitted_at ?? $batch->created_at)->copy()->addSeconds(self::BATCH_HOLD_SECONDS)->isPast();
        $results = [];

        $reconciled = false;
        if ($state === AiBatchState::Ended && $credentials !== null) {
            try {
                $results = $gateway->results($credentials, (string) $batch->provider_batch_id);
                $reconciled = true;
            } catch (RateLimitException|AiProviderRequestException $exception) {
                if ($exception instanceof AiProviderRequestException) {
                    $this->reportProviderError($exception, $credentials);
                }

                if (! $windowOver) {
                    return self::LATE_POLL_SECONDS;
                }
            }
        } elseif (! $windowOver) {
            return self::LATE_POLL_SECONDS;
        }

        DB::transaction(function () use ($batch, $results, $reconciled): void {
            $locked = AiTranslationBatch::query()->whereKey($batch->id)->lockForUpdate()->first();

            if ($locked?->status !== AiTranslationBatchStatus::AwaitingLateResults) {
                return;
            }

            if (! $reconciled) {
                report(new \RuntimeException("Batch {$locked->id} still has unresolved provider costs after its processing window."));
            }
            foreach ($locked->items()->where('status', AiTranslationBatchItemStatus::Fallback)->get() as $item) {
                if (! $item->isRequestLeader()) {
                    continue;
                }

                CreditHold::query()->where('key', $item->spendKey())->where('status', CreditHoldStatus::ProviderOnly)
                    ->update(['status' => CreditHoldStatus::Released]);
                $result = $results[$item->customId()] ?? null;
                $chargedAtGiveUp = AiUsageRecord::query()->whereKey($item->ai_usage_record_id)
                    ->where(fn ($query) => $query->where('input_tokens', '>', 0)->orWhere('output_tokens', '>', 0))
                    ->exists();

                if ($result === null || $chargedAtGiveUp || $result->usage->inputTokens + $result->usage->outputTokens === 0) {
                    continue;
                }

                $this->recordUsage($locked, $item, $result, late: true);
            }

            $locked->update(['status' => AiTranslationBatchStatus::Finished, 'finished_at' => now()]);
        });

        if ($reconciled) {
            $gateway->discard($credentials, (string) $batch->provider_batch_id);
        }

        return null;
    }

    /**
     * Records every request of the batch, stores the usable results and sends the
     * rest as standard requests. A result with a correctable error waits for its
     * correction, which stores it; the others do not wait for it.
     *
     * @param  array<string, AiBatchItemResult>  $results
     */
    private function complete(AiTranslationBatch $batch, array $results, bool $awaitLateResults = false): void
    {
        $storedKeys = [];
        $truncatedKeys = [];
        $refusedKeyIds = [];
        $repairs = [];
        $settledTeamIds = [];

        DB::transaction(function () use ($batch, $results, $awaitLateResults, &$storedKeys, &$truncatedKeys, &$refusedKeyIds, &$repairs, &$settledTeamIds): void {
            $batch = AiTranslationBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();
            if ($batch->status !== AiTranslationBatchStatus::Submitted) {
                return;
            }
            $pending = $batch->items()->where('status', AiTranslationBatchItemStatus::Pending)->with('translationKey')->lockForUpdate()->get();
            $settledTeamIds = $this->heldTeamIds($batch, $pending);
            /** @var array<int, list<AiTranslationBatchItem>> $microBatchGroups */
            $microBatchGroups = [];
            /** @var list<AiTranslationBatchItem> $soloItems */
            $soloItems = [];

            foreach ($pending as $item) {
                if ($item->request_leader_id !== null) {
                    $microBatchGroups[$item->request_leader_id][] = $item;
                } else {
                    $soloItems[] = $item;
                }
            }

            foreach ($soloItems as $item) {
                $result = ($results[$item->customId()] ?? AiBatchItemResult::failed('batch_not_processed'))->forSingleKey();
                $this->recordUsage($batch, $item, $result);
                $translationKey = $item->translationKey;
                $repair = $result->translatedValue === null || $translationKey === null ? null : $this->defer($batch, $item, $translationKey, $result);
                $stored = $repair === null && $result->translatedValue !== null && $translationKey !== null
                    && $this->store($batch, $item, $translationKey, $result->translatedValue);

                $truncated = $result->errorCode === AiBatchItemResult::TRUNCATED;
                $fallback = $result->translatedValue === null && ! $truncated;
                if ($awaitLateResults && $fallback && $result->usage->inputTokens + $result->usage->outputTokens === 0) {
                    CreditHold::query()->where('key', $item->spendKey())->where('status', CreditHoldStatus::Released)
                        ->update(['status' => CreditHoldStatus::ProviderOnly]);
                }
                $item->update([
                    'status' => $fallback && ($translationKey !== null || $awaitLateResults)
                        ? AiTranslationBatchItemStatus::Fallback
                        : AiTranslationBatchItemStatus::Completed,
                ]);

                if ($translationKey === null) {
                    continue;
                }

                if ($truncated) {
                    app(TranslationTruncationService::class)->record($translationKey->id, $batch->target_language, $item->source_value_id, $item->source_context_hash, $item->answered_question_id);
                    $truncatedKeys[] = $translationKey;
                } elseif ($repair !== null) {
                    $repairs[] = $repair;
                } elseif ($stored) {
                    $storedKeys[] = ['item' => $item, 'key' => $translationKey, 'question' => $result->question];
                } elseif (! $fallback) {
                    $refusedKeyIds[] = $translationKey->id;
                }
            }

            foreach ($microBatchGroups as $leaderId => $groupItems) {
                $leader = collect($groupItems)->firstWhere('id', $leaderId);
                if ($leader === null) {
                    report(new \RuntimeException("Micro-batch leader item {$leaderId} is missing from pending items in batch {$batch->id}."));
                    foreach ($groupItems as $item) {
                        $item->update([
                            'status' => ($item->translationKey !== null || $awaitLateResults)
                                ? AiTranslationBatchItemStatus::Fallback
                                : AiTranslationBatchItemStatus::Completed,
                        ]);
                    }

                    continue;
                }

                $groupKeyIds = array_values(array_filter(array_map(static fn (AiTranslationBatchItem $groupItem): ?int => $groupItem->translation_key_id, $groupItems)));
                $result = ($results[$leader->customId()] ?? AiBatchItemResult::failed('batch_not_processed'))->forGroup($groupKeyIds);
                $usageRecordId = $this->recordUsage($batch, $leader, $result);

                if ($usageRecordId !== null) {
                    foreach ($groupItems as $groupItem) {
                        if ($groupItem->id !== $leader->id) {
                            $groupItem->update(['ai_usage_record_id' => $usageRecordId]);
                        }
                    }
                }

                $groupFallbackWithoutUsage = $result->batchTranslations === null
                    && $result->errorCode !== AiBatchItemResult::TRUNCATED
                    && $result->usage->inputTokens + $result->usage->outputTokens === 0;
                if ($awaitLateResults && $groupFallbackWithoutUsage) {
                    CreditHold::query()->where('key', $leader->spendKey())->where('status', CreditHoldStatus::Released)
                        ->update(['status' => CreditHoldStatus::ProviderOnly]);
                }

                foreach ($groupItems as $item) {
                    $translationKey = $item->translationKey;
                    $entry = ($translationKey !== null && $result->batchTranslations !== null)
                        ? ($result->batchTranslations[$translationKey->id] ?? null)
                        : null;

                    if ($entry === null) {
                        $item->update([
                            'status' => ($translationKey !== null || $awaitLateResults)
                                ? AiTranslationBatchItemStatus::Fallback
                                : AiTranslationBatchItemStatus::Completed,
                        ]);

                        continue;
                    }

                    $itemResult = new AiBatchItemResult(
                        translatedValue: $entry['translated_value'],
                        usage: $result->usage,
                        providerRequestId: $result->providerRequestId,
                        question: $entry['question'],
                    );
                    $repair = $this->defer($batch, $item, $translationKey, $itemResult);
                    $stored = $repair === null && $this->store($batch, $item, $translationKey, $entry['translated_value']);

                    $item->update(['status' => AiTranslationBatchItemStatus::Completed]);

                    if ($repair !== null) {
                        $repairs[] = $repair;
                    } elseif ($stored) {
                        $storedKeys[] = ['item' => $item, 'key' => $translationKey, 'question' => $entry['question']];
                    } else {
                        $refusedKeyIds[] = $translationKey->id;
                    }
                }
            }

            $fallback = $batch->items()->where('status', AiTranslationBatchItemStatus::Fallback);
            $late = $awaitLateResults && $fallback->exists();
            $batch->update([
                'status' => $late ? AiTranslationBatchStatus::AwaitingLateResults : AiTranslationBatchStatus::Finished,
                'finished_at' => $late ? null : now(),
                'fallback_pending' => $fallback->whereNotNull('translation_key_id')->exists(),
            ]);
        });

        foreach ($truncatedKeys as $truncatedKey) {
            $this->translationDispatchLockService->release($truncatedKey->id, $batch->target_language);
            report(new AiOutputTruncatedException($truncatedKey->id, $batch->target_language));
        }

        foreach ($refusedKeyIds as $refusedKeyId) {
            $this->translationDispatchLockService->release($refusedKeyId, $batch->target_language);
        }

        foreach ($storedKeys as $stored) {
            $this->resultWriter->finish(
                $stored['key'],
                $batch->target_language,
                $batch->source_language,
                $stored['item']->source_value_id,
                $stored['item']->source_context_hash,
                AiProcessingMode::Batch,
                $this->translationDispatchLockService,
                $stored['question'],
            );
        }

        CheckTranslationQualityJob::dispatchFor(array_column($storedKeys, 'key'), $batch->source_language, $batch->target_language, aiTranslations: true);
        $this->repairs->start($repairs);
        $this->finishActive($batch);
        $this->dispatchPendingFallback($batch);
        $this->spendReservations->resumeDeferredForTeams($settledTeamIds);
    }

    /**
     * Teams that currently hold an open credit hold for at least one of these batch items.
     *
     * @param  iterable<AiTranslationBatchItem>  $items
     * @return list<int>
     */
    private function heldTeamIds(AiTranslationBatch $batch, iterable $items): array
    {
        if ($batch->credential_source !== AiCredentialSource::Platform) {
            return [];
        }

        $spendKeys = [];
        foreach ($items as $item) {
            if ($item->team_id !== null && $item->isRequestLeader()) {
                $spendKeys[] = $item->spendKey();
            }
        }

        if ($spendKeys === []) {
            return [];
        }

        /** @var list<int> */
        return CreditHold::query()
            ->whereIn('key', $spendKeys)
            ->where('status', CreditHoldStatus::Held)
            ->distinct()
            ->pluck('team_id')
            ->map(static fn (mixed $teamId): int => (int) $teamId)
            ->all();
    }

    private function dispatchPendingFallback(AiTranslationBatch $batch): void
    {
        DB::transaction(function () use ($batch): void {
            $locked = AiTranslationBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();
            if (! $locked->fallback_pending) {
                return;
            }
            $items = $locked->items()->where('status', AiTranslationBatchItemStatus::Fallback)->with('translationKey')->orderBy('id')->get();
            foreach ([false, true] as $forceRetranslate) {
                $keys = [];
                $targetVersions = [];
                foreach ($items as $item) {
                    if ($item->translationKey !== null && (bool) $item->force_retranslate === $forceRetranslate) {
                        $keys[] = $item->translationKey;
                        $targetVersions[$item->translationKey->id] = $item->target_version;
                    }
                }
                $this->fallBackToStandardRequests($locked, $keys, $targetVersions, $forceRetranslate);
            }
            $locked->update(['fallback_pending' => false]);
        });
    }

    private function reportProviderError(AiProviderRequestException $exception, AiProviderCredentials $credentials): void
    {
        report($exception);

        if (in_array($exception->errorCode, ['http_401', 'http_403'], true)) {
            $this->credentialResolver->reportRejected($credentials);
        }
    }

    private function defer(AiTranslationBatch $batch, AiTranslationBatchItem $item, TranslationKey $translationKey, AiBatchItemResult $result): ?TranslationRepair
    {
        return $this->repairs->defer(new AiTranslationResult(
            translationKey: $translationKey,
            sourceLanguage: $batch->source_language,
            targetLanguage: $batch->target_language,
            translatedValue: (string) $result->translatedValue,
            targetVersion: $item->target_version,
            sourceValueId: $item->source_value_id,
            sourceContextHash: $item->source_context_hash,
            answeredQuestionId: $item->answered_question_id,
            question: $result->question,
            processingMode: AiProcessingMode::Batch,
        ));
    }

    /**
     * @return bool whether the translation was stored; false when a newer target value wins
     */
    private function store(AiTranslationBatch $batch, AiTranslationBatchItem $item, TranslationKey $translationKey, string $translatedValue): bool
    {
        try {
            $this->resultWriter->write($translationKey, $batch->target_language, $translatedValue, $item->target_version, $item->source_value_id, $item->answered_question_id);

            return true;
        } catch (ConflictHttpException) {
            return false;
        } catch (Throwable $exception) {
            // Roll back settlement and leave the provider output available for the next poll.
            throw new TranslationKeyBatchFailureException($translationKey->id, $batch->target_language, $batch->source_language, $exception);
        }
    }

    /**
     * A late result was paid for after its fallback: it is recorded unbilled and its
     * item keeps the give-up record its hold was settled or released with.
     */
    private function recordUsage(AiTranslationBatch $batch, AiTranslationBatchItem $item, AiBatchItemResult $result, bool $late = false): ?int
    {
        $succeeded = $result->translatedValue !== null || $result->batchTranslations !== null;
        $record = $this->usageRecorder->record(
            context: new AiUsageContext(
                teamId: $item->team_id,
                projectId: $item->project_id,
                translationKeyId: $item->isMicroBatched() ? null : $item->translation_key_id,
                languageCode: $batch->target_language,
            ),
            provider: $batch->provider,
            model: $batch->model,
            processingMode: AiProcessingMode::Batch,
            credentialSource: $batch->credential_source,
            status: $succeeded ? AiUsageStatus::Succeeded : AiUsageStatus::Failed,
            usage: $result->usage,
            providerRequestId: $result->providerRequestId,
            errorCode: $late ? 'late_result' : $result->errorCode,
            requestedAt: $batch->submitted_at ?? $batch->created_at,
            billable: ! $late,
        );

        if ($late) {
            return null;
        }

        $item->update(['ai_usage_record_id' => $record->id]);
        $this->spendReservations->finish($item->spendKey(), $record);

        return $record->id;
    }

    /**
     * Holds the item's expected cost until its result is recorded, for as
     * long as the provider may still process it. Held means it is sent. Null means
     * the team's credit is tied up in other holds, so the key is tried again later
     * in the same AI job. Refused (out of credit) and AlreadySettled take the key out
     * of the batch; out of credit releases its dispatch reservation and tells the team.
     *
     * @param  list<AiTranslationBatchItem>  $groupItems
     */
    private function reserveItem(AiTranslationBatchItem $item, AiProviderCredentials $credentials, string $prompt, int $spendDeferrals, bool &$waitingForCredit = false, ?string $sourceText = null, ?ObjectSchema $schema = null, array $groupItems = []): ?AiSpendReservation
    {
        if ($item->team_id === null) {
            return AiSpendReservation::Held;
        }

        $reservation = $this->spendReservations->reserve($item->spendKey(), $item->team_id, $credentials, $prompt, self::BATCH_HOLD_SECONDS, $schema, $sourceText);

        if ($reservation !== AiSpendReservation::Refused && $reservation !== AiSpendReservation::Waiting) {
            return $reservation;
        }

        $waiting = $reservation === AiSpendReservation::Waiting;

        if ($this->spendReservations->defersRefused($item->spendKey(), $item->team_id, $spendDeferrals, $waiting)) {
            $waitingForCredit = $waiting;

            return null;
        }

        $itemsToRelease = $groupItems === [] ? [$item] : $groupItems;
        foreach ($itemsToRelease as $releaseItem) {
            if ($releaseItem->translation_key_id !== null) {
                $this->translationDispatchLockService->release((int) $releaseItem->translation_key_id, $item->batch->target_language ?? '');
            }
        }

        return $reservation;
    }

    /**
     * @param  list<AiTranslationBatchItem>  $items
     */
    private function deferForCredit(AiTranslationBatch $batch, array $items, int $spendDeferrals, bool $waiting = true): void
    {
        $this->requeue($batch, $items, $waiting ? $spendDeferrals : $spendDeferrals + 1, deferred: true, waitingForHolds: $waiting);
    }

    /**
     * Sends the items' keys again as a new batch job that resolves their credentials
     * afresh. It takes over their dispatch reservations and keeps the AI job's start
     * and the target versions it began with, so an edit made while waiting wins.
     *
     * @param  list<AiTranslationBatchItem>  $items
     */
    private function requeue(AiTranslationBatch $batch, array $items, int $spendDeferrals = 0, int $delaySeconds = 0, bool $deferred = false, AiProcessingMode $mode = AiProcessingMode::Batch, bool $waitingForHolds = true): void
    {
        foreach ([false, true] as $forceRetranslate) {
            $translationKeys = [];
            $targetVersions = [];
            foreach ($items as $item) {
                if ($item->translationKey !== null && (bool) $item->force_retranslate === $forceRetranslate) {
                    $translationKeys[] = $item->translationKey;
                    $targetVersions[$item->translationKey->id] = $item->target_version;
                }
            }

            if ($translationKeys === []) {
                continue;
            }

            $job = new BatchTranslateTranslationKeysJob(
                translationKeyIds: array_map(static fn (TranslationKey $key): int => $key->id, $translationKeys),
                targetLanguage: $batch->target_language,
                defaultLanguage: $batch->source_language,
                processingMode: $mode,
                spendDeferrals: $spendDeferrals,
                spendKeyPrefix: $batch->logical_job_id,
                targetVersions: $targetVersions,
                forceRetranslate: $forceRetranslate,
            );
            $projectIds = BatchTranslateTranslationKeysJob::projectIdsFor(collect($translationKeys));

            $deferred ? $job->dispatchDeferred($projectIds, waitingForHolds: $waitingForHolds) : $job->delay(now()->addSeconds($delaySeconds))->dispatchContinuation($projectIds);
        }
    }

    /**
     * The fallback takes over the keys' dispatch reservations, so no other trigger
     * sends them again while the standard requests run.
     *
     * @param  list<TranslationKey>  $translationKeys
     * @param  array<int, int>  $targetVersions
     */
    private function fallBackToStandardRequests(AiTranslationBatch $batch, array $translationKeys, array $targetVersions, bool $forceRetranslate = false): void
    {
        if ($translationKeys === []) {
            return;
        }

        (new BatchTranslateTranslationKeysJob(
            translationKeyIds: array_map(static fn (TranslationKey $key): int => $key->id, $translationKeys),
            targetLanguage: $batch->target_language,
            defaultLanguage: $batch->source_language,
            processingMode: AiProcessingMode::Standard,
            spendKeyPrefix: 'fallback:'.$batch->id,
            targetVersions: $targetVersions,
            forceRetranslate: $forceRetranslate,
            allowMicroBatching: false,
        ))->dispatchContinuation(BatchTranslateTranslationKeysJob::projectIdsFor(collect($translationKeys)));
    }

    private function markActive(AiTranslationBatch $batch): void
    {
        foreach ($this->projectIds($batch) as $projectId) {
            $this->activeTranslationTracker->start($projectId, $batch->target_language, $this->trackingId($batch));
        }
    }

    private function finishActive(AiTranslationBatch $batch): void
    {
        foreach ($this->projectIds($batch) as $projectId) {
            $this->activeTranslationTracker->finish($projectId, $batch->target_language, $this->trackingId($batch));
        }
    }

    /**
     * @return list<int>
     */
    private function projectIds(AiTranslationBatch $batch): array
    {
        /** @var list<int> */
        return $batch->items()->whereNotNull('project_id')->distinct()->pluck('project_id')->all();
    }

    private function trackingId(AiTranslationBatch $batch): string
    {
        return 'ai-translation-batch:'.$batch->id;
    }

    private function reconcileAfterSeconds(): int
    {
        return max(1, (int) config('ai_translation.batch.reconcile_after_seconds', 300));
    }

    private function pollIntervalSeconds(): int
    {
        return max(1, (int) config('ai_translation.batch.poll_interval_seconds', 60));
    }
}
