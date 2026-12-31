<?php

namespace App\Modules\Translations\Services;

use App\Enums\ExternalServiceMode;
use App\Models\Team;
use App\Modules\AiCredentials\Services\TeamAiCredentialResolver;
use App\Modules\AiUsage\Contracts\AiSpendGate;
use App\Modules\AiUsage\Contracts\AiSpendKeyLookup;
use App\Modules\AiUsage\Contracts\AiSpendStatus;
use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\AiUsage\Data\AiSpendRequest;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Enums\AiSpendReservation;
use App\Modules\AiUsage\Enums\AiUsageStatus;
use App\Modules\AiUsage\Exceptions\AiCredentialsUnavailableException;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\Billing\Services\CreditBalanceSpendGate;
use App\Modules\Translations\Enums\AiTranslationBatchItemStatus;
use App\Modules\Translations\Enums\AiTranslationBatchStatus;
use App\Modules\Translations\Models\AiTranslationBatchItem;
use Illuminate\Support\Facades\DB;
use Prism\Prism\Schema\ObjectSchema;
use Throwable;

/**
 * Holds what a translation request is expected to cost before it is sent, and ends the
 * hold once its usage is recorded (settle) or when it is never sent (release).
 * Keys: "standard:{job}:{key}", "standard:{job}:group:{first key}:{hash}", "standard:correction:{hash}", "batch-item:{id}", "repair:{uuid}", "qa:{hash}" and "glossary:{id}:{request}". Mock requests
 * (EXTERNAL_SERVICES_MODE=mock) cost nothing and never touch the gate.
 */
class AiSpendReservations implements AiSpendKeyLookup
{
    public function __construct(
        private AiSpendGate $spendGate,
        private AiTranslationRequestFactory $requests,
        private AiSpendStatus $spendStatus,
        private TeamAiCredentialResolver $teamKeys,
        private AiTranslationBlockNotice $blockNotice,
    ) {}

    /**
     * Whether a request with these credentials may start. Only the platform's key
     * spends the team's credit; a team's own key does not ask the spend gate.
     */
    public function mayStart(int $teamId, AiCredentialSource $source): bool
    {
        if ($source !== AiCredentialSource::Platform) {
            return true;
        }

        $team = Team::query()->find($teamId);

        return $team !== null && $this->spendGate->canSpend($team);
    }

    /**
     * Why a new request of the team would be refused right now, or null when it may
     * start: an AiTranslationBlockNotice reason, or the code of what is wrong with
     * the team's own key ("key_rejected", "plan_required"). A failed payment also
     * takes away the right to use the own key, so it is named first.
     */
    public function pausedReason(int $teamId): ?string
    {
        try {
            $source = $this->teamKeys->sourceForTeam($teamId);
        } catch (AiCredentialsUnavailableException $exception) {
            $team = Team::query()->find($teamId);

            return $team !== null && $this->spendStatus->paymentFailed($team)
                ? AiTranslationBlockNotice::PAYMENT_FAILED
                : $exception->errorCode;
        }

        return $this->mayStart($teamId, $source) ? null : $this->blockedReason($teamId);
    }

    public function reserve(string $key, int $teamId, AiProviderCredentials $credentials, string $prompt, int $holdSeconds, ?ObjectSchema $schema = null, ?string $sourceText = null): AiSpendReservation
    {
        if ($this->usesMocks()) {
            return AiSpendReservation::Held;
        }

        return $this->spendGate->reserve(new AiSpendRequest(
            teamId: $teamId,
            key: $key,
            credentialSource: $credentials->source,
            provider: $credentials->provider,
            model: $this->requests->model($credentials),
            maxInputTokens: $this->requests->maxInputTokens($prompt, $schema),
            estimatedOutputTokens: $this->requests->estimatedOutputTokens($sourceText ?? $prompt),
            expiresAt: now()->addSeconds($holdSeconds),
        ));
    }

    /**
     * Ends the hold once the request's usage record is written: a succeeded request
     * is settled and charged, a failed one (billed nothing) is released.
     */
    public function finish(string $key, AiUsageRecord $record): void
    {
        if ($this->usesMocks()) {
            return;
        }

        if ($record->status === AiUsageStatus::Succeeded) {
            $this->spendGate->settle($key, $record);
        } else {
            $this->spendGate->release($key);
        }
    }

    public function release(string $key): void
    {
        if (! $this->usesMocks()) {
            $this->spendGate->release($key);
        }
    }

    /**
     * Resumes deferred translation jobs for teams whose holds were just settled or
     * released, once the enclosing DB transaction commits. Skips teams without
     * deferred jobs, teams that cannot spend, and teams whose remaining holds still
     * cover all credit.
     *
     * @param  list<int>  $teamIds
     */
    public function resumeDeferredForTeams(array $teamIds, bool $onlyWhenNoHoldsRemain = false): void
    {
        if ($this->usesMocks()) {
            return;
        }

        $teamIds = array_values(array_unique(array_filter($teamIds, static fn (int $teamId): bool => $teamId > 0)));
        if ($teamIds === []) {
            return;
        }

        DB::afterCommit(function () use ($teamIds, $onlyWhenNoHoldsRemain): void {
            $deferredJobs = app(DeferredTranslationJobs::class);

            foreach ($teamIds as $teamId) {
                try {
                    if (! $deferredJobs->hasPending($teamId, waitingOnly: true)) {
                        continue;
                    }

                    $team = Team::query()->find($teamId);
                    if ($team === null || ! $this->hasAvailableCredit($team, $onlyWhenNoHoldsRemain)) {
                        continue;
                    }

                    $deferredJobs->runNow($teamId, waitingOnly: true);
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        });
    }

    private function hasAvailableCredit(Team $team, bool $requireNoHolds): bool
    {
        if ($this->spendStatus->isPaused()) {
            return false;
        }

        if ($this->spendGate instanceof CreditBalanceSpendGate) {
            return $this->spendGate->hasAvailableCredit($team, $requireNoHolds);
        }

        if ($requireNoHolds) {
            return false;
        }

        return $this->spendGate->canSpend($team);
    }

    /**
     * Whether to try a request again later in the same job after the gate did not hold
     * credit for it, and what the team is told meanwhile. The key is released first: a
     * retry of a request whose earlier hold is still open is refused while hosted AI is
     * paused, and that hold must not keep blocking credit. A team that may not spend is
     * told why by pausedReason. While its other requests hold the credit ($waiting), the
     * key waits as long as that takes. Any other refusal is a provider's daily limit or
     * a running refund: after the last attempt the team is told that AI is paused.
     */
    public function defersRefused(string $key, int $teamId, int $spendDeferrals, bool $waiting): bool
    {
        $this->release($key);
        $team = Team::query()->find($teamId);

        if ($team === null || ! $this->spendGate->canSpend($team) || $this->spendStatus->isPaused()) {
            return false;
        }

        if ($waiting) {
            $this->blockNotice->block($teamId, AiTranslationBlockNotice::WAITING);

            return true;
        }

        if ($spendDeferrals < (int) config('ai_translation.spend_deferral.max_attempts', 6)) {
            return true;
        }

        $this->blockNotice->block($teamId, AiTranslationBlockNotice::SPEND_PAUSED);

        return false;
    }

    /**
     * Why a team the gate does not let spend (canSpend false) gets no AI: the hosted
     * pause, a failed plan payment, or no credit left.
     */
    private function blockedReason(int $teamId): string
    {
        $team = Team::query()->find($teamId);

        return match (true) {
            $this->spendStatus->isPaused() => AiTranslationBlockNotice::SPEND_PAUSED,
            $team !== null && $this->spendStatus->paymentFailed($team) => AiTranslationBlockNotice::PAYMENT_FAILED,
            default => AiTranslationBlockNotice::INSUFFICIENT_CREDIT,
        };
    }

    /**
     * A batch item is in flight while it waits in a batch the provider may still
     * process, including one whose create request may have reached the provider
     * without its ID being stored (unconfirmed). A standard request never outlives its hold: it is answered or fails
     * within the HTTP timeout, and its record is written before its hold ends.
     */
    public function isInFlight(string $key): bool
    {
        $item = $this->batchItem($key);

        return $item !== null
            && $item->status === AiTranslationBatchItemStatus::Pending
            && in_array($item->batch->status, [AiTranslationBatchStatus::Submitted, AiTranslationBatchStatus::Unconfirmed], true);
    }

    /**
     * Batch items link their usage row. A standard request's row is not linked: a
     * released hold leaves that row to be charged as usage without a hold.
     */
    public function usageRecord(string $key): ?AiUsageRecord
    {
        $recordId = $this->batchItem($key)?->ai_usage_record_id;

        return $recordId === null ? null : AiUsageRecord::query()->find($recordId);
    }

    private function batchItem(string $key): ?AiTranslationBatchItem
    {
        return preg_match('/^batch-item:(\d+)$/', $key, $matches) === 1
            ? AiTranslationBatchItem::query()->find((int) $matches[1])
            : null;
    }

    private function usesMocks(): bool
    {
        return ExternalServiceMode::current()->usesMocks();
    }
}
