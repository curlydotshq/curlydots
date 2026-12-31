<?php

namespace App\Modules\Billing\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Models\User;
use App\Modules\AiCredentials\Services\TeamAiCredentialResolver;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\Billing\Data\BillingCancellationPreviewData;
use App\Modules\Billing\Data\BillingContractData;
use App\Modules\Billing\Data\BillingCreditTopUpData;
use App\Modules\Billing\Data\BillingCreditTransactionData;
use App\Modules\Billing\Data\BillingDetailsData;
use App\Modules\Billing\Data\BillingOverviewData;
use App\Modules\Billing\Data\BillingRedirectData;
use App\Modules\Billing\Data\BillingTaxRateData;
use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\Enums\ContractDeclarationOutcome;
use App\Modules\Billing\Enums\ContractDeclarationType;
use App\Modules\Billing\Enums\ContractKind;
use App\Modules\Billing\Enums\TeamPlan;
use App\Modules\Billing\Exceptions\BillingProviderException;
use App\Modules\Billing\Models\BillingContract;
use App\Modules\Billing\Models\CreditTransaction;
use App\Modules\Billing\Requests\PurchaseRequest;
use App\Modules\Billing\Requests\StartCreditCheckoutRequest;
use App\Modules\Billing\Requests\StartPlanCheckoutRequest;
use App\Modules\Billing\Requests\UpdateBillingDetailsRequest;
use App\Modules\Billing\Services\BillingContracts;
use App\Modules\Billing\Services\CreditLedger;
use App\Modules\Billing\Services\LocalPrices;
use App\Modules\Billing\Services\StripeBillingClient;
use App\Modules\Billing\Services\StripeCatalog;
use App\Modules\Billing\Services\TeamBilling;
use App\Modules\Translations\Services\AiSpendReservations;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class ApiTeamBillingController extends Controller
{
    public function __construct(
        private TeamBilling $billing,
        private CreditLedger $ledger,
        private StripeBillingClient $stripe,
        private BillingContracts $contracts,
        private LocalPrices $localPrices,
        private AiSpendReservations $spendReservations,
        private TeamAiCredentialResolver $teamKeys,
    ) {}

    /** @return array<string, int|string> */
    public function prices(): array
    {
        $catalog = $this->stripe->catalog();

        return [
            'currency' => config('billing.currency'),
            'cloud_monthly_price_cents' => $catalog->net['monthly'],
            'cloud_yearly_price_cents' => $catalog->net['yearly'],
            'cloud_monthly_gross_cents' => $catalog->gross['monthly'],
            'cloud_yearly_gross_cents' => $catalog->gross['yearly'],
        ];
    }

    public function show(Request $request, Team $team): BillingOverviewData
    {
        /** @var User $user */
        $user = $request->user();
        $subscription = $this->billing->subscription($team);
        $aiPausedReason = $this->spendReservations->pausedReason($team->id);
        $balance = $this->ledger->balance($team);

        try {
            $catalog = $this->stripe->catalog();
        } catch (BillingProviderException $exception) {
            report($exception);
            $catalog = null;
        }
        $currency = $this->currency($team);
        [$creditCurrency, $creditPricePer10000Dollars] = $this->localPrices->creditRate($currency);

        return new BillingOverviewData(
            plan: $this->billing->plan($team)->value,
            subscription_status: $subscription?->stripe_status,
            subscription_ends_at: $subscription?->ends_at?->toIso8601String(),
            subscription_cancelled: $subscription?->onGracePeriod() ?? false,
            payment_failed: $this->billing->hasFailedPayment($team),
            payment_failed_downgrade_at: $this->billing->failedPaymentDowngradeAt($team)?->toIso8601String(),
            ai_paused: $aiPausedReason !== null,
            ai_paused_reason: $aiPausedReason,
            credit_low: $aiPausedReason === null && $balance->isLow() && $this->teamKeys->sourceForTeam($team->id) === AiCredentialSource::Platform,
            ai_requests_running: $this->ledger->heldUsdMicros($team) > 0,
            can_manage: $team->isOwnedBy($user),
            has_billing_account: $team->hasStripeId(),
            billing_company_name: $team->billing_company_name,
            billing_vat_id: $team->billing_vat_id,
            billing_country: $team->billing_country,
            source_keys_used: $this->billing->sourceKeyCount($team),
            source_key_limit: $this->billing->sourceKeyLimit($team),
            free_source_key_limit: (int) config('billing.free.source_key_limit'),
            credit_balance_usd_micros: $balance->totalUsdMicros(),
            free_credit_usd_micros: $balance->freeUsdMicros,
            free_credit_expires_at: $balance->freeExpiresAt?->toIso8601String(),
            purchased_credit_usd_micros: $balance->purchasedUsdMicros,
            starter_credit_usd_micros: (int) config('billing.credits.starter_grant_usd_micros'),
            starter_credit_valid_days: (int) config('billing.credits.starter_grant_valid_days'),
            ai_markup_percent: (int) config('ai_usage.markup_percent'),
            plan_interval: $this->runningPlanContract($team)?->billing_interval?->value,
            currency: $currency,
            credit_currency: $creditCurrency,
            credit_price_cents_per_10000_usd: $creditPricePer10000Dollars,
            cloud_monthly_price_cents: $catalog === null ? 0 : $this->planPrice($team, $catalog, BillingInterval::Monthly, $currency),
            cloud_yearly_price_cents: $catalog === null ? 0 : $this->planPrice($team, $catalog, BillingInterval::Yearly, $currency),
            terms_version: (string) config('billing.terms_version'),
            terms_url: (string) config('billing.terms_url'),
            privacy_url: (string) config('billing.privacy_url'),
            withdrawal_notice_url: (string) config('billing.withdrawal_notice_url'),
            terms_url_de: (string) config('billing.terms_url_de'),
            privacy_url_de: (string) config('billing.privacy_url_de'),
            withdrawal_notice_url_de: (string) config('billing.withdrawal_notice_url_de'),
            credit_min_cents: $catalog->minimum ?? 0,
            credit_max_cents: $catalog->maximum ?? 0,
            withdrawal_days: (int) config('billing.withdrawal_days'),
            early_start_consent: BillingContract::earlyStartConsent('en'),
            early_start_consent_de: BillingContract::earlyStartConsent('de'),
            plan_contract_number: $this->contracts->planContract($team)?->number,
            support_email: (string) config('billing.support_email'),
            support_phone: (string) config('billing.support_phone'),
            credit_top_ups: array_map(fn (int $cents): BillingCreditTopUpData => new BillingCreditTopUpData(
                net_cents: $cents,
                credit_usd_micros: $this->ledger->creditForUsdCents($cents),
            ), $catalog->presets ?? []),
            credit_transactions: $team->creditTransactions()->latest('id')->limit(10)->get()
                ->map(fn (CreditTransaction $transaction): BillingCreditTransactionData => BillingCreditTransactionData::fromModel($transaction))
                ->all(),
            contracts: BillingContract::query()
                ->where('team_id', $team->id)
                ->whereNotNull('concluded_at')
                ->latest('concluded_at')
                ->limit(20)
                ->get()
                ->map(fn (BillingContract $contract): BillingContractData => BillingContractData::fromModel($contract))
                ->all(),
        );
    }

    public function taxRate(Team $team, string $country): BillingTaxRateData
    {
        return new BillingTaxRateData($country, $this->stripe->taxPercent($country));
    }

    public function startPlanCheckout(StartPlanCheckoutRequest $request, Team $team): BillingRedirectData
    {
        return $this->checkout($request, $team, ContractKind::Plan, $request->billingInterval());
    }

    public function startCreditCheckout(StartCreditCheckoutRequest $request, Team $team): BillingRedirectData
    {
        return $this->checkout($request, $team, ContractKind::Credit);
    }

    public function previewCancellation(Team $team): BillingCancellationPreviewData
    {
        $preview = $this->contracts->previewCancellation($team);
        abort_if($preview === null, 409, 'The end of this plan cannot be worked out right now.');

        return $preview;
    }

    public function cancelSubscription(Request $request, Team $team): Response
    {
        $subscription = $this->billing->subscription($team);
        abort_if($subscription === null || ! $subscription->valid() || $subscription->onGracePeriod(), 409, 'There is no running subscription to cancel.');

        /** @var User $user */
        $user = $request->user();
        $contract = $this->contracts->planContract($team);

        if ($contract === null) {
            $this->stripe->cancelSubscription($team);
        } else {
            $declaration = $this->contracts->declare(ContractDeclarationType::Cancellation, $contract->number, $user->name, $user->email, $request->ip(), $contract->locale, authorizedBy: 'owner:'.$user->id);
            abort_if($declaration->outcome === ContractDeclarationOutcome::ProcessingFailed, 503, 'Stripe is not reachable right now. Your cancellation is recorded and we will carry it out.');
        }

        return $this->show($request, $team->refresh())->toResponse($request)->setStatusCode(200);
    }

    public function resumeSubscription(Request $request, Team $team): Response
    {
        abort_unless($this->billing->subscription($team)?->onGracePeriod() ?? false, 409, 'There is no cancelled subscription to resume.');

        $contract = $this->contracts->planContract($team);
        abort_if($contract !== null && ! $this->contracts->canUndoCancellation($contract), 409, 'This cancellation refunded prepaid time, so it cannot be undone. Please buy the plan again.');
        abort_unless($this->stripe->resumeSubscription($team), 409, 'The subscription could not be resumed. Please reload the page.');

        if ($contract !== null) {
            $this->contracts->clearCancellation($contract);
        }

        return $this->show($request, $team->refresh())->toResponse($request)->setStatusCode(200);
    }

    public function openPortal(Team $team): BillingRedirectData
    {
        abort_unless($team->hasStripeId(), 422, 'This team has no billing account yet.');

        return new BillingRedirectData($this->stripe->portalUrl($team, $this->billing->billingPageUrl($team)));
    }

    public function contractInvoice(Team $team, string $number): BillingRedirectData
    {
        $contract = BillingContract::query()->where('team_id', $team->id)->where('number', $number)->whereNotNull('concluded_at')->firstOrFail();
        $url = $this->stripe->invoiceUrl($contract, $this->billing->billingPageUrl($team));
        abort_if($url === null, 404, 'Stripe has no invoice for this contract yet. Please try again later.');

        return new BillingRedirectData($url);
    }

    public function details(Team $team): BillingDetailsData
    {
        return $this->stripe->billingDetails($team);
    }

    public function updateDetails(UpdateBillingDetailsRequest $request, Team $team): BillingDetailsData
    {
        return $this->withCheckoutLock($team, fn (): BillingDetailsData => $this->stripe->updateBillingDetails($team, $request->companyName(), $request->vatId(), $request->country()));
    }

    private function runningPlanContract(Team $team): ?BillingContract
    {
        return $this->billing->subscription($team)?->stripe_status === 'canceled' ? null : $this->contracts->planContract($team);
    }

    /**
     * The currency the team pays in: that of its running plan, else of its country.
     */
    private function currency(Team $team): string
    {
        $subscription = $this->billing->subscription($team);
        if ($subscription === null || $subscription->stripe_status === 'canceled') {
            return $this->localPrices->currencyOf($team->billing_country);
        }

        $currency = $this->runningPlanContract($team)->currency ?? LocalPrices::BASE_CURRENCY;

        return $this->localPrices->supports($currency) ? $currency : LocalPrices::BASE_CURRENCY;
    }

    /**
     * A running plan keeps the price it was bought at.
     */
    private function planPrice(Team $team, StripeCatalog $catalog, BillingInterval $interval, string $currency): int
    {
        $contract = $this->runningPlanContract($team);

        return $contract?->billing_interval === $interval && $contract->currency === $currency
            ? $contract->price_cents
            : $this->localPrices->plan($interval, $currency, $catalog);
    }

    private function checkout(PurchaseRequest $request, Team $team, ContractKind $kind, ?BillingInterval $interval = null): BillingRedirectData
    {
        return $this->withCheckoutLock($team, function () use ($request, $team, $kind, $interval): BillingRedirectData {
            if ($kind === ContractKind::Plan && $this->billing->plan($team) === TeamPlan::Cloud) {
                abort_unless($this->billing->subscription($team)?->stripe_status === 'canceled', 409, 'This team is already on the Cloud plan.');
            }

            return $this->startOrder($request, $team, $kind, $interval);
        });
    }

    /**
     * Only one request at a time may change the team's customer at Stripe.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function withCheckoutLock(Team $team, Closure $callback): mixed
    {
        $lock = Cache::lock(TeamBilling::checkoutLockKey($team), 600);
        abort_unless($lock->get(), 409, 'A checkout is already starting for this team. Please retry.');

        try {
            $team->refresh();

            return $callback();
        } finally {
            $lock->release();
        }
    }

    private function startOrder(PurchaseRequest $request, Team $team, ContractKind $kind, ?BillingInterval $interval): BillingRedirectData
    {
        /** @var User $user */
        $user = $request->user();
        $acceptedTerms = $request->validated('terms_version');
        abort_if(is_string($acceptedTerms) && $acceptedTerms !== config('billing.terms_version'), 409, 'The terms changed. Review the order again.');
        $catalog = $this->stripe->catalog(fresh: true);
        $currency = $this->currency($team);
        if ($interval === null) {
            $creditCents = (int) $request->validated('net_cents');
            $catalog->validateCredit($creditCents);
            [$currency, $pricePer10000Dollars] = $this->localPrices->creditRate($currency);
            $priceCents = LocalPrices::creditPrice($creditCents, $pricePer10000Dollars);
        } else {
            $creditCents = null;
            $priceCents = $this->localPrices->plan($interval, $currency, $catalog);
        }
        abort_unless($request->reviewed($priceCents, $currency), 409, 'The price changed. Review the order again.');
        $contract = $this->contracts->order($team, $user, $kind, $interval, $priceCents, $request->companyName(), $request->vatId(), $request->earlyStartConsent(), $request->orderLocale(), $currency, $creditCents);

        return new BillingRedirectData($this->stripe->startCheckout(
            $contract,
            $catalog,
            $this->billing->billingPageUrl($team, $kind->value),
            $this->billing->billingPageUrl($team, 'cancelled'),
        ));
    }
}
