<?php

namespace App\Modules\Teams\Services;

use App\Models\Team;
use App\Modules\Billing\Enums\ContractDeclarationOutcome;
use App\Modules\Billing\Enums\CreditTransactionType;
use App\Modules\Billing\Enums\CreditHoldStatus;
use App\Modules\Billing\Exceptions\BillingProviderException;
use App\Modules\Billing\Models\BillingContract;
use App\Modules\Billing\Models\BillingContractDeclaration;
use App\Modules\Billing\Models\BillingDispute;
use App\Modules\Billing\Models\BillingInvoicePayment;
use App\Modules\Billing\Models\CreditHold;
use App\Modules\Billing\Models\CreditTransaction;
use App\Modules\Billing\Services\CreditLedger;
use App\Modules\Billing\Services\StripeBillingClient;
use App\Modules\Billing\Services\TeamBilling;
use App\Modules\Teams\Enums\TeamDeletionBlocker;

/**
 * Decides whether a team can be deleted without orphaning a secret in the key vault or
 * money at Stripe. The database checks run again inside the deletion's transaction;
 * those at Stripe run before it, because no transaction may wait for Stripe.
 */
class TeamDeletionGuard
{
    /**
     * A declaration in one of these still needs the team's subscription or credit rows.
     */
    private const UNSETTLED_DECLARATIONS = [
        ContractDeclarationOutcome::AwaitingVerification,
        ContractDeclarationOutcome::Pending,
        ContractDeclarationOutcome::RefundPending,
        ContractDeclarationOutcome::ProcessingFailed,
    ];

    public function __construct(
        private readonly TeamBilling $billing,
        private readonly CreditLedger $ledger,
        private readonly StripeBillingClient $stripe,
    ) {}

    /**
     * Everything that blocks the deletion. Stripe is only asked once nothing else does.
     *
     * @return list<TeamDeletionBlocker>
     */
    public function blockers(Team $team): array
    {
        $blockers = $this->localBlockers($team);
        if ($blockers !== [] || ! $this->billing->enabled()) {
            return $blockers;
        }

        try {
            return match (true) {
                $this->stripe->hasUnendedSubscription($team) => [TeamDeletionBlocker::Subscription],
                $this->stripe->hasUnsettledCheckout($team) => [TeamDeletionBlocker::PendingCheckout],
                default => [],
            };
        } catch (BillingProviderException $exception) {
            report($exception);

            return [TeamDeletionBlocker::BillingUnavailable];
        }
    }

    /**
     * What our own database knows, cheap enough to check while the team is locked.
     *
     * @return list<TeamDeletionBlocker>
     */
    public function localBlockers(Team $team): array
    {
        $checks = [[TeamDeletionBlocker::VaultKey, $this->hasVaultKey(...)]];

        if ($this->billing->enabled()) {
            $checks = [
                ...$checks,
                [TeamDeletionBlocker::AiWorkRunning, $this->hasUnsettledHolds(...)],
                [TeamDeletionBlocker::Subscription, $this->hasUnendedSubscription(...)],
                [TeamDeletionBlocker::PendingDeclaration, $this->hasUnsettledDeclaration(...)],
                [TeamDeletionBlocker::OpenDispute, $this->hasOpenDispute(...)],
                [TeamDeletionBlocker::UnusedCredit, $this->hasUnusedPurchasedCredit(...)],
            ];
        }

        $blockers = [];
        foreach ($checks as [$blocker, $applies]) {
            if ($applies($team)) {
                $blockers[] = $blocker;
            }
        }

        return $blockers;
    }

    /**
     * The vault worker needs the team to remove a key from the vault, so a key stored
     * there, or a change that is not confirmed yet, would be orphaned.
     */
    private function hasVaultKey(Team $team): bool
    {
        return $team->aiProviderKey()->whereNull('encrypted_key')->exists()
            || $team->getConnection()->table('team_vault_operations')
                ->where('team_id', $team->id)
                ->whereNotNull('encrypted_request')
                ->exists();
    }

    private function hasUnsettledHolds(Team $team): bool
    {
        return CreditHold::query()
            ->where('team_id', $team->id)
            ->whereIn('status', [CreditHoldStatus::Held, CreditHoldStatus::ProviderOnly])
            ->exists();
    }

    private function hasUnendedSubscription(Team $team): bool
    {
        return $team->subscriptions()
            ->whereNotIn('stripe_status', TeamBilling::ENDED_STATUSES)
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->exists();
    }

    private function hasUnsettledDeclaration(Team $team): bool
    {
        $contracts = BillingContract::query()->where('team_id', $team->id);

        return (clone $contracts)->whereNotNull('processing_declaration_id')->exists()
            || BillingContractDeclaration::query()
                ->whereIn('billing_contract_id', $contracts->select('id'))
                ->whereIn('outcome', self::UNSETTLED_DECLARATIONS)
                ->exists();
    }

    private function hasOpenDispute(Team $team): bool
    {
        $contracts = BillingContract::query()->where('team_id', $team->id);
        $subscriptions = (clone $contracts)->whereNotNull('stripe_subscription_id')->select('stripe_subscription_id');

        return BillingDispute::query()
            ->holdingFunds()
            ->where('status', '!=', 'lost')
            ->where(fn ($query) => $query
                ->whereIn('payment_intent', (clone $contracts)->whereNotNull('stripe_payment_intent_id')->select('stripe_payment_intent_id'))
                ->orWhereIn('payment_intent', BillingInvoicePayment::query()->select('payment_intent')->whereIn('stripe_subscription_id', $subscriptions)))
            ->exists();
    }

    /**
     * Credit of a top-up whose contract ended does not count: what it was worth is
     * already refunded, and less than a cent never is, which must not block forever.
     */
    private function hasUnusedPurchasedCredit(Team $team): bool
    {
        if ($this->ledger->balance($team)->purchasedUsdMicros <= 0) {
            return false;
        }

        $purchases = $team->creditTransactions()->where('type', CreditTransactionType::Purchase)->get();
        $contracts = BillingContract::query()
            ->whereIn('stripe_checkout_session_id', $purchases->pluck('stripe_checkout_session_id')->filter())
            ->get()
            ->keyBy('stripe_checkout_session_id');

        return $purchases->contains(fn (CreditTransaction $purchase): bool => ! ($contracts->get($purchase->stripe_checkout_session_id)?->hasEnded() ?? false)
            && $this->ledger->unusedCreditOf($purchase) > 0);
    }
}
