<?php

namespace App\Modules\Billing\Services;

use App\Models\Team;
use App\Models\User;
use App\Modules\Billing\Data\BillingCancellationPreviewData;
use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\Enums\CancellationKind;
use App\Modules\Billing\Enums\ContractDeclarationOutcome;
use App\Modules\Billing\Enums\ContractDeclarationType;
use App\Modules\Billing\Enums\ContractKind;
use App\Modules\Billing\Enums\CreditTransactionType;
use App\Modules\Billing\Exceptions\BillingProviderException;
use App\Modules\Billing\Mail\ContractConfirmationMail;
use App\Modules\Billing\Mail\ContractDeclarationReceiptMail;
use App\Modules\Billing\Mail\ContractDeclarationSupportMail;
use App\Modules\Billing\Mail\ContractDeclarationVerificationMail;
use App\Modules\Billing\Models\BillingContract;
use App\Modules\Billing\Models\BillingContractDeclaration;
use App\Modules\Billing\Models\BillingDispute;
use App\Modules\Billing\Models\BillingInvoicePayment;
use App\Modules\Billing\Models\CreditHold;
use App\Modules\Billing\Models\CreditTransaction;
use App\Modules\Translations\Jobs\ResumeTeamTranslationsJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Subscription;
use RuntimeException;
use Throwable;

/**
 * The life of a purchase under German consumer law: the order the buyer confirms
 * in our app (with the early-start consent), its conclusion when Stripe reports
 * the payment (with the confirmation email), and its withdrawal or cancellation
 * (with an immediate receipt and the refund the law or our terms give).
 */
class BillingContracts
{
    /**
     * Refund statuses Stripe never changes again.
     */
    private const FINAL_REFUND_STATUSES = ['succeeded', 'failed', 'canceled'];

    public function __construct(
        private StripeBillingClient $stripe,
        private CreditLedger $ledger,
        private TeamBilling $billing,
        private TermsVersions $terms,
    ) {}

    /**
     * Builds the order the buyer confirmed, before they pay at Stripe, in the
     * language of the order review, which the confirmation email uses too, with
     * the terms version they accepted and its text's hash in that language.
     */
    public function order(
        Team $team,
        User $buyer,
        ContractKind $kind,
        ?BillingInterval $interval,
        int $priceCents,
        ?string $companyName,
        ?string $vatId,
        bool $earlyStartConsent,
        string $locale = 'en',
        string $currency = LocalPrices::BASE_CURRENCY,
        ?int $creditUsdCents = null,
    ): BillingContract {
        $termsVersion = $this->terms->current();

        return new BillingContract([
            'team_id' => $team->id,
            'buyer_user_id' => $buyer->id,
            'buyer_email' => $buyer->email,
            'locale' => $locale,
            'kind' => $kind,
            'billing_interval' => $interval,
            'price_cents' => $priceCents,
            'currency' => $currency,
            'credit_usd_cents' => $creditUsdCents,
            'is_business' => $companyName !== null || $vatId !== null,
            'company_name' => $companyName,
            'vat_id' => $vatId,
            'early_start_consented_at' => $earlyStartConsent ? now() : null,
            'terms_version' => $termsVersion,
            'terms_sha256' => $this->terms->sha256($termsVersion, $locale),
        ]);
    }

    /**
     * Concludes the contract a completed Stripe Checkout Session paid for, once,
     * however often Stripe reports it, and books bought credit: the dollar
     * amount ordered, with the total paid including VAT kept for refunds.
     * Every report of a credit payment starts the team's missing translations, so
     * a redelivery makes up for one that failed after the commit.
     * The confirmation email is sent after the commit and marked only once it went
     * out: if sending fails, the webhook fails and Stripe's redelivery sends it.
     *
     * @param  array<string, mixed>  $session  A Stripe Checkout Session.
     */
    public function completeCheckout(array $session): void
    {
        $number = $session['metadata']['contract'] ?? null;
        if (! is_string($number) || ($session['payment_status'] ?? null) !== 'paid') {
            return;
        }

        $contract = DB::transaction(function () use ($number, $session): ?BillingContract {
            $contract = BillingContract::query()->where('number', $number)->lockForUpdate()->first();

            if ($contract === null || $contract->team === null || ! $contract->team->hasStripeId()
                || $contract->stripe_checkout_session_id === null || $contract->stripe_checkout_session_id !== ($session['id'] ?? null)
                || $contract->team->stripe_id !== ($session['customer'] ?? null)) {
                return null;
            }

            $credit = $contract->kind === ContractKind::Credit;
            $reference = $session[$credit ? 'payment_intent' : 'subscription'] ?? null;
            if (($session['mode'] ?? null) !== ($credit ? 'payment' : 'subscription')
                || ! is_string($reference) || ! str_starts_with($reference, $credit ? 'pi_' : 'sub_')) {
                return null;
            }

            $net = $this->paidNetCents($contract, $session);
            if ($net === 0) {
                return null;
            }

            if ($contract->concluded_at !== null) {
                return $contract;
            }

            $contract->forceFill([
                'concluded_at' => now(),
                'stripe_subscription_id' => $credit ? null : $reference,
                'stripe_payment_intent_id' => $credit ? $reference : null,
            ])->save();

            if ($credit) {
                $this->ledger->recordPurchase(
                    $contract->team,
                    $contract->stripe_checkout_session_id,
                    $reference,
                    $session['amount_total'],
                    $contract->currency,
                    $this->ledger->creditForUsdCents(intdiv($net * (int) $contract->credit_usd_cents, $contract->price_cents)),
                );
            }

            return $contract;
        });

        if ($contract?->kind === ContractKind::Credit) {
            ResumeTeamTranslationsJob::dispatch($contract->team_id);
        }

        if ($contract !== null && $contract->confirmation_sent_at === null) {
            Mail::to($contract->buyer_email)->send(new ContractConfirmationMail($contract, $session['amount_total'], $session['total_details']['amount_tax'], $session['presentment_details'] ?? null));
            $contract->forceFill(['confirmation_sent_at' => now()])->save();
        }
    }

    /**
     * Stripe's subtotal precedes discounts and VAT. Neither checkout has shipping charges.
     *
     * @param  array<string, mixed>  $session
     */
    private function paidNetCents(BillingContract $contract, array $session): int
    {
        $total = $session['amount_total'] ?? null;
        $subtotal = $session['amount_subtotal'] ?? null;
        $tax = $session['total_details']['amount_tax'] ?? null;
        $discount = $session['total_details']['amount_discount'] ?? 0;
        if (! is_int($total) || ! is_int($subtotal) || ! is_int($tax) || ! is_int($discount)
            || $tax < 0 || $total <= $tax || $discount < 0 || ($session['currency'] ?? null) !== $contract->currency) {
            report(new BillingProviderException("Invalid checkout totals or currency for contract {$contract->number}.", null));

            return 0;
        }

        $net = $total - $tax;
        if ($net !== $subtotal - $discount || ($contract->kind === ContractKind::Plan && $net !== $contract->price_cents)) {
            report(new BillingProviderException("Inconsistent checkout totals for contract {$contract->number}.", null));

            return 0;
        }

        if ($net !== $contract->price_cents) {
            report(new BillingProviderException("Checkout for contract {$contract->number} paid {$net} cents instead of {$contract->price_cents}.", null));
        }

        return min($net, $contract->price_cents);
    }

    /**
     * The plan contract behind the team's running subscription.
     */
    public function planContract(Team $team): ?BillingContract
    {
        $subscription = $this->billing->subscription($team);

        if ($subscription === null) {
            return null;
        }

        return BillingContract::query()
            ->where('team_id', $team->id)
            ->where('kind', ContractKind::Plan)
            ->where('stripe_subscription_id', $subscription->stripe_id)
            ->first();
    }

    /**
     * A withdrawal or cancellation sent through the public form or the billing
     * settings. It is stored first, with the time it arrived, which is when it
     * takes legal effect, so it is never lost; one email with a receipt goes out
     * at once.
     *
     * The public form proves nothing about who sent it, so it changes nothing at
     * Stripe by itself. When it means exactly one contract (by its number and the
     * buyer's or owner's email, or, without a number or with an unknown one, by
     * that email and the buyer's or owner's name), the email holds a link to
     * confirm it. Anything else and an extraordinary cancellation go to support,
     * and the email says so; so does a chosen end date after the earliest possible
     * end, once it is confirmed. Only the email says whether a contract was found,
     * never the form. $authorizedBy marks a declaration whose
     * sender is already verified, such as the team owner signed in to the billing
     * settings; it is carried out at once.
     */
    public function declare(
        ContractDeclarationType $type,
        ?string $contractNumber,
        string $name,
        string $email,
        ?string $ipAddress,
        string $locale = 'en',
        CancellationKind $cancellationKind = CancellationKind::Ordinary,
        ?string $reason = null,
        ?Carbon $requestedEffectiveDate = null,
        ?string $authorizedBy = null,
    ): BillingContractDeclaration {
        $isCancellation = $type === ContractDeclarationType::Cancellation;
        [$contract, $match] = $this->findContract($type, $contractNumber, $name, $email);

        $declaration = BillingContractDeclaration::query()->create([
            'type' => $type,
            'billing_contract_id' => $contract?->id,
            'contract_number' => $contractNumber,
            'name' => $name,
            'email' => $email,
            'locale' => $locale,
            'cancellation_kind' => $isCancellation ? $cancellationKind : null,
            'reason' => $reason,
            'requested_effective_date' => $isCancellation ? $requestedEffectiveDate : null,
            'outcome' => ContractDeclarationOutcome::Pending,
            'ip_address' => $ipAddress,
        ]);

        $needsReview = $match === ContractDeclarationOutcome::NeedsReview
            || ($isCancellation && $cancellationKind === CancellationKind::Extraordinary);
        $rejection = $match ?? $this->rejection($type, $contract);

        if ($rejection !== null || $needsReview || $contract === null) {
            $this->close($declaration, $rejection === null ? ContractDeclarationOutcome::NeedsReview : $rejection, $contract);
        } elseif ($authorizedBy !== null) {
            $this->authorizeAndCarryOut($declaration, $authorizedBy);
        } else {
            $declaration->forceFill(['outcome' => ContractDeclarationOutcome::AwaitingVerification, 'verification_sent_at' => now()])->save();
        }

        $this->sendReceipt($declaration);
        $this->notifySupport($declaration);

        return $declaration;
    }

    /**
     * Carries out a public declaration once the link sent to the contract's email
     * address is opened and confirmed. Returns null for an unknown, used or
     * expired link, which changes nothing. Using the link, authorizing the
     * declaration and taking its contract commit together, so a crash leaves
     * either a link that still works or an authorized declaration the retry
     * finishes.
     */
    public function confirm(int $declarationId, string $token): ?BillingContractDeclaration
    {
        $result = DB::transaction(function () use ($declarationId, $token): ?array {
            $declaration = BillingContractDeclaration::query()
                ->whereKey($declarationId)
                ->where('outcome', ContractDeclarationOutcome::AwaitingVerification)
                ->where('verification_sent_at', '>', now()->subDays((int) config('billing.declaration_verification_days')))
                ->lockForUpdate()
                ->first();

            if ($declaration === null || $declaration->verification_token_hash === null || ! hash_equals($declaration->verification_token_hash, hash('sha256', $token))) {
                return null;
            }

            return [$declaration, $this->authorizeAndClaim($declaration, 'email_link')];
        });

        if ($result === null) {
            return null;
        }

        [$declaration, $claimed] = $result;
        if ($claimed) {
            $this->carryOut($declaration);
        }
        $this->sendResult($declaration);

        return $declaration;
    }

    /**
     * Support carries out a declaration it checked: one that was never confirmed,
     * matched no contract or needed a person, optionally naming the contract it is
     * for. A declaration that already holds its contract continues where it
     * stopped. Extraordinary cancellations and end dates after the earliest possible
     * end are not carried out here, because their end is decided by a person, not by
     * the terms.
     */
    public function approve(BillingContractDeclaration $declaration, string $approvedBy, ?BillingContract $contract = null): BillingContractDeclaration
    {
        if ($declaration->cancellation_kind === CancellationKind::Extraordinary) {
            throw new RuntimeException('Extraordinary cancellations are ended by support at Stripe, not by this command.');
        }

        $holds = $declaration->contract?->processing_declaration_id === $declaration->id;

        if (! $holds && ! in_array($declaration->outcome, [ContractDeclarationOutcome::AwaitingVerification, ContractDeclarationOutcome::NeedsReview, ContractDeclarationOutcome::Unmatched], true)) {
            throw new RuntimeException("Declaration {$declaration->id} is {$declaration->outcome->value} and cannot be approved.");
        }

        if ($contract !== null && ! $holds) {
            $declaration->forceFill(['billing_contract_id' => $contract->id, 'contract_number' => $contract->number])->save();
        }

        $declaration->forceFill(['verification_token_hash' => null])->save();

        if ($holds) {
            $declaration->forceFill(['authorized_at' => $declaration->authorized_at ?? now(), 'authorized_by' => $declaration->authorized_by ?? $approvedBy, 'outcome' => ContractDeclarationOutcome::Pending])->save();
            $this->carryOut($declaration);
        } elseif ($declaration->refresh()->contract === null) {
            $this->close($declaration, ContractDeclarationOutcome::Unmatched, null);
        } else {
            $this->authorizeAndCarryOut($declaration, $approvedBy);
        }

        if ($declaration->requested_effective_date !== null && $declaration->outcome === ContractDeclarationOutcome::NeedsReview) {
            throw new RuntimeException("Declaration {$declaration->id} still needs review. If the chosen end date is after the earliest possible end, end the contract at Stripe.");
        }

        $this->sendResult($declaration);

        return $declaration;
    }

    /**
     * Resumes an authorized declaration that holds its contract and whose Stripe
     * steps failed, were interrupted or wait for a refund, from the step that did
     * not finish, with the refund amount decided the first time. Unauthorized
     * declarations and ones without their contract are never touched. Two runs
     * never work on the same declaration at once. Once it went through, the
     * customer gets the result.
     */
    public function resume(BillingContractDeclaration $declaration): void
    {
        $claimed = BillingContractDeclaration::query()
            ->whereKey($declaration->id)
            ->where('updated_at', $declaration->updated_at)
            ->whereNotNull('authorized_at')
            ->whereIn('outcome', [ContractDeclarationOutcome::Pending, ContractDeclarationOutcome::ProcessingFailed, ContractDeclarationOutcome::RefundPending])
            ->whereHas('contract', fn ($query) => $query->where('processing_declaration_id', $declaration->id))
            ->update(['updated_at' => now()]);

        if ($claimed === 0) {
            return;
        }

        $declaration->refresh();
        $before = $declaration->outcome;
        $this->carryOut($declaration);

        if ($declaration->outcome !== $before && ! in_array($declaration->outcome, [ContractDeclarationOutcome::ProcessingFailed, ContractDeclarationOutcome::RefundPending], true)) {
            $this->sendResult($declaration);
        }
    }

    /**
     * Applies a refund status Stripe reported (refund.updated, refund.failed) to
     * the declaration that made the refund. Unknown refunds, such as ones issued
     * in the dashboard, are left to charge.refunded.
     */
    public function syncRefund(string $refundId, string $status): void
    {
        $declaration = BillingContractDeclaration::query()->where('stripe_refund_id', $refundId)->first();

        if ($declaration === null) {
            return;
        }

        $before = $declaration->outcome;
        $this->applyRefundStatus($declaration, $refundId, $status);

        if ($declaration->outcome !== $before) {
            $this->sendResult($declaration);
        }
    }

    /**
     * Records a dispute of a payment as Stripe reports it (charge.dispute.*), by
     * its payment intent, even before the payment's top-up or plan contract is
     * known here; contracts concluded or plan payments mapped later find it.
     *
     * While a dispute is open, and after it is lost, the bank holds the money: the
     * disputed amount backs no credit, and no declaration of the contract refunds
     * the payment automatically, so open ones go to support, who settle lost ones.
     * A dispute that is won or closed without a chargeback carries out the
     * authorized declarations it stopped. A closed dispute is never reopened by a
     * late event.
     *
     * @param  array<string, mixed>  $dispute  A Stripe Dispute.
     */
    public function recordDispute(array $dispute): void
    {
        $id = $dispute['id'] ?? null;
        $paymentIntent = is_array($dispute['payment_intent'] ?? null) ? ($dispute['payment_intent']['id'] ?? null) : ($dispute['payment_intent'] ?? null);
        if (! is_string($id) || ! is_string($paymentIntent)) {
            return;
        }

        $record = DB::transaction(function () use ($id, $paymentIntent, $dispute): BillingDispute {
            $record = BillingDispute::query()->where('stripe_dispute_id', $id)->lockForUpdate()->first() ?? new BillingDispute(['stripe_dispute_id' => $id]);
            $status = is_string($dispute['status'] ?? null) ? $dispute['status'] : 'needs_response';
            if (in_array($record->status, [...BillingDispute::RELEASED, 'lost'], true)) {
                return $record;
            }

            $record->fill([
                'payment_intent' => $paymentIntent,
                'amount_cents' => (int) ($dispute['amount'] ?? $record->amount_cents ?? 0),
                'currency' => is_string($dispute['currency'] ?? null) ? $dispute['currency'] : $record->currency,
                'status' => $status,
            ])->save();

            return $record;
        });

        $paymentIntent = $record->payment_intent;
        $contractIds = $this->contractsPaidBy($paymentIntent);
        if ($contractIds->isEmpty()) {
            report(new RuntimeException("Dispute {$id} of payment {$paymentIntent} ({$record->status}) belongs to no contract yet; it is kept and applied once the payment is known."));

            return;
        }

        if ($record->holdsFunds()) {
            BillingContract::query()->whereIn('id', $contractIds)->whereNull('disputed_at')->update(['disputed_at' => now(), 'updated_at' => now()]);
            BillingContractDeclaration::query()
                ->whereIn('billing_contract_id', $contractIds)
                ->whereNull('refunded_cents')
                ->whereIn('outcome', [ContractDeclarationOutcome::AwaitingVerification, ContractDeclarationOutcome::Pending, ContractDeclarationOutcome::ProcessingFailed])
                ->update(['outcome' => ContractDeclarationOutcome::NeedsReview, 'verification_token_hash' => null, 'updated_at' => now()]);
            report(new RuntimeException("Dispute {$id} of payment {$paymentIntent} is {$record->status}; its contracts' declarations need review."));

            return;
        }

        BillingContractDeclaration::query()
            ->with('contract')
            ->whereIn('billing_contract_id', $contractIds)
            ->whereNotNull('authorized_at')
            ->where('outcome', ContractDeclarationOutcome::NeedsReview)
            ->whereNull('requested_effective_date')
            ->where(fn ($query) => $query->whereNull('cancellation_kind')->orWhere('cancellation_kind', CancellationKind::Ordinary))
            ->get()
            ->reject(fn (BillingContractDeclaration $declaration): bool => $declaration->contract === null || $this->isDisputed($declaration->contract, $declaration->refund_payment_intent_id))
            ->each(fn (BillingContractDeclaration $declaration) => $this->approve($declaration, 'stripe:dispute_'.$record->status));
        report(new RuntimeException("Dispute {$id} of payment {$paymentIntent} closed as {$record->status}; stopped declarations resume."));
    }

    /**
     * Remembers which subscription a paid invoice's payments belong to
     * (invoice.paid), so disputes and refunds of plan payments find their contract.
     *
     * @param  array<string, mixed>  $invoice  A Stripe Invoice.
     */
    public function recordPaidInvoice(array $invoice): void
    {
        $invoiceId = $invoice['id'] ?? null;
        $subscription = $invoice['parent']['subscription_details']['subscription'] ?? $invoice['subscription'] ?? null;
        $subscription = is_array($subscription) ? ($subscription['id'] ?? null) : $subscription;
        if (! is_string($invoiceId) || ! is_string($subscription)) {
            return;
        }

        $intents = [];
        foreach ($invoice['payments']['data'] ?? [] as $payment) {
            if (($payment['status'] ?? null) === 'paid' && is_string($payment['payment']['payment_intent'] ?? null)) {
                $intents[] = $payment['payment']['payment_intent'];
            }
        }
        if ($intents === [] && is_string($invoice['payment_intent'] ?? null)) {
            $intents[] = $invoice['payment_intent'];
        }
        if ($intents === []) {
            $intents = $this->stripe->paidInvoicePaymentIntents($invoiceId);
        }

        foreach ($intents as $intent) {
            BillingInvoicePayment::remember($intent, $subscription, $invoiceId);
            if (BillingDispute::query()->holdingFunds()->where('payment_intent', $intent)->exists()) {
                BillingContract::query()->where('stripe_subscription_id', $subscription)->whereNull('disputed_at')->update(['disputed_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    /**
     * IDs of the contracts a payment paid: a top-up's checkout, a plan's invoice,
     * or the payment a declaration refunds.
     *
     * @return Collection<int, int>
     */
    private function contractsPaidBy(string $paymentIntent): Collection
    {
        $subscriptions = BillingInvoicePayment::query()->where('payment_intent', $paymentIntent)->pluck('stripe_subscription_id');

        return BillingContract::query()
            ->where('stripe_payment_intent_id', $paymentIntent)
            ->when($subscriptions->isNotEmpty(), fn ($query) => $query->orWhereIn('stripe_subscription_id', $subscriptions))
            ->pluck('id')
            ->merge(BillingContractDeclaration::query()->where('refund_payment_intent_id', $paymentIntent)->pluck('billing_contract_id'))
            ->filter()
            ->unique()
            ->values();
    }

    /**
     * Whether an open or lost dispute holds money of the contract: of its top-up
     * payment, any of its plan's invoice payments, or the payment to refund.
     */
    private function isDisputed(BillingContract $contract, ?string $paymentIntent): bool
    {
        $intents = array_values(array_filter([$paymentIntent, $contract->stripe_payment_intent_id]));

        return BillingDispute::query()->holdingFunds()
            ->where(fn ($query) => $query
                ->whereIn('payment_intent', $intents)
                ->when($contract->stripe_subscription_id !== null, fn ($query) => $query->orWhereIn(
                    'payment_intent',
                    BillingInvoicePayment::query()->select('payment_intent')->where('stripe_subscription_id', $contract->stripe_subscription_id),
                )))
            ->exists();
    }

    /**
     * Public declarations nobody confirmed in time go to support, so none stays
     * open without an owner, unless another declaration ended the contract
     * meanwhile.
     */
    public function expireUnconfirmed(): int
    {
        return BillingContractDeclaration::query()
            ->with('contract')
            ->where('outcome', ContractDeclarationOutcome::AwaitingVerification)
            ->where('verification_sent_at', '<=', now()->subDays((int) config('billing.declaration_verification_days')))
            ->get()
            ->each(function (BillingContractDeclaration $declaration): void {
                $rejection = $this->rejection($declaration->type, $declaration->contract, $declaration->created_at);
                $settled = in_array($rejection, [ContractDeclarationOutcome::AlreadyEnded, ContractDeclarationOutcome::AlreadyReceived], true);
                $declaration->forceFill(['verification_token_hash' => null]);
                $this->close($declaration, $settled ? $rejection : ContractDeclarationOutcome::NeedsReview, $declaration->contract);
            })
            ->count();
    }

    /**
     * Sends the one email a declaration gets for its current outcome and marks it
     * sent. A failure is reported and retried by billing:retry-declarations; the
     * declaration itself is already stored. Until the declaration is authorized, it
     * goes to the address given and asks to confirm the contract found, or says why
     * there is nothing to confirm; a contract is only ever found for its own
     * address. Afterwards it reports the result to the contract's address, with a
     * copy to support.
     */
    public function sendReceipt(BillingContractDeclaration $declaration): void
    {
        try {
            if ($declaration->outcome === ContractDeclarationOutcome::AwaitingVerification) {
                $this->sendVerification($declaration);
            } elseif ($declaration->authorized_at !== null && $declaration->contract !== null) {
                Mail::to($this->resultAddress($declaration))
                    ->bcc((string) config('billing.support_email'))
                    ->send(new ContractDeclarationReceiptMail($declaration));
            } else {
                Mail::to($declaration->email)->send(new ContractDeclarationReceiptMail($declaration));
            }
            $declaration->forceFill(['receipt_sent_at' => now()])->save();
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Tells support once about a public declaration that a person must handle. A
     * failure is reported and retried by billing:retry-declarations.
     */
    public function notifySupport(BillingContractDeclaration $declaration): void
    {
        if ($declaration->authorized_at !== null || $declaration->support_notified_at !== null || ! in_array($declaration->outcome, ContractDeclarationOutcome::LEFT_TO_SUPPORT, true)) {
            return;
        }

        try {
            Mail::to((string) config('billing.support_email'))->send(new ContractDeclarationSupportMail($declaration));
            $declaration->forceFill(['support_notified_at' => now()])->save();
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Queues the result for the contract's address once an authorized declaration
     * changed outcome.
     */
    private function sendResult(BillingContractDeclaration $declaration): void
    {
        $declaration->forceFill(['receipt_sent_at' => null])->save();
        $this->sendReceipt($declaration);
    }

    private function resultAddress(BillingContractDeclaration $declaration): string
    {
        /** @var BillingContract $contract */
        $contract = $declaration->contract;

        return in_array(mb_strtolower($declaration->email), $this->emailsOf($contract), true) ? $declaration->email : $contract->buyer_email;
    }

    private function close(BillingContractDeclaration $declaration, ContractDeclarationOutcome $outcome, ?BillingContract $contract): void
    {
        $declaration->forceFill([
            'outcome' => $outcome,
            'effective_at' => $outcome === ContractDeclarationOutcome::AlreadyEnded && $contract !== null ? ($contract->withdrawn_at ?? $contract->ends_at) : null,
        ])->save();
    }

    /**
     * Mails a single-use link to the address the declaration was sent from, which
     * matched the contract's address on file. Only the hash of its token is kept,
     * so a retry sends a new link, which expires when the first one would have.
     */
    private function sendVerification(BillingContractDeclaration $declaration): void
    {
        $token = Str::random(48);
        $declaration->forceFill(['verification_token_hash' => hash('sha256', $token)])->save();

        Mail::to($declaration->email)->send(new ContractDeclarationVerificationMail($declaration, $token, $this->expectedEnd($declaration)));
    }

    /**
     * When the contract ends if the declaration is confirmed; null when Stripe
     * cannot tell right now or support decides because a later end was chosen.
     */
    private function expectedEnd(BillingContractDeclaration $declaration): ?Carbon
    {
        /** @var BillingContract $contract */
        $contract = $declaration->contract;

        if ($contract->kind !== ContractKind::Plan || $declaration->type === ContractDeclarationType::Withdrawal) {
            return $this->choseLaterEnd($declaration, $declaration->created_at) ? null : $declaration->created_at;
        }

        $subscription = $this->planSubscription($contract);
        if ($subscription === null || ! $subscription->valid()) {
            return null;
        }

        try {
            [$endsAt] = $this->planCancellation($contract, $this->stripe->currentPlanPeriod($subscription, $contract), $declaration->created_at);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        return $this->choseLaterEnd($declaration, $endsAt) ? null : $endsAt;
    }

    /**
     * Whether the customer chose an end date after the given earliest possible end.
     */
    private function choseLaterEnd(BillingContractDeclaration $declaration, Carbon $earliestEnd): bool
    {
        return $declaration->requested_effective_date?->toDateString() > $earliestEnd->copy()->setTimezone('Europe/Berlin')->toDateString();
    }

    private function authorizeAndCarryOut(BillingContractDeclaration $declaration, string $authorizedBy): void
    {
        if (DB::transaction(fn (): bool => $this->authorizeAndClaim($declaration, $authorizedBy))) {
            $this->carryOut($declaration);
        }
    }

    /**
     * Marks the declaration authorized and takes its contract, in the caller's
     * transaction. Eligibility is judged at the time the declaration arrived, not
     * when it was confirmed or approved. A plan whose subscription here is missing,
     * belongs to another team or cannot be ended, and a contract with a disputed
     * payment, go to support before anything on the contract changes; support
     * approves them again once that is resolved, keeping who authorized them first.
     * Returns whether the declaration holds its contract.
     */
    private function authorizeAndClaim(BillingContractDeclaration $declaration, string $authorizedBy): bool
    {
        /** @var BillingContract $contract */
        $contract = BillingContract::query()->whereKey($declaration->billing_contract_id)->lockForUpdate()->firstOrFail();
        $declaration->setRelation('contract', $contract);
        $declaration->forceFill([
            'contract_number' => $contract->number,
            'authorized_at' => $declaration->authorized_at ?? now(),
            'authorized_by' => $declaration->authorized_by ?? $authorizedBy,
            'verification_token_hash' => null,
            'outcome' => ContractDeclarationOutcome::Pending,
        ])->save();

        $rejection = $this->rejection($declaration->type, $contract, $declaration->created_at);
        if ($rejection !== null) {
            $this->close($declaration, $rejection, $contract);

            return false;
        }

        if ($contract->kind === ContractKind::Plan && ! $this->planSubscription($contract)?->valid()) {
            $this->toReview($declaration, "Contract {$contract->number} has no subscription here that can be ended; declaration {$declaration->id} needs review.");

            return false;
        }

        if ($this->isDisputed($contract, null)) {
            $this->toReview($declaration, "The payment of contract {$contract->number} is disputed; declaration {$declaration->id} needs review.");

            return false;
        }

        $this->claim($contract, $declaration);

        return true;
    }

    private function rejection(ContractDeclarationType $type, ?BillingContract $contract, ?Carbon $at = null): ?ContractDeclarationOutcome
    {
        $at ??= now();

        return match (true) {
            $contract === null => ContractDeclarationOutcome::Unmatched,
            $contract->processing_declaration_id !== null => ContractDeclarationOutcome::AlreadyReceived,
            $contract->hasEnded($at) || ($type === ContractDeclarationType::Cancellation && $contract->cancelled_at !== null) => ContractDeclarationOutcome::AlreadyEnded,
            $type === ContractDeclarationType::Withdrawal && $contract->is_business => ContractDeclarationOutcome::NotConsumer,
            $type === ContractDeclarationType::Withdrawal && ($contract->withdrawalPeriodEndsAt()?->lt($at) ?? false) => ContractDeclarationOutcome::WithdrawalPeriodOver,
            default => null,
        };
    }

    /**
     * Takes the locked contract for this declaration, so of two submissions only
     * one goes on to Stripe, and records the legal effect at the time the
     * declaration arrived: a withdrawal ends the contract then.
     */
    private function claim(BillingContract $contract, BillingContractDeclaration $declaration): void
    {
        $receivedAt = $declaration->created_at;
        $contract->forceFill([
            'processing_declaration_id' => $declaration->id,
            ...($declaration->type === ContractDeclarationType::Withdrawal
                ? ['withdrawn_at' => $receivedAt, 'ends_at' => $receivedAt]
                : ['cancelled_at' => $receivedAt]),
        ])->save();
    }

    /**
     * Decides the end and the refund once and stores them, then ends the
     * subscription and pays the refund, each step marked when done and sent to
     * Stripe with an idempotency key. Only authorized declarations that hold their
     * contract get here.
     *
     * - A plan whose subscription is missing here, belongs to another team or is in
     *   a state we cannot end, and a payment that is disputed, go to support before
     *   the end or a refund is decided; support's approval decides them afresh.
     * - A refund counts as paid only once Stripe reports it succeeded; a pending
     *   one keeps the contract until Stripe's refund events or the retry settle
     *   it, and a failed one is owed by support. A disputed payment is never
     *   refunded again.
     * - Stripe refusing a step (4xx) is not retried: before the subscription ended
     *   it needs support, after it the refund is owed. Other failures are retried
     *   by billing:retry-declarations for three days from the first failure, with
     *   the stored amounts: after an early cancel_at, Stripe reports a shortened
     *   period that must not be used to work the refund out again.
     */
    private function carryOut(BillingContractDeclaration $declaration): void
    {
        /** @var BillingContract $contract */
        $contract = $declaration->contract;

        try {
            if ($declaration->refund_due_cents === null && ! $this->decide($declaration, $contract)) {
                if ($declaration->outcome !== ContractDeclarationOutcome::NeedsReview) {
                    $this->toReview($declaration, "Check the subscription, renewal date and payment disputes for contract {$contract->number}; declaration {$declaration->id} needs review.");
                }

                return;
            }

            if ($declaration->subscription_settled_at === null) {
                if (! $this->settleSubscription($declaration, $contract)) {
                    $this->toReview($declaration, "Contract {$contract->number} has no subscription here that can be ended; declaration {$declaration->id} needs review.");

                    return;
                }
                $declaration->forceFill(['subscription_settled_at' => now()])->save();
            }

            $due = (int) $declaration->refund_due_cents;
            $owesRefund = $due > 0 && $declaration->refunded_cents === null;

            if ($owesRefund && $this->isDisputed($contract->refresh(), $declaration->refund_payment_intent_id)) {
                $this->toReview($declaration, "The payment of contract {$contract->number} is disputed; declaration {$declaration->id} is not refunded automatically.");

                return;
            }

            if ($owesRefund && $declaration->refund_payment_intent_id !== null) {
                if ($contract->kind === ContractKind::Plan && $declaration->stripe_refund_id === null
                    && $this->ledger->refundedElsewhereCents($declaration->refund_payment_intent_id) > 0) {
                    $this->toReview($declaration, "Check the prior refund on contract {$contract->number} before paying declaration {$declaration->id}.");

                    return;
                }

                /** @var Team $team */
                $team = $contract->team;
                $refund = $declaration->stripe_refund_id === null
                    ? $this->stripe->refund($team, $declaration->refund_payment_intent_id, $due, $this->idempotencyKey($declaration, 'refund'))
                    : $this->stripe->retrieveRefund($team, $declaration->stripe_refund_id);
                $this->applyRefundStatus($declaration, $refund['id'], $refund['status']);

                return;
            }

            $this->finish($declaration, $owesRefund ? ContractDeclarationOutcome::RefundOwed : ContractDeclarationOutcome::Processed);
        } catch (BillingProviderException $exception) {
            report($exception);

            if ($exception->stripeCode === 'charge_disputed') {
                $contract->forceFill(['disputed_at' => $contract->disputed_at ?? now()])->save();
                $declaration->forceFill(['outcome' => ContractDeclarationOutcome::NeedsReview])->save();
            } elseif ($exception->isRejection() && $declaration->subscription_settled_at === null) {
                $declaration->forceFill(['outcome' => ContractDeclarationOutcome::NeedsReview])->save();
            } elseif ($exception->isRejection() && $declaration->stripe_refund_id === null) {
                $this->finish($declaration, ContractDeclarationOutcome::RefundOwed);
            } else {
                $declaration->forceFill(['outcome' => ContractDeclarationOutcome::ProcessingFailed, 'failing_since' => $declaration->failing_since ?? now()])->save();
            }
        }
    }

    private function toReview(BillingContractDeclaration $declaration, string $reason): void
    {
        $declaration->forceFill(['outcome' => ContractDeclarationOutcome::NeedsReview])->save();
        report(new RuntimeException($reason));
    }

    /**
     * Applies a refund status from Stripe under a lock on the declaration, so the
     * create response, the retry's poll and Stripe's events cannot overwrite each
     * other. succeeded: the money is back. pending and requires_action: Stripe is
     * still working on it. failed and canceled: support pays it back another way.
     * Once a refund reached one of these final states, later reports of it change
     * nothing, and reports of another refund are ignored.
     */
    private function applyRefundStatus(BillingContractDeclaration $declaration, string $refundId, string $status): void
    {
        $applied = DB::transaction(function () use ($declaration, $refundId, $status): bool {
            $locked = BillingContractDeclaration::query()->whereKey($declaration->id)->lockForUpdate()->firstOrFail();

            if (($locked->stripe_refund_id !== null && $locked->stripe_refund_id !== $refundId)
                || in_array($locked->refund_status, self::FINAL_REFUND_STATUSES, true)) {
                return false;
            }

            $running = in_array($status, ['pending', 'requires_action'], true);
            $locked->forceFill(['stripe_refund_id' => $refundId, 'refund_status' => $status, ...match (true) {
                $status === 'succeeded' => ['outcome' => ContractDeclarationOutcome::Processed, 'refunded_cents' => $locked->refund_due_cents, 'failing_since' => null],
                $running => ['outcome' => ContractDeclarationOutcome::RefundPending],
                default => ['outcome' => ContractDeclarationOutcome::RefundOwed, 'failing_since' => null],
            }])->save();

            if (! $running) {
                BillingContract::query()->whereKey($locked->billing_contract_id)->where('processing_declaration_id', $locked->id)->update(['processing_declaration_id' => null]);
            }

            return true;
        });

        $declaration->refresh();

        if (! $applied) {
            return;
        }

        if ($status === 'succeeded' && $declaration->refund_payment_intent_id !== null) {
            $this->ledger->recordDeclarationRefund($declaration->refund_payment_intent_id);
        } elseif ($declaration->outcome === ContractDeclarationOutcome::RefundOwed) {
            report(new RuntimeException("Stripe refund {$refundId} of declaration {$declaration->id} ended as {$status}; the refund is owed."));
        }
    }

    /**
     * Ends the declaration's work and gives the contract free for the next one.
     */
    private function finish(BillingContractDeclaration $declaration, ContractDeclarationOutcome $outcome): void
    {
        DB::transaction(function () use ($declaration, $outcome): void {
            $declaration->forceFill(['outcome' => $outcome, 'failing_since' => null])->save();
            BillingContract::query()->whereKey($declaration->billing_contract_id)->where('processing_declaration_id', $declaration->id)->update(['processing_declaration_id' => null]);
        });
    }

    /**
     * Works out when the contract ends and what is refunded, before anything at
     * Stripe changes, as of the time the declaration arrived:
     *  - a withdrawal ends it then and refunds what was paid minus the share
     *    already provided (the days of the plan period used, or the credit used);
     *  - a monthly plan, and a yearly plan in its first year, end at the end of the
     *    paid period; after its first year a yearly plan ends one month after the
     *    cancellation, and the prepaid time after that is refunded pro rata;
     *  - cancelling a top-up ends it now and refunds its unused credit.
     * The refund decided for a top-up stops backing credit at once (CreditLedger
     * reserves it) and is booked as refunded once Stripe reports it succeeded.
     *
     * A chosen end date up to that end cannot be met, so it counts as the earliest
     * possible one. A later one is left to support, and the contract is released
     * unchanged, so the customer can still cancel it at the earliest possible date.
     *
     * Returns false, storing no end or refund, for such a later date, when the team was
     * deleted and with it the records to work the refund out from, when a plan's
     * subscription here is missing, belongs to another team or cannot be ended, or
     * when the payment is disputed.
     */
    private function decide(BillingContractDeclaration $declaration, BillingContract $contract): bool
    {
        if ($contract->team === null) {
            return false;
        }

        $receivedAt = $declaration->created_at;
        $withdrawal = $declaration->type === ContractDeclarationType::Withdrawal;
        $endsAt = $receivedAt;
        $due = 0;
        $currency = $contract->currency;
        $paymentIntent = null;

        if ($contract->kind === ContractKind::Plan) {
            $subscription = $this->planSubscription($contract);
            if ($subscription === null || ! $subscription->valid()) {
                return false;
            }

            $period = $this->stripe->currentPlanPeriod($subscription, $contract);
            if ($receivedAt->lt($period['starts_at'])) {
                return false;
            }

            $currency = $period['currency'];
            $paymentIntent = $period['payment_intent'];
            if ($paymentIntent !== null) {
                BillingInvoicePayment::remember($paymentIntent, $subscription->stripe_id, null);
            }

            if ($withdrawal) {
                $daysUsed = max(1, (int) ceil($period['starts_at']->diffInDays($receivedAt)));
                $periodDays = max(1, (int) round($period['starts_at']->diffInDays($period['ends_at'])));
                $due = max(0, $period['paid_cents'] - (int) round($period['paid_cents'] * min($daysUsed, $periodDays) / $periodDays));
            } else {
                [$endsAt, $due] = $this->planCancellation($contract, $period, $receivedAt);
            }
        }

        if ($this->choseLaterEnd($declaration, $endsAt)) {
            DB::transaction(function () use ($declaration, $contract): void {
                $contract->forceFill(['cancelled_at' => null])->save();
                $this->finish($declaration, ContractDeclarationOutcome::NeedsReview);
            });

            return false;
        }

        if ($this->isDisputed($contract, $paymentIntent)) {
            return false;
        }

        DB::transaction(function () use ($declaration, $contract, $withdrawal, $receivedAt, $endsAt, $due, $currency, $paymentIntent): void {
            if ($contract->kind === ContractKind::Credit) {
                Team::query()->whereKey($contract->team_id)->lockForUpdate()->firstOrFail();
                if (CreditHold::query()->held()->where('team_id', $contract->team_id)->exists()) {
                    throw new BillingProviderException('Waiting for reserved AI credit to settle before refunding.', null);
                }
                [$due, $currency, $paymentIntent] = $this->unusedCreditRefund($contract);
            }
            $declaration->forceFill([
                'effective_at' => $endsAt,
                'refund_due_cents' => $due,
                'refunded_elsewhere_cents' => $due > 0 && $paymentIntent !== null ? $this->ledger->refundedElsewhereCents($paymentIntent) : null,
                'refund_currency' => $due > 0 ? $currency : null,
                'refund_payment_intent_id' => $due > 0 ? $paymentIntent : null,
            ])->save();
            $contract->forceFill(['ends_at' => $withdrawal ? $receivedAt : $endsAt])->save();
        });

        return true;
    }

    /**
     * When a plan cancelled at the given time ends, and the cents refunded for it.
     *
     * @param  array{starts_at: Carbon, ends_at: Carbon, paid_cents: int, currency: string, payment_intent: string|null}  $period
     * @return array{0: Carbon, 1: int}
     */
    private function planCancellation(BillingContract $contract, array $period, Carbon $at): array
    {
        $noticeEndsAt = $at->copy()->addMonthsNoOverflow((int) config('billing.yearly_notice_months'));
        $firstYearOver = $contract->concluded_at !== null && $contract->concluded_at->copy()->addYearNoOverflow()->lte($at);

        if ($contract->billing_interval !== BillingInterval::Yearly || ! $firstYearOver || $noticeEndsAt->gte($period['ends_at'])) {
            return [$period['ends_at'], 0];
        }

        $periodSeconds = max(1, $period['starts_at']->diffInSeconds($period['ends_at']));

        return [$noticeEndsAt, (int) floor($period['paid_cents'] * $noticeEndsAt->diffInSeconds($period['ends_at']) / $periodSeconds)];
    }

    /**
     * What cancelling the team's plan now would do, or null when support has to decide.
     */
    public function previewCancellation(Team $team): ?BillingCancellationPreviewData
    {
        $contract = $this->planContract($team);
        $subscription = $contract === null ? null : $this->planSubscription($contract);
        if ($contract === null || $subscription === null || ! $subscription->valid()) {
            return null;
        }

        $period = $this->stripe->currentPlanPeriod($subscription, $contract);
        if ($this->isDisputed($contract, $period['payment_intent'])) {
            return null;
        }
        [$endsAt, $refundCents] = $this->planCancellation($contract, $period, now());

        return new BillingCancellationPreviewData($endsAt->toIso8601String(), $refundCents, $period['currency']);
    }

    /**
     * Ends the plan's subscription at Stripe as the declaration decided. Returns
     * false when the plan has no subscription here that can be ended: no Cashier
     * row, a row of another team, or one Stripe still sets up or holds for an
     * unpaid invoice. A subscription that already ended needs nothing.
     */
    private function settleSubscription(BillingContractDeclaration $declaration, BillingContract $contract): bool
    {
        if ($contract->kind !== ContractKind::Plan) {
            return true;
        }

        $subscription = $this->planSubscription($contract);

        if ($subscription === null) {
            return false;
        }

        if ($subscription->ended()) {
            return true;
        }

        if (! $subscription->valid()) {
            return false;
        }

        if ($declaration->type === ContractDeclarationType::Withdrawal) {
            $this->stripe->cancelSubscriptionNow($subscription, $this->idempotencyKey($declaration, 'cancel'));
        } else {
            /** @var Carbon $endsAt */
            $endsAt = $declaration->effective_at;
            $this->stripe->cancelSubscriptionAt($subscription, $endsAt);
        }

        return true;
    }

    private function idempotencyKey(BillingContractDeclaration $declaration, string $step): string
    {
        return "curlydots-declaration-{$declaration->id}-{$step}";
    }

    /**
     * Whether a cancellation at the end of the period can be undone. One that
     * refunds prepaid time cannot, because the time is paid back.
     */
    public function canUndoCancellation(BillingContract $contract): bool
    {
        $refunds = BillingContractDeclaration::query()
            ->where('billing_contract_id', $contract->id)
            ->where('type', ContractDeclarationType::Cancellation)
            ->where('refund_due_cents', '>', 0)
            ->exists();

        return ! $refunds && $contract->processing_declaration_id === null;
    }

    /**
     * Clears the cancellation, only after Stripe resumed the subscription.
     */
    public function clearCancellation(BillingContract $contract): void
    {
        $contract->forceFill(['cancelled_at' => null, 'ends_at' => null])->save();
    }

    /**
     * The share of a top-up's payment that pays back its unused credit, in the
     * currency charged: of the part of the payment not refunded, reserved for a
     * refund or disputed, in proportion to the credit it still backs.
     *
     * @return array{0: int, 1: string, 2: string|null} The amount owed, its currency and the payment to refund.
     */
    private function unusedCreditRefund(BillingContract $contract): array
    {
        $purchase = $this->purchaseOf($contract);

        if ($purchase === null || $purchase->stripe_payment_intent_id === null || $purchase->paid_cents === null) {
            return [0, $contract->currency, null];
        }

        $position = $this->ledger->positionOf($purchase);
        $cents = $position['net_credit'] > 0
            ? (int) floor(($purchase->paid_cents - $position['removed_cents']) * $this->ledger->unusedCreditOf($purchase) / $position['net_credit'])
            : 0;

        return [max(0, $cents), $purchase->paid_currency ?? $contract->currency, $purchase->stripe_payment_intent_id];
    }

    private function purchaseOf(BillingContract $contract): ?CreditTransaction
    {
        return CreditTransaction::query()
            ->where('type', CreditTransactionType::Purchase)
            ->where('stripe_checkout_session_id', $contract->stripe_checkout_session_id)
            ->first();
    }

    /**
     * The contract a declaration means, or why none can be taken: Unmatched when
     * nothing matches, NeedsReview when a person must decide which contract it is.
     * Without a number, only contracts the declaration can still act on count, so a
     * used-up old top-up does not make a plan's cancellation ambiguous. With a
     * number that is not a contract of this email address, the one such contract is
     * taken as the one probably meant; the email asks before anything happens.
     *
     * @return array{0: BillingContract|null, 1: ContractDeclarationOutcome|null}
     */
    private function findContract(ContractDeclarationType $type, ?string $number, string $name, string $email): array
    {
        $email = mb_strtolower(trim($email));

        if ($number !== null) {
            $contract = BillingContract::query()
                ->where('number', strtoupper(trim($number)))
                ->whereNotNull('concluded_at')
                ->first();

            if ($contract !== null && in_array($email, $this->emailsOf($contract), true)) {
                return [$contract, null];
            }
        }

        $candidates = BillingContract::query()
            ->with(['buyer', 'team.users'])
            ->whereNotNull('concluded_at')
            ->whereNull('withdrawn_at')
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->where(fn ($query) => $query
                ->whereRaw('lower(buyer_email) = ?', [$email])
                ->orWhereHas('team.users', fn ($users) => $users->where('team_user.role', 'owner')->whereRaw('lower(users.email) = ?', [$email])))
            ->get();

        $actionable = $candidates->filter(fn (BillingContract $contract): bool => $this->rejection($type, $contract) === null);

        if ($candidates->isEmpty() || ($number !== null && $actionable->count() !== 1)) {
            return [null, ContractDeclarationOutcome::Unmatched];
        }

        if ($actionable->count() > 1 || ($actionable->isEmpty() && $candidates->count() > 1)) {
            return [null, ContractDeclarationOutcome::NeedsReview];
        }

        $candidates = $actionable->isEmpty() ? $candidates : $actionable;

        /** @var BillingContract $contract */
        $contract = $candidates->first();
        $knownNames = array_filter([$contract->buyer?->name, ...$contract->team?->users->where('pivot.role', 'owner')->pluck('name')->all() ?? []]);
        $normalise = fn (?string $value): string => mb_strtolower((string) preg_replace('/\s+/u', ' ', trim((string) $value)));

        if (in_array($normalise($name), array_map($normalise, $knownNames), true)) {
            return [$contract, null];
        }

        return $number === null ? [$contract, ContractDeclarationOutcome::NeedsReview] : [null, ContractDeclarationOutcome::Unmatched];
    }

    /**
     * @return list<string>
     */
    private function emailsOf(BillingContract $contract): array
    {
        return array_map(mb_strtolower(...), array_values(array_filter([$contract->buyer_email, $contract->team?->stripeEmail()])));
    }

    /**
     * The plan's Cashier subscription, only when it belongs to the contract's team.
     */
    private function planSubscription(BillingContract $contract): ?Subscription
    {
        $subscription = $contract->stripe_subscription_id === null
            ? null
            : Cashier::$subscriptionModel::query()->where('stripe_id', $contract->stripe_subscription_id)->first();

        return $subscription !== null && (int) $subscription->getAttribute('team_id') === $contract->team_id ? $subscription : null;
    }
}
