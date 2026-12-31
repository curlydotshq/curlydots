<?php

namespace App\Modules\Billing\Services;

use App\Models\Team;
use App\Models\User;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\Billing\Enums\CreditTransactionType;
use App\Modules\Billing\Models\BillingContractDeclaration;
use App\Modules\Billing\Models\BillingDispute;
use App\Modules\Billing\Models\CreditHold;
use App\Modules\Billing\Models\CreditTransaction;
use App\Modules\Translations\Jobs\ResumeTeamTranslationsJob;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A team's AI credit in US dollars: credit transactions minus AI usage charged on the
 * platform's key (see UsageCharges).
 *
 * A top-up backs credit only for the part of its payment we still hold. Three
 * amounts of a payment back none:
 *  - confirmed refunds: the larger of Stripe's cumulative refunded amount and the
 *    refunds of our declarations Stripe reported as succeeded plus what had been
 *    refunded elsewhere when they were decided, booked as refund transactions;
 *  - reserved refunds: refunds our declarations decided but Stripe has not paid
 *    (in flight, or owed after a failure), less money that went back another way
 *    since (refunds made outside our declarations, open or lost disputes), so
 *    support paying an owed refund in the dashboard removes nothing twice;
 *  - disputed amounts, while the dispute is open and after it is lost.
 */
class CreditLedger
{
    public function __construct(
        private UsageCharges $charges,
        private StarterCreditClaims $starterClaims,
    ) {}

    /**
     * Usage draws on free credit first. Free credit left at its expiry lapses; usage
     * beyond the free credit draws on purchased credit. Teams have one free grant
     * today (the starter credit), so all free grants are treated as one pool with
     * the earliest expiry.
     */
    public function balance(Team $team): CreditBalance
    {
        $free = $team->creditTransactions()->where('type', CreditTransactionType::StarterGrant)
            ->toBase()
            ->selectRaw('COALESCE(SUM(amount_usd_micros), 0) as amount, MIN(expires_at) as expires_at')
            ->first();
        $freeGranted = (int) ($free->amount ?? 0);
        $freeExpiresAt = isset($free->expires_at) ? Carbon::parse($free->expires_at) : null;
        $freeExpired = $freeExpiresAt !== null && $freeExpiresAt->lte(now());

        $purchased = array_sum($this->netCreditByPurchase($team));

        $billed = $this->chargedUsdMicros($team);
        $billedWhileFreeLasted = $freeExpired ? $this->chargedUsdMicros($team, $freeExpiresAt) : $billed;
        $freeUsed = min($freeGranted, $billedWhileFreeLasted);

        return new CreditBalance(
            freeUsdMicros: $freeExpired ? 0 : $freeGranted - $freeUsed,
            freeExpiresAt: $freeGranted > 0 ? $freeExpiresAt : null,
            purchasedUsdMicros: $purchased - ($billed - $freeUsed),
        );
    }

    /**
     * A request uses the credit reserved at submission, even if the provider
     * returns the result after the starter credit expires.
     */
    public function chargedUsdMicros(Team $team, ?Carbon $before = null): int
    {
        return (int) AiUsageRecord::query()
            ->where('team_id', $team->id)
            ->when($before !== null, fn ($query) => $query->whereRaw(
                'COALESCE((SELECT created_at FROM credit_holds WHERE ai_usage_record_id = ai_usage_records.id), ai_usage_records.created_at) < ?',
                [$before],
            ))
            ->toBase()
            ->selectRaw("COALESCE(SUM({$this->charges->chargeSql()}), 0) as charged")
            ->value('charged');
    }

    public function balanceUsdMicros(Team $team): int
    {
        return $this->balance($team)->totalUsdMicros();
    }

    /**
     * Whether the owner still has to be told that the credit runs out: once each time
     * the balance gets low, so again only after credit was added.
     */
    public function needsLowCreditNotice(Team $team): bool
    {
        $notifiedAt = $team->getAttribute('low_credit_notified_at');

        return $this->balance($team)->isLow() && ($notifiedAt === null || $team->creditTransactions()
            ->whereIn('type', [CreditTransactionType::Purchase, CreditTransactionType::StarterGrant])
            ->where('created_at', '>', $notifiedAt)
            ->exists());
    }

    /**
     * The balance minus the credit held for AI requests that are sent but not billed
     * yet, overdue holds included.
     */
    public function availableUsdMicros(Team $team): int
    {
        return $this->balanceUsdMicros($team) - $this->heldUsdMicros($team);
    }

    public function heldUsdMicros(Team $team): int
    {
        return (int) CreditHold::query()->held()->where('team_id', $team->id)->sum('amount_usd_micros');
    }

    /**
     * Only the original owner can claim, never an admin or another member.
     */
    public function grantStarterCredit(Team $team): bool
    {
        $amount = (int) config('billing.credits.starter_grant_usd_micros');

        if (! config('billing.enabled') || $amount <= 0) {
            return false;
        }

        return DB::transaction(function () use ($team, $amount): bool {
            $owner = $this->originalOwner($team)->lockForUpdate()->first();
            if ($owner === null || ! $owner->hasVerifiedEmail()) {
                return false;
            }

            if ($team->creditTransactions()->where('type', CreditTransactionType::StarterGrant)->exists()
                || ! $this->starterClaims->claim($team, $owner)) {
                return false;
            }

            $team->creditTransactions()->create([
                'type' => CreditTransactionType::StarterGrant,
                'amount_usd_micros' => $amount,
                'expires_at' => now()->addDays((int) config('billing.credits.starter_grant_valid_days')),
            ]);
            ResumeTeamTranslationsJob::dispatch($team->id)->afterCommit();

            return true;
        }, 3);
    }

    /**
     * The team that gets the starter credit once the user confirms their email address.
     */
    public function starterCreditTeam(User $user): ?Team
    {
        return $user->teams()->wherePivot('role', 'owner')->oldest('teams.id')->first();
    }

    /**
     * Whether confirming their email address, creating their first team, or both still
     * gets the user the starter credit. People who only joined someone else's team are
     * not asked to create their own.
     */
    public function canStillGetStarterCredit(User $user): bool
    {
        if (! config('billing.enabled') || (int) config('billing.credits.starter_grant_usd_micros') <= 0) {
            return false;
        }

        $team = $this->starterCreditTeam($user);
        if ($team === null) {
            return ! $user->teams()->exists() && ! $this->starterClaims->isClaimed(null, $user);
        }

        return ! $user->hasVerifiedEmail()
            && $this->originalOwner($team)->first()?->is($user)
            && ! $team->creditTransactions()->where('type', CreditTransactionType::StarterGrant)->exists()
            && ! $this->starterClaims->isClaimed($team, $user);
    }

    /** @return BelongsToMany<User, Team> */
    private function originalOwner(Team $team): BelongsToMany
    {
        return $team->users()->wherePivot('role', 'owner')->orderBy('team_user.id');
    }

    /**
     * The credit a top-up of this many US cents adds.
     */
    public function creditForUsdCents(int $usdCents): int
    {
        return $usdCents * 10_000;
    }

    /**
     * The credit of one top-up that is not used yet. Usage of purchased credit draws
     * on the oldest top-up first, so the newest top-ups keep their credit longest.
     */
    public function unusedCreditOf(CreditTransaction $purchase): int
    {
        $netCredit = $this->netCreditByPurchase($purchase->team);
        $used = max(0, array_sum($netCredit) - max(0, $this->balance($purchase->team)->purchasedUsdMicros));

        $creditUpToPurchase = 0;
        foreach ($netCredit as $id => $credit) {
            $creditUpToPurchase += $credit;
            if ($id === $purchase->id) {
                return max(0, min($credit, $creditUpToPurchase - $used));
            }
        }

        return 0;
    }

    /**
     * What is left of one top-up: the credit it still backs and the cents of its
     * payment that are refunded, reserved for a refund or disputed.
     *
     * @return array{net_credit: int, removed_cents: int}
     */
    public function positionOf(CreditTransaction $purchase): array
    {
        $position = $this->positions(collect([$purchase]))[$purchase->id];

        return ['net_credit' => $purchase->amount_usd_micros - $position['removed_credit'], 'removed_cents' => $position['removed_cents']];
    }

    /**
     * Net credit of each of the team's top-ups, oldest first.
     *
     * @return array<int, int> By purchase transaction ID.
     */
    private function netCreditByPurchase(Team $team): array
    {
        $purchases = $team->creditTransactions()->where('type', CreditTransactionType::Purchase)->orderBy('id')->get();
        $positions = $this->positions($purchases);

        return $purchases->mapWithKeys(fn (CreditTransaction $purchase): array => [
            $purchase->id => $purchase->amount_usd_micros - $positions[$purchase->id]['removed_credit'],
        ])->all();
    }

    /**
     * @param  Collection<int, CreditTransaction>  $purchases
     * @return array<int, array{removed_cents: int, removed_credit: int}>
     */
    private function positions(Collection $purchases): array
    {
        /** @var list<string> $intents */
        $intents = $purchases->pluck('stripe_payment_intent_id')->filter()->unique()->values()->all();
        $adjustments = $this->adjustmentsFor($intents);
        $booked = CreditTransaction::query()
            ->where('type', CreditTransactionType::Refund)
            ->whereIn('stripe_payment_intent_id', $intents)
            ->toBase()
            ->groupBy('stripe_payment_intent_id')
            ->selectRaw('stripe_payment_intent_id as intent, COALESCE(SUM(paid_cents), 0) as cents, COALESCE(SUM(amount_usd_micros), 0) as credit')
            ->get()
            ->keyBy('intent');

        $positions = [];
        foreach ($purchases as $purchase) {
            $intent = $purchase->stripe_payment_intent_id;
            $paid = $intent === null ? 0 : ($adjustments[$intent]['charged'] ?: (int) $purchase->paid_cents);
            if ($intent === null || $paid <= 0) {
                $positions[$purchase->id] = ['removed_cents' => 0, 'removed_credit' => 0];

                continue;
            }

            $bookedCents = (int) ($booked[$intent]->cents ?? 0);
            $bookedCredit = -(int) ($booked[$intent]->credit ?? 0);
            $adjustment = $adjustments[$intent];
            $removedCents = min($paid, max($bookedCents, $adjustment['confirmed'] + $adjustment['disputed'] + $adjustment['reserved']));
            $positions[$purchase->id] = [
                'removed_cents' => $removedCents,
                'removed_credit' => min($purchase->amount_usd_micros, max($bookedCredit, (int) round($purchase->amount_usd_micros * $removedCents / $paid))),
            ];
        }

        return $positions;
    }

    /**
     * @param  list<string>  $intents
     * @return array<string, array{charged: int, confirmed: int, reserved: int, disputed: int}> Cents by payment intent; charged is 0 until Stripe reported it.
     */
    private function adjustmentsFor(array $intents): array
    {
        if ($intents === []) {
            return [];
        }

        $totals = DB::table('credit_refund_totals')->whereIn('payment_intent', $intents)->get()->keyBy('payment_intent');
        $declarations = BillingContractDeclaration::query()
            ->whereIn('refund_payment_intent_id', $intents)
            ->where('refund_due_cents', '>', 0)
            ->toBase()
            ->groupBy('refund_payment_intent_id')
            ->selectRaw('refund_payment_intent_id as intent, COALESCE(SUM(refunded_cents), 0) as paid, COALESCE(SUM(CASE WHEN refunded_cents IS NULL THEN refund_due_cents ELSE 0 END), 0) as unpaid, COALESCE(MAX(refunded_elsewhere_cents), 0) as elsewhere')
            ->get()
            ->keyBy('intent');
        $disputed = BillingDispute::query()->holdingFunds()->whereIn('payment_intent', $intents)
            ->toBase()->groupBy('payment_intent')->selectRaw('payment_intent, SUM(amount_cents) as cents')->pluck('cents', 'payment_intent');

        $adjustments = [];
        foreach ($intents as $intent) {
            $stripe = (int) ($totals[$intent]->refunded_cents ?? 0);
            $ours = (int) ($declarations[$intent]->paid ?? 0);
            $elsewhereBefore = (int) ($declarations[$intent]->elsewhere ?? 0);
            $dispute = (int) ($disputed[$intent] ?? 0);
            $wentBackOtherwise = max(0, $stripe - $ours - $elsewhereBefore) + $dispute;
            $adjustments[$intent] = [
                'charged' => (int) ($totals[$intent]->charged_cents ?? 0),
                'confirmed' => max($stripe, $ours > 0 ? $ours + $elsewhereBefore : 0),
                'reserved' => max(0, (int) ($declarations[$intent]->unpaid ?? 0) - $wentBackOtherwise),
                'disputed' => $dispute,
            ];
        }

        return $adjustments;
    }

    /**
     * Records a paid top-up once per Stripe Checkout Session, however often it is reported.
     */
    public function recordPurchase(
        Team $team,
        string $checkoutSessionId,
        ?string $paymentIntentId,
        int $paidCents,
        string $paidCurrency,
        int $amountUsdMicros,
    ): CreditTransaction {
        return DB::transaction(function () use ($team, $checkoutSessionId, $paymentIntentId, $paidCents, $paidCurrency, $amountUsdMicros): CreditTransaction {
            $refund = $paymentIntentId === null ? null : $this->lockRefundTotal($paymentIntentId);
            $purchase = CreditTransaction::query()->createOrFirst(
                ['stripe_checkout_session_id' => $checkoutSessionId],
                [
                    'team_id' => $team->id,
                    'type' => CreditTransactionType::Purchase,
                    'amount_usd_micros' => $amountUsdMicros,
                    'paid_cents' => $paidCents,
                    'paid_currency' => $paidCurrency,
                    'stripe_payment_intent_id' => $paymentIntentId,
                ],
            );
            if ($paymentIntentId !== null && $refund->refunded_cents > 0) {
                $this->bookConfirmedRefunds($paymentIntentId);
            }

            return $purchase;
        });
    }

    /** Stripe may deliver charge.refunded before the checkout event. Both lock the same row. */
    private function lockRefundTotal(string $paymentIntentId): \stdClass
    {
        DB::table('credit_refund_totals')->upsert(['payment_intent' => $paymentIntentId], ['payment_intent'], ['payment_intent']);

        return DB::table('credit_refund_totals')->where('payment_intent', $paymentIntentId)->lockForUpdate()->firstOrFail();
    }

    /**
     * Records the cumulative amount Stripe reports refunded for a payment
     * (charge.refunded), whoever issued the refunds, and books what it confirms.
     * Repeated or reordered reports book each refunded cent once.
     */
    public function recordRefund(string $paymentIntentId, int $chargedAmount, int $refundedAmount): void
    {
        if ($chargedAmount <= 0) {
            return;
        }

        DB::transaction(function () use ($paymentIntentId, $chargedAmount, $refundedAmount): void {
            $total = $this->lockRefundTotal($paymentIntentId);
            $refundedAmount = min($refundedAmount, $chargedAmount);
            if ($refundedAmount > $total->refunded_cents) {
                DB::table('credit_refund_totals')->where('payment_intent', $paymentIntentId)->update([
                    'charged_cents' => $chargedAmount, 'refunded_cents' => $refundedAmount,
                ]);
            }
            $this->bookConfirmedRefunds($paymentIntentId);
        });
    }

    /**
     * Books a refund of one of our declarations once Stripe reported it succeeded.
     */
    public function recordDeclarationRefund(string $paymentIntentId): void
    {
        DB::transaction(function () use ($paymentIntentId): void {
            $this->lockRefundTotal($paymentIntentId);
            $this->bookConfirmedRefunds($paymentIntentId);
        });
    }

    /**
     * Cents of a payment Stripe confirmed refunded outside our declarations so far.
     */
    public function refundedElsewhereCents(string $paymentIntentId): int
    {
        $stripe = (int) DB::table('credit_refund_totals')->where('payment_intent', $paymentIntentId)->value('refunded_cents');
        $ours = (int) BillingContractDeclaration::query()->where('refund_payment_intent_id', $paymentIntentId)->sum('refunded_cents');

        return max(0, $stripe - $ours);
    }

    /**
     * Books refund transactions up to the confirmed refunded amount: the larger of
     * Stripe's cumulative total and our succeeded refunds plus what was refunded
     * elsewhere before them, which Stripe's total includes once it reports them. Refund rows keep the refunded cents in
     * paid_cents. Runs under the payment's refund total lock.
     */
    private function bookConfirmedRefunds(string $paymentIntentId): void
    {
        $purchase = CreditTransaction::query()
            ->where('type', CreditTransactionType::Purchase)
            ->where('stripe_payment_intent_id', $paymentIntentId)
            ->lockForUpdate()
            ->first();

        if ($purchase === null || (int) $purchase->paid_cents <= 0) {
            return;
        }

        $adjustment = $this->adjustmentsFor([$paymentIntentId])[$paymentIntentId];
        $paid = $adjustment['charged'] ?: (int) $purchase->paid_cents;
        $confirmed = min($paid, $adjustment['confirmed']);

        $booked = CreditTransaction::query()
            ->where('type', CreditTransactionType::Refund)
            ->where('stripe_payment_intent_id', $paymentIntentId)
            ->lockForUpdate()
            ->get(['paid_cents', 'amount_usd_micros']);
        $alreadyRefundedCents = (int) $booked->sum('paid_cents');
        $alreadyRemoved = -(int) $booked->sum('amount_usd_micros');

        if ($confirmed > $alreadyRefundedCents) {
            CreditTransaction::query()->create([
                'team_id' => $purchase->team_id,
                'type' => CreditTransactionType::Refund,
                'amount_usd_micros' => -max(0, (int) round($purchase->amount_usd_micros * $confirmed / $paid) - $alreadyRemoved),
                'paid_cents' => $confirmed - $alreadyRefundedCents,
                'paid_currency' => $purchase->paid_currency,
                'stripe_payment_intent_id' => $paymentIntentId,
            ]);
        }
    }
}
