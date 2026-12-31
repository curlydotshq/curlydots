<?php

namespace App\Modules\Billing\Services;

use App\Models\Team;
use App\Modules\AiUsage\Contracts\AiSpendGate;
use App\Modules\AiUsage\Data\AiSpendRequest;
use App\Modules\AiUsage\Data\AiTokenUsage;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Enums\AiSpendReservation;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\AiUsage\Services\AiPriceList;
use App\Modules\Billing\Enums\ContractKind;
use App\Modules\Billing\Enums\CreditHoldStatus;
use App\Modules\Billing\Jobs\SendLowCreditNotice;
use App\Modules\Billing\Models\BillingContract;
use App\Modules\Billing\Models\CreditHold;
use Illuminate\Support\Facades\DB;

/**
 * Lets AI work on the platform's key start while the team has credit and no failed plan
 * payment. Each request holds its expected cost before it is sent and is charged its
 * exact cost afterwards. That can be more than was held, so requests already sent can
 * take the balance below zero; the next top-up makes up for it. The check and the hold happen under a lock on
 * the team row, so parallel jobs see each other's holds. Requests on a team's own key
 * are never held. Translations already published stay served either way.
 */
class CreditBalanceSpendGate implements AiSpendGate
{
    public function __construct(
        private CreditLedger $ledger,
        private TeamBilling $billing,
        private AiPriceList $prices,
    ) {}

    public function canSpend(Team $team): bool
    {
        return ! HostedSpend::paused() && $this->ledger->balanceUsdMicros($team) > 0 && ! $this->billing->hasFailedPayment($team);
    }

    /**
     * Whether the team has spendable credit not tied up in open holds (and no refund
     * currently blocking new holds). Used before waking deferred translation jobs so
     * they do not re-defer immediately while credit is still exhausted or fully held.
     */
    public function hasAvailableCredit(Team $team, bool $requireNoHolds = false): bool
    {
        if (! $this->canSpend($team)) {
            return false;
        }

        if (BillingContract::query()->where('team_id', $team->id)->where('kind', ContractKind::Credit)->whereNotNull('processing_declaration_id')->exists()) {
            return false;
        }

        $held = $this->ledger->heldUsdMicros($team);

        if ($requireNoHolds && $held > 0) {
            return false;
        }

        return $this->ledger->balanceUsdMicros($team) - $held > 0;
    }

    /**
     * The hold is what the request is expected to cost at most: every input token at the
     * uncached input price and the estimated output, plus the usage markup. When less
     * credit is left, a standard translation holds all of it, alone: that keeps
     * a balance below zero to one request's cost. A batch item may not, because a batch can take
     * over an hour and would keep the team's other texts waiting, nor may a glossary
     * request, which would leave nothing for the texts it helps with. A model without a
     * price holds nothing and is refused. A released key is held again on its existing
     * row.
     */
    public function reserve(AiSpendRequest $request): AiSpendReservation
    {
        if ($request->credentialSource !== AiCredentialSource::Platform) {
            return AiSpendReservation::Held;
        }

        return DB::transaction(function () use ($request): AiSpendReservation {
            $enabled = HostedSpend::lockProvider($request->provider);
            $team = Team::query()->whereKey($request->teamId)->lockForUpdate()->first();
            $existing = CreditHold::query()->where('key', $request->key)->lockForUpdate()->first();

            if ($existing !== null && $existing->team_id !== $request->teamId) {
                return AiSpendReservation::Refused;
            }
            if (in_array($existing?->status, [CreditHoldStatus::Settled, CreditHoldStatus::ProviderOnly], true)) {
                return AiSpendReservation::AlreadySettled;
            }
            if (! $enabled || $team === null || $this->billing->hasFailedPayment($team)) {
                return AiSpendReservation::Refused;
            }
            $maximum = $this->maxCostUsdMicros($request);
            if ($existing?->status === CreditHoldStatus::Held) {
                if ($existing->provider !== $request->provider || $maximum === null || $maximum !== $existing->max_cost_usd_micros) {
                    return AiSpendReservation::Refused;
                }
                if ($existing->expires_at->lt($request->expiresAt)) {
                    $existing->update(['expires_at' => $request->expiresAt]);
                }

                return AiSpendReservation::Held;
            }
            if (BillingContract::query()->where('team_id', $team->id)->where('kind', ContractKind::Credit)->whereNotNull('processing_declaration_id')->exists()) {
                return AiSpendReservation::Refused;
            }

            if ($maximum === null || $maximum > HostedSpend::remainingUsdMicros($request->provider, $request)) {
                return AiSpendReservation::Refused;
            }
            $amount = $this->withMarkup($maximum);
            $balance = $this->ledger->balanceUsdMicros($team);
            if ($balance <= 0) {
                return AiSpendReservation::Refused;
            }
            $held = $this->ledger->heldUsdMicros($team);
            if ($balance - $held < $amount) {
                if ($held > 0) {
                    return AiSpendReservation::Waiting;
                }
                if (! str_starts_with($request->key, 'standard:')) {
                    return str_starts_with($request->key, 'batch-item:') ? AiSpendReservation::StandardOnly : AiSpendReservation::Refused;
                }
                $amount = $balance;
            }

            $hold = $existing ?? new CreditHold(['team_id' => $team->id, 'key' => $request->key]);
            $hold->setCreatedAt(now());
            $hold->fill([
                'amount_usd_micros' => $amount,
                'provider' => $request->provider,
                'max_cost_usd_micros' => $maximum,
                'status' => CreditHoldStatus::Held,
                'expires_at' => $request->expiresAt,
            ])->save();

            return AiSpendReservation::Held;
        });
    }

    /**
     * Charges exactly what the usage record is billed, which is nothing for a failed
     * request, also when it is more than the hold. A hold that lapsed is still settled.
     * Tells the owner when the charge leaves little credit.
     */
    public function settle(string $key, AiUsageRecord $record): void
    {
        $settled = DB::transaction(function () use ($key, $record): bool {
            $hold = CreditHold::query()->where('key', $key)->where('status', CreditHoldStatus::Held)->lockForUpdate()->first();

            if ($hold === null || $hold->team_id !== $record->team_id) {
                return false;
            }

            $hold->forceFill([
                'status' => CreditHoldStatus::Settled,
                'ai_usage_record_id' => $record->id,
                'charged_usd_micros' => $record->billed_usd_micros,
            ])->save();

            return true;
        });

        $team = $settled ? Team::query()->find($record->team_id) : null;
        if ($team !== null && $this->ledger->needsLowCreditNotice($team)) {
            SendLowCreditNotice::dispatch($team->id)->afterCommit();
        }
    }

    public function release(string $key): void
    {
        CreditHold::query()->where('key', $key)->where('status', CreditHoldStatus::Held)->update(['status' => CreditHoldStatus::Released, 'updated_at' => now()]);
    }

    private function withMarkup(int $costUsdMicros): int
    {
        return (int) round($costUsdMicros * (100 + (int) config('ai_usage.markup_percent')) / 100);
    }

    private function maxCostUsdMicros(AiSpendRequest $request): ?int
    {
        return $this->prices->listPriceUsdMicros(
            $request->provider,
            $request->model,
            new AiTokenUsage(inputTokens: max(0, $request->maxInputTokens), outputTokens: max(0, $request->estimatedOutputTokens)),
            now(),
        );

    }
}
