<?php

namespace App\Modules\Billing\Services;

use App\Enums\ExternalServiceMode;
use App\Models\Team;
use App\Modules\Billing\Data\BillingDetailsData;
use App\Modules\Billing\Data\BillingPaymentMethodData;
use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\Enums\ContractKind;
use App\Modules\Billing\Enums\TeamPlan;
use App\Modules\Billing\Exceptions\BillingProviderException;
use App\Modules\Billing\Models\BillingContract;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Subscription;
use Stripe\Checkout\Session;
use Stripe\Exception\ApiErrorException;
use Stripe\TaxId;
use Throwable;

/**
 * Starts Stripe-hosted Checkout and Customer Portal sessions for a team.
 *
 * In mock mode nothing reaches Stripe: checkouts complete immediately with local
 * records, so the purchase flow can be tried end to end without Stripe keys.
 */
class StripeBillingClient
{
    private const EU_VAT_PREFIXES = ['AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'EL', 'ES', 'FI', 'FR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK', 'XI'];

    /** Countries whose tax depends on the state or address. */
    private const COUNTRIES_TAXED_BY_ADDRESS = ['CA', 'IN', 'US'];

    public function __construct(
        private TeamBilling $billing,
    ) {}

    public function catalog(bool $fresh = false): StripeCatalog
    {
        if (ExternalServiceMode::current()->usesMocks()) {
            return StripeCatalog::mock();
        }

        $load = function (): StripeCatalog {
            try {
                $prices = $this->callStripe(fn () => Cashier::stripe()->prices->all([
                    'active' => true, 'lookup_keys' => StripeCatalog::lookupKeys(), 'expand' => ['data.product'],
                ]));
            } catch (BillingProviderException $exception) {
                report($exception);
                throw new BillingProviderException('Stripe prices are unavailable. Please try again later.', null);
            }

            return StripeCatalog::fromPrices($prices->toArray()['data']);
        };

        $key = 'billing:catalog:2:'.hash('sha256', (string) config('cashier.secret'));
        if ($fresh) {
            Cache::forget($key);
            $catalog = $load();
            Cache::put($key, $catalog, 60);

            return $catalog;
        }

        return Cache::remember($key, 60, $load);
    }

    /**
     * The tax percentage a consumer in this country pays, or null where it depends on
     * the address. With Managed Payments, Stripe is the seller and has no API for its
     * rates, but a Checkout Session for a customer with a shipping country carries the
     * tax. The customer and session exist only for this and are removed at once. A country
     * for which Stripe returns no tax is not asked for again within the hour.
     */
    public function taxPercent(string $country): ?float
    {
        if (in_array($country, self::COUNTRIES_TAXED_BY_ADDRESS, true)) {
            return null;
        }

        $catalog = $this->catalog();
        if ($country === 'DE' || ExternalServiceMode::current()->usesMocks()) {
            return $catalog->vatBasisPoints / 100;
        }

        $key = "billing:tax:{$country}:".hash('sha256', (string) config('cashier.secret'));

        $percent = Cache::remember($key, static fn (float|false $percent) => $percent === false ? now()->addHour() : now()->addDay(), fn (): float|false => $this->lookUpTaxPercent($country, $catalog));

        return $percent !== false ? $percent : throw new BillingProviderException("Stripe returned no tax for {$country}.", null);
    }

    private function lookUpTaxPercent(string $country, StripeCatalog $catalog): float|false
    {
        $stripe = Cashier::stripe();
        $customer = $this->callStripe(fn () => $stripe->customers->create([
            'name' => 'Tax rate lookup',
            'shipping' => ['name' => 'Tax rate lookup', 'address' => ['country' => $country, 'line1' => '-']],
        ]));

        try {
            $net = $catalog->maximum;
            $sample = new BillingContract(['is_business' => false, 'currency' => (string) config('billing.currency'), 'price_cents' => $net]);
            $session = $this->callStripe(fn () => $stripe->checkout->sessions->create([
                'mode' => 'payment',
                'customer' => $customer->id,
                'success_url' => (string) config('app.frontend_url'),
                'line_items' => [$catalog->lineItem($sample)],
                ...$this->merchantOfRecordOptions(),
            ]));
            $this->callStripe(fn () => $stripe->checkout->sessions->expire($session->id));

            if (($session->automatic_tax->status ?? null) !== 'complete') {
                return false;
            }

            return round($session->total_details->amount_tax * 100 / $net, 3);
        } finally {
            try {
                $this->callStripe(fn () => $stripe->customers->delete($customer->id));
            } catch (BillingProviderException $exception) {
                report($exception);
            }
        }
    }

    /**
     * Sends the buyer to Stripe Checkout for the contract they confirmed in our app.
     * In mock mode the checkout completes at once through the same code that handles
     * Stripe's webhook, and the buyer lands on the success page.
     *
     * Credit bought while a plan runs is invoiced to the plan's buyer as Stripe has
     * them, including a name or VAT ID entered on Stripe's own pages.
     *
     * @return string The URL to send the customer to.
     */
    public function startCheckout(BillingContract $contract, StripeCatalog $catalog, string $successUrl, string $cancelUrl): string
    {
        /** @var Team $team */
        $team = $contract->team;

        $previous = $contract->kind === ContractKind::Plan ? $this->pendingPlan($team) : null;
        if ($previous?->stripe_checkout_session_id !== null) {
            abort_if(ExternalServiceMode::current()->usesMocks(), 409, 'A Stripe checkout is pending.');
            $session = $this->callStripe(fn () => $team->stripe()->checkout->sessions->retrieve($previous->stripe_checkout_session_id));
            abort_unless($session->id === $previous->stripe_checkout_session_id && $session->customer === $team->stripe_id, 409, 'Cannot verify the pending checkout.');
            if ($session->status === 'open') {
                if ($previous->matchesOrder($contract) && $this->customerMatches($team, $contract)) {
                    return $this->checkoutUrl($session);
                }

                $this->expireCheckout($team, $session);
            } else {
                abort_unless($session->status === 'expired' || $this->unpaidPlanEnded($team, $session), 409, 'Another plan checkout is pending.');
            }
        } elseif ($previous?->matchesOrder($contract)) {
            $contract = $previous;
        }

        $keepsPlanBuyer = $contract->kind === ContractKind::Credit && $team->hasStripeId() && $this->runningSubscriptions($team)->exists();
        if (! $keepsPlanBuyer && ! ExternalServiceMode::current()->usesMocks()) {
            $name = $this->invoiceName($team, $contract->company_name);
            $isNew = ! $team->hasStripeId();
            $customer = $this->callStripe(fn () => $team->createOrGetStripeCustomer([
                'name' => $name,
                'metadata' => ['team' => $team->public_id],
            ], ['idempotency_key' => 'customer-'.$team->public_id]));
            $this->syncCustomer($team, $name, $contract->vat_id, $isNew || ($customer->name ?? null) === $name);
        }

        $contract->save();
        $successUrl .= '&order='.$contract->number;
        if (! $keepsPlanBuyer) {
            $this->billing->saveBillingDetails($team, $contract->company_name, $contract->vat_id);
        }

        if (ExternalServiceMode::current()->usesMocks()) {
            $this->completeMockCheckout($team, $contract);

            return $successUrl;
        }

        $metadata = [
            'contract' => $contract->number,
            ...$this->businessMetadata($contract),
        ];
        $options = [
            'client_reference_id' => $team->public_id,
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'metadata' => $metadata,
            'locale' => $contract->locale,
            ...$this->merchantOfRecordOptions(),
        ];

        if ($contract->kind === ContractKind::Plan) {
            $options['mode'] = 'subscription';
            $options['subscription_data'] = ['metadata' => ['type' => TeamBilling::SUBSCRIPTION_TYPE, 'contract' => $contract->number, 'is_on_session_checkout' => 'true']];
        } else {
            $options['mode'] = 'payment';
            $submitType = config('billing.stripe.payment_submit_type');
            if (is_string($submitType) && $submitType !== '') {
                $options['submit_type'] = $submitType;
            }
            $options['payment_intent_data'] = ['metadata' => ['contract' => $contract->number]];
        }

        $options['customer'] = $team->stripe_id;
        $options['line_items'] = [$catalog->lineItem($contract)];
        $session = $this->callStripe(fn () => $team->stripe()->checkout->sessions->create($options, ['idempotency_key' => 'checkout-'.$contract->number]));
        $contract->forceFill(['stripe_checkout_session_id' => $session->id])->save();

        return $this->checkoutUrl($session);
    }

    /**
     * What Stripe puts on the team's next invoice and charges for its plan. Buyers can
     * also enter these on Stripe's own pages, so Stripe's customer decides, not what we
     * saved. A name without a business name can be the cardholder's, which is no company.
     */
    public function billingDetails(Team $team): BillingDetailsData
    {
        if (ExternalServiceMode::current()->usesMocks() || ! $team->hasStripeId()) {
            return new BillingDetailsData($team->billing_company_name, $team->billing_vat_id, $this->invoiceName($team, $team->billing_company_name), $team->stripeEmail(), null, $team->billing_country, null);
        }

        $customer = $this->callStripe(fn () => $team->asStripeCustomer(['tax_ids', 'invoice_settings.default_payment_method', 'subscriptions.data.default_payment_method']))->toArray();
        $name = $customer['name'] ?? $team->name;
        $businessName = $customer['business_name'] ?? null;
        $isCompany = $businessName !== null && ($businessName === $name || $name !== $team->name);
        $address = $customer['address'] ?? [];
        $lines = array_filter([
            $address['line1'] ?? null,
            $address['line2'] ?? null,
            trim(($address['postal_code'] ?? '').' '.($address['city'] ?? '')),
            $address['state'] ?? null,
        ]);
        $method = $customer['subscriptions']['data'][0]['default_payment_method'] ?? $customer['invoice_settings']['default_payment_method'] ?? null;

        return new BillingDetailsData(
            company_name: $isCompany ? $name : $team->billing_company_name,
            vat_id: $customer['tax_ids']['data'][0]['value'] ?? null,
            invoice_name: $name,
            email: $customer['email'] ?? null,
            address: $lines === [] ? null : implode(', ', $lines),
            country: $address['country'] ?? null,
            payment_method: $method === null ? null : new BillingPaymentMethodData(
                type: $method['type'],
                brand: $method['card']['brand'] ?? null,
                last4: $method['card']['last4'] ?? null,
                exp_month: $method['card']['exp_month'] ?? null,
                exp_year: $method['card']['exp_year'] ?? null,
            ),
        );
    }

    /**
     * Changes the company and VAT ID on all future invoices, plan renewals included.
     * Contracts keep the details they were concluded with. The country only sets the
     * tax we show: Stripe takes the final one from the address given at checkout.
     *
     * Without a running plan, the change also closes open checkouts of another buyer.
     */
    public function updateBillingDetails(Team $team, ?string $companyName, ?string $vatId, ?string $country): BillingDetailsData
    {
        if ($vatId !== null && self::taxIdType($vatId) === null) {
            throw ValidationException::withMessages(['vat_id' => 'We cannot put VAT IDs of this country on invoices.']);
        }

        if ($team->hasStripeId() && ! ExternalServiceMode::current()->usesMocks()) {
            $name = $this->invoiceName($team, $companyName);
            $ids = $this->taxIds($team);
            $taxIdsMatch = $this->taxIdsMatch($ids, $vatId);
            if (! $this->runningSubscriptions($team)->exists()) {
                $this->prepareCustomerChange($team, $name, ! $taxIdsMatch);
            }
            if (! $taxIdsMatch) {
                $this->replaceTaxIds($team, $ids, $vatId);
            }
            $updated = $this->callStripe(fn () => $team->updateStripeCustomer(['name' => $name, 'business_name' => (string) $companyName]));
            abort_unless($updated->id === $team->stripe_id && ($updated->name ?? null) === $name, 409, 'Stripe did not confirm the billing name.');
        }

        $this->billing->saveBillingDetails($team, $companyName, $vatId, $country);

        return $this->billingDetails($team);
    }

    /**
     * The paid period a plan is in, and the payment that paid for it, which is
     * what a withdrawal or an early consumer cancellation refunds part of.
     *
     * @return array{starts_at: Carbon, ends_at: Carbon, paid_cents: int, currency: string, payment_intent: string|null}
     */
    public function currentPlanPeriod(Subscription $subscription, BillingContract $contract): array
    {
        if (ExternalServiceMode::current()->usesMocks()) {
            /** @var BillingInterval $interval */
            $interval = $contract->billing_interval;
            $startsAt = Carbon::instance($contract->concluded_at ?? $subscription->created_at ?? now());
            while ($interval->addTo($startsAt->copy())->lte(now())) {
                $startsAt = $interval->addTo($startsAt);
            }

            return [
                'starts_at' => $startsAt,
                'ends_at' => $interval->addTo($startsAt->copy()),
                'paid_cents' => $contract->price_cents + $this->mockVatCents($contract),
                'currency' => $contract->currency,
                'payment_intent' => 'pi_mock_'.$contract->number,
            ];
        }

        $stripeSubscription = $this->callStripe(fn () => $subscription->asStripeSubscription(['latest_invoice.payments']));
        $item = $stripeSubscription->items->data[0];
        $invoice = $stripeSubscription->latest_invoice;
        $paymentIntent = null;
        foreach ($invoice->payments->data ?? [] as $payment) {
            if (($payment->status ?? null) === 'paid' && is_string($payment->payment->payment_intent ?? null)) {
                $paymentIntent = $payment->payment->payment_intent;
            }
        }

        return [
            'starts_at' => Carbon::createFromTimestamp($item->current_period_start),
            'ends_at' => Carbon::createFromTimestamp($item->current_period_end),
            'paid_cents' => (int) ($invoice->amount_paid ?? 0),
            'currency' => strtolower((string) ($invoice->currency ?? $contract->currency)),
            'payment_intent' => $paymentIntent,
        ];
    }

    /**
     * Refunds part of a payment and returns the refund as Stripe reports it. Its
     * status is succeeded, pending, requires_action, failed or canceled; only
     * succeeded means the money went back.
     *
     * @return array{id: string, status: string}
     */
    public function refund(Team $team, string $paymentIntentId, int $cents, string $idempotencyKey): array
    {
        if (ExternalServiceMode::current()->usesMocks()) {
            return ['id' => 're_mock_'.substr(hash('sha256', $idempotencyKey), 0, 24), 'status' => 'succeeded'];
        }

        return $this->refundData($this->callStripe(fn () => $team->stripe()->refunds->create(
            ['payment_intent' => $paymentIntentId, 'amount' => $cents],
            ['idempotency_key' => $idempotencyKey],
        )));
    }

    /**
     * @return array{id: string, status: string}
     */
    public function retrieveRefund(Team $team, string $refundId): array
    {
        if (ExternalServiceMode::current()->usesMocks()) {
            return ['id' => $refundId, 'status' => 'succeeded'];
        }

        return $this->refundData($this->callStripe(fn () => $team->stripe()->refunds->retrieve($refundId)));
    }

    /**
     * The payment intents that paid an invoice, for webhook payloads that do not
     * include the invoice's payments.
     *
     * @return list<string>
     */
    public function paidInvoicePaymentIntents(string $invoiceId): array
    {
        if (ExternalServiceMode::current()->usesMocks()) {
            return [];
        }

        $payments = $this->callStripe(fn () => Cashier::stripe()->invoicePayments->all(['invoice' => $invoiceId, 'status' => 'paid']));
        $intents = [];
        foreach ($payments->data ?? [] as $payment) {
            if (is_string($payment->payment->payment_intent ?? null)) {
                $intents[] = $payment->payment->payment_intent;
            }
        }

        return $intents;
    }

    /**
     * @return array{id: string, status: string}
     */
    private function refundData(mixed $refund): array
    {
        $id = $refund->id ?? null;
        $status = $refund->status ?? null;

        if (! is_string($id) || ! is_string($status)) {
            throw new BillingProviderException('Stripe returned a refund without an ID or status.', null);
        }

        return ['id' => $id, 'status' => $status];
    }

    /**
     * Stripe's page for the invoice of a credit purchase, or for the latest one of a plan.
     * Stripe lets these links expire, so they are never stored. A renewal's invoice has no
     * page while it is a draft, so the one before it is used then, as for one we voided.
     */
    public function invoiceUrl(BillingContract $contract, string $mockUrl): ?string
    {
        if (ExternalServiceMode::current()->usesMocks()) {
            return $mockUrl;
        }

        $invoices = $contract->kind === ContractKind::Plan
            ? $this->callStripe(fn () => Cashier::stripe()->invoices->all(['subscription' => $contract->stripe_subscription_id, 'limit' => 3]))->data
            : [$this->callStripe(fn () => Cashier::stripe()->checkout->sessions->retrieve((string) $contract->stripe_checkout_session_id, ['expand' => ['invoice']]))->invoice];

        return collect($invoices)->where('status', '!=', 'void')->pluck('hosted_invoice_url')->filter()->first();
    }

    /**
     * @return string The Stripe Customer Portal URL, where owners change their card
     *                and download invoices.
     */
    public function portalUrl(Team $team, string $returnUrl): string
    {
        if (ExternalServiceMode::current()->usesMocks()) {
            return $returnUrl;
        }

        $configuration = config('billing.stripe.portal_configuration');
        $options = filled($configuration) ? ['configuration' => $configuration] : [];

        return $this->callStripe(fn () => $team->billingPortalUrl($returnUrl, $options));
    }

    /**
     * Cancels at the end of the paid period; the team keeps the Cloud plan until then.
     */
    public function cancelSubscription(Team $team): void
    {
        $subscription = $this->billing->subscription($team);

        if ($subscription === null) {
            return;
        }

        if (ExternalServiceMode::current()->usesMocks()) {
            $yearly = str_ends_with((string) $subscription->stripe_price, BillingInterval::Yearly->value);
            $subscription->forceFill(['ends_at' => $yearly ? now()->addYear() : now()->addMonth()])->save();

            return;
        }

        $this->callStripe(fn () => $subscription->cancel());
    }

    /**
     * Ends the plan at the given date without a prorated invoice credit; any refund
     * for the prepaid time after it is issued separately.
     */
    public function cancelSubscriptionAt(Subscription $subscription, Carbon $endsAt): void
    {
        if (ExternalServiceMode::current()->usesMocks()) {
            $subscription->forceFill(['ends_at' => $endsAt])->save();

            return;
        }

        $this->callStripe(fn () => $subscription->noProrate()->cancelAt($endsAt));
    }

    public function cancelSubscriptionNow(Subscription $subscription, string $idempotencyKey): void
    {
        if (ExternalServiceMode::current()->usesMocks()) {
            $subscription->markAsCanceled();

            return;
        }

        /** @var Team $team */
        $team = $subscription->owner;
        $cancelled = $this->callStripe(fn () => $team->stripe()->subscriptions->cancel(
            (string) $subscription->getAttribute('stripe_id'),
            ['prorate' => false],
            ['idempotency_key' => $idempotencyKey],
        ));

        if (($cancelled->status ?? null) !== 'canceled') {
            throw new BillingProviderException('Stripe did not confirm that the subscription is cancelled.', null);
        }

        $subscription->markAsCanceled();
    }

    /**
     * Writes off what an ended subscription left unpaid. Stripe stops collecting such
     * invoices but keeps them payable, and paying one would not bring the plan back.
     */
    public function voidOpenInvoices(Subscription $subscription): void
    {
        if (ExternalServiceMode::current()->usesMocks()) {
            return;
        }

        $stripe = Cashier::stripe();
        $invoices = $this->callStripe(fn () => $stripe->invoices->all(['subscription' => $subscription->getAttribute('stripe_id'), 'status' => 'open', 'limit' => 100]));
        foreach ($invoices->data as $invoice) {
            $this->callStripe(fn () => $stripe->invoices->voidInvoice($invoice->id));
        }
    }

    /**
     * Undoes a cancellation before the paid period ends. Returns whether Stripe
     * resumed it; a subscription that is not cancelled, or already over, is not.
     */
    public function resumeSubscription(Team $team): bool
    {
        $subscription = $this->billing->subscription($team);

        if ($subscription === null || ! $subscription->onGracePeriod()) {
            return false;
        }

        if (ExternalServiceMode::current()->usesMocks()) {
            $subscription->forceFill(['ends_at' => null])->save();

            return true;
        }

        $this->callStripe(fn () => $subscription->resume());

        return $subscription->refresh()->ends_at === null;
    }

    /**
     * Whether Stripe knows a subscription of the team that has not ended, including one
     * whose webhook has not arrived yet.
     */
    public function hasUnendedSubscription(Team $team): bool
    {
        if (! $team->hasStripeId() || ExternalServiceMode::current()->usesMocks()) {
            return false;
        }

        $subscriptions = $this->callStripe(fn () => $team->stripe()->subscriptions->all(['customer' => (string) $team->stripe_id, 'limit' => 100]));

        return $subscriptions->has_more
            || array_any($subscriptions->data, fn ($subscription): bool => ! in_array($subscription->status, TeamBilling::ENDED_STATUSES, true));
    }

    /**
     * Whether the team could still pay, or has paid without the webhook having arrived.
     * A delayed payment such as SEPA debit settles within two weeks; older checkouts
     * that never concluded were abandoned.
     */
    public function hasUnsettledCheckout(Team $team): bool
    {
        if (! $team->hasStripeId() || ExternalServiceMode::current()->usesMocks()) {
            return false;
        }

        $open = $this->callStripe(fn () => $team->stripe()->checkout->sessions->all(['customer' => (string) $team->stripe_id, 'status' => 'open', 'limit' => 1]));
        if ($open->data !== []) {
            return true;
        }

        return BillingContract::query()
            ->where('team_id', $team->id)
            ->whereNull('concluded_at')
            ->whereNotNull('stripe_checkout_session_id')
            ->where('created_at', '>=', now()->subDays(30))
            ->pluck('stripe_checkout_session_id')
            ->contains(fn (string $sessionId): bool => $this->checkoutMayStillBePaid($team, $sessionId));
    }

    private function checkoutMayStillBePaid(Team $team, string $sessionId): bool
    {
        $session = $this->callStripe(fn () => $team->stripe()->checkout->sessions->retrieve($sessionId));
        if ($session->status === 'expired') {
            return false;
        }
        if ($session->status !== 'complete' || $session->payment_status === 'paid') {
            return true;
        }
        if ($session->mode === 'subscription') {
            return ! $this->unpaidPlanEnded($team, $session);
        }
        if (! is_string($session->payment_intent)) {
            return true;
        }

        $payment = $this->callStripe(fn () => $team->stripe()->paymentIntents->retrieve($session->payment_intent));

        return ! in_array($payment->status, ['canceled', 'requires_payment_method'], true);
    }

    private function expireCheckout(Team $team, Session $session): void
    {
        try {
            $expired = $this->callStripe(fn () => $team->stripe()->checkout->sessions->expire($session->id));
        } catch (BillingProviderException $exception) {
            if ($exception->stripeStatus !== 400) {
                throw $exception;
            }

            $expired = $this->callStripe(fn () => $team->stripe()->checkout->sessions->retrieve($session->id));
        }

        abort_unless($expired->id === $session->id && $expired->customer === $team->stripe_id && $expired->status === 'expired', 409, 'Stripe did not confirm checkout expiry.');
    }

    /**
     * Checkout completion and Cashier's subscription webhook can arrive in either
     * order. A concluded plan cannot be replaced until its subscription has ended; one
     * still unpaid after the grace period is ended here, before Stripe gives up on it.
     */
    private function pendingPlan(Team $team): ?BillingContract
    {
        $previous = BillingContract::query()->where('team_id', $team->id)->where('kind', ContractKind::Plan)->latest('id')->first();
        if ($previous === null || $previous->concluded_at === null) {
            return $previous;
        }

        $subscription = $team->subscriptions()->where('stripe_id', $previous->stripe_subscription_id)->first();
        if ($subscription instanceof Subscription && $this->billing->isFailedPayment($subscription) && ! $subscription->ended() && $this->billing->plan($team) === TeamPlan::Free) {
            $this->endUnpaidPlan($team, $subscription, $previous);
        }
        abort_unless($subscription instanceof Subscription && $subscription->ended(), 409, 'The previous subscription is still running or syncing.');

        return null;
    }

    /**
     * Stripe is asked first, because the open invoice may have been paid just now.
     * Stripe reports our cancellation as requested, so the real reason is kept here.
     */
    private function endUnpaidPlan(Team $team, Subscription $subscription, BillingContract $contract): void
    {
        if (! ExternalServiceMode::current()->usesMocks()) {
            $current = $this->callStripe(fn () => $team->stripe()->subscriptions->retrieve((string) $subscription->getAttribute('stripe_id')));
            abort_unless(in_array($current->status, ['past_due', 'unpaid'], true), 409, 'Your previous plan has just changed at Stripe. Reload the page in a moment.');
        }

        $this->cancelSubscriptionNow($subscription, 'end-unpaid-'.$contract->number);
        $subscription->forceFill(['cancellation_reason' => 'payment_failed'])->save();
        $contract->forceFill(['ends_at' => now()])->save();
        $this->voidOpenInvoices($subscription);
    }

    /** A delayed payment can fail after Checkout closes. Never replace a subscription Stripe could still collect. */
    private function unpaidPlanEnded(Team $team, Session $session): bool
    {
        if ($session->status !== 'complete' || ($session->payment_status ?? null) !== 'unpaid' || $session->customer !== $team->stripe_id
            || $session->mode !== 'subscription' || ! is_string($session->subscription)) {
            return false;
        }

        $subscription = $this->callStripe(fn () => $team->stripe()->subscriptions->retrieve($session->subscription));

        return $subscription->id === $session->subscription && $subscription->customer === $team->stripe_id
            && in_array($subscription->status, ['canceled', 'incomplete_expired'], true);
    }

    private function checkoutUrl(Session $session): string
    {
        return $session->url
            ?? throw new BillingProviderException('Stripe returned a Checkout Session without a URL.', null);
    }

    /**
     * The business details the buyer gave, for reference in the Stripe dashboard.
     *
     * @return array<string, string>
     */
    private function businessMetadata(BillingContract $contract): array
    {
        return array_filter([
            'company_name' => (string) $contract->company_name,
            'vat_id' => (string) $contract->vat_id,
        ], fn (string $value): bool => $value !== '');
    }

    /** @return list<TaxId> */
    private function taxIds(Team $team): array
    {
        $ids = $this->callStripe(fn () => $team->stripe()->customers->allTaxIds((string) $team->stripe_id, ['limit' => 100]));
        abort_if($ids->has_more || array_any($ids->data, fn (TaxId $id): bool => $id->type !== self::taxIdType($id->value)), 409, 'Please contact support to review the billing account tax IDs.');

        return array_values($ids->data);
    }

    /** @param list<TaxId> $ids */
    private function taxIdsMatch(array $ids, ?string $vatId): bool
    {
        $type = $vatId === null ? null : self::taxIdType($vatId);

        return $type === null ? $ids === [] : count($ids) === 1 && $ids[0]->type === $type && $ids[0]->value === $vatId;
    }

    /** Stripe prints the customer's name on invoices: the company, or the team for buyers who gave none. */
    private function invoiceName(Team $team, ?string $companyName): string
    {
        return $companyName ?? $team->name;
    }

    private function customerMatches(Team $team, BillingContract $contract): bool
    {
        $customer = $this->callStripe(fn () => $team->asStripeCustomer());

        return ($customer->name ?? null) === $this->invoiceName($team, $contract->company_name)
            && $this->taxIdsMatch($this->taxIds($team), $contract->vat_id);
    }

    /**
     * Stripe takes the name and tax IDs of every invoice, renewals included, from the
     * shared customer. They only change once no other buyer's order can use them.
     */
    private function syncCustomer(Team $team, string $name, ?string $vatId, bool $nameMatches): void
    {
        $this->ensureRunningSubscriptionsKeepName($team, $name);
        $ids = $this->taxIds($team);
        $taxIdsMatch = $this->taxIdsMatch($ids, $vatId);
        if ($nameMatches && $taxIdsMatch) {
            return;
        }

        $this->prepareCustomerChange($team, $name, ! $taxIdsMatch);
        if (! $taxIdsMatch) {
            $this->replaceTaxIds($team, $ids, $vatId);
        }
        if (! $nameMatches) {
            $updated = $this->callStripe(fn () => $team->updateStripeCustomer(['name' => $name]));
            abort_unless($updated->id === $team->stripe_id && ($updated->name ?? null) === $name, 409, 'Stripe did not confirm the billing name.');
        }
    }

    /**
     * A subscription belongs to the buyer of its contract. Until checkout completion
     * links the two, the team's saved billing details name that buyer.
     */
    private function ensureRunningSubscriptionsKeepName(Team $team, string $name): void
    {
        $stripeIds = $this->runningSubscriptions($team)->pluck('stripe_id');
        $contracts = BillingContract::query()->where('team_id', $team->id)->whereIn('stripe_subscription_id', $stripeIds)->get()->keyBy('stripe_subscription_id');
        foreach ($stripeIds as $stripeId) {
            $contract = $contracts->get($stripeId);
            $companyName = $contract === null ? $team->billing_company_name : $contract->company_name;
            abort_if($this->invoiceName($team, $companyName) !== $name, 409, 'Use the company name of the current subscription.');
        }
    }

    /** @return HasMany<Subscription, Team> */
    private function runningSubscriptions(Team $team): HasMany
    {
        return $team->subscriptions()->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }

    /**
     * Closes open orders the change would affect, then checks Stripe for plans whose
     * webhook has not arrived yet. A new name alone, such as after renaming the team,
     * leaves orders and plans of the same buyer untouched.
     */
    private function prepareCustomerChange(Team $team, string $name, bool $taxIdsChange): void
    {
        abort_if($taxIdsChange && $this->runningSubscriptions($team)->exists(), 409, 'Use the VAT ID of the current subscription.');

        $customer = (string) $team->stripe_id;
        $open = $this->callStripe(fn () => $team->stripe()->checkout->sessions->all(['customer' => $customer, 'status' => 'open', 'limit' => 100]));
        $pending = BillingContract::query()->where('team_id', $team->id)->whereNull('concluded_at')
            ->whereIn('stripe_checkout_session_id', array_column($open->data, 'id'))->get()->keyBy('stripe_checkout_session_id');
        abort_if($open->has_more || $pending->count() !== count($open->data), 409, 'Another checkout is pending.');
        foreach ($open->data as $session) {
            abort_unless($session->customer === $customer && $session->status === 'open', 409, 'Cannot verify the pending checkout.');
            if ($taxIdsChange || $this->invoiceName($team, $pending[$session->id]->company_name) !== $name) {
                $this->expireCheckout($team, $session);
            }
        }

        $subscriptions = $this->callStripe(fn () => $team->stripe()->subscriptions->all(['customer' => $customer, 'limit' => 100]));
        abort_if($taxIdsChange && $subscriptions->data !== [], 409, 'Use the VAT ID of the current subscription.');
        abort_if($subscriptions->has_more, 409, 'Please contact support to review the subscriptions of the billing account.');
        $verified = $this->runningSubscriptions($team)->pluck('stripe_id');
        foreach ($subscriptions->data as $subscription) {
            if ($verified->contains($subscription->id)) {
                continue;
            }
            $contract = BillingContract::query()->where('team_id', $team->id)->where('number', $subscription->metadata['contract'] ?? null)->first();
            abort_unless($contract !== null && $this->invoiceName($team, $contract->company_name) === $name, 409, 'Use the company name of the current subscription.');
        }
    }

    /**
     * Adds the new tax ID before removing others, so one Stripe rejects costs nothing.
     *
     * @param  list<TaxId>  $ids
     */
    private function replaceTaxIds(Team $team, array $ids, ?string $vatId): void
    {
        $type = $vatId === null ? null : self::taxIdType($vatId);
        $known = array_find($ids, fn (TaxId $id): bool => $id->type === $type && $id->value === $vatId);

        if ($known === null && $type !== null) {
            try {
                $this->callStripe(fn () => $team->createTaxId($type, $vatId));
            } catch (BillingProviderException $exception) {
                if ($exception->isRejection()) {
                    throw ValidationException::withMessages(['vat_id' => 'Stripe did not accept this VAT ID. Check it or leave it empty.']);
                }

                throw $exception;
            }
        }

        foreach ($ids as $id) {
            if ($id === $known) {
                continue;
            }
            $deleted = $this->callStripe(fn () => $team->stripe()->customers->deleteTaxId((string) $team->stripe_id, $id->id));
            abort_unless($deleted->id === $id->id && ($deleted->toArray()['deleted'] ?? false) === true, 409, 'Stripe did not confirm tax ID removal.');
        }
    }

    /**
     * Stripe's tax ID type for a VAT ID with its country prefix, or null for
     * countries Stripe has no VAT ID type for here.
     */
    public static function taxIdType(string $vatId): ?string
    {
        $country = substr($vatId, 0, 2);

        return match (true) {
            in_array($country, self::EU_VAT_PREFIXES, true) => 'eu_vat',
            $country === 'GB' => 'gb_vat',
            $country === 'CH' => 'ch_vat',
            $country === 'NO' => 'no_vat',
            default => null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function merchantOfRecordOptions(): array
    {
        return config('billing.stripe.managed_payments')
            ? ['managed_payments' => ['enabled' => true]]
            : [];
    }

    private function mockVatCents(BillingContract $contract): int
    {
        if ($contract->is_business && $contract->vat_id !== null && ! str_starts_with($contract->vat_id, 'DE')) {
            return 0;
        }

        return (int) round($contract->price_cents * StripeCatalog::mock()->vatBasisPoints / 10000);
    }

    /**
     * Plays the part of Stripe Checkout and its webhook: creates what Stripe would
     * create, then completes the contract through the webhook's code.
     */
    private function completeMockCheckout(Team $team, BillingContract $contract): void
    {
        if (! $team->hasStripeId()) {
            $team->forceFill(['stripe_id' => 'cus_mock_'.Str::random(14)])->save();
        }

        $tax = $this->mockVatCents($contract);
        $session = [
            'id' => 'cs_mock_'.Str::random(24),
            'customer' => $team->stripe_id,
            'payment_status' => 'paid',
            'currency' => $contract->currency,
            'amount_subtotal' => $contract->price_cents,
            'amount_total' => $contract->price_cents + $tax,
            'total_details' => ['amount_tax' => $tax],
            'metadata' => ['contract' => $contract->number],
        ];

        if ($contract->kind === ContractKind::Plan) {
            $subscription = $team->subscriptions()->create([
                'type' => TeamBilling::SUBSCRIPTION_TYPE,
                'stripe_id' => 'sub_mock_'.Str::random(14),
                'stripe_status' => 'active',
                'stripe_price' => 'price_mock_cloud_'.$contract->billing_interval?->value,
            ]);
            $session['mode'] = 'subscription';
            $session['subscription'] = $subscription->getAttribute('stripe_id');
        } else {
            $session['mode'] = 'payment';
            $session['payment_intent'] = 'pi_mock_'.Str::random(24);
        }

        $contract->forceFill(['stripe_checkout_session_id' => $session['id']])->save();
        app(BillingContracts::class)->completeCheckout($session);
    }

    /**
     * Retries outages and rate limits with exponential backoff; rejections fail at once.
     *
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     */
    private function callStripe(callable $call): mixed
    {
        try {
            return retry(
                (int) config('billing.stripe.retry_times'),
                $call,
                fn (int $attempt): int => (int) config('billing.stripe.retry_base_delay_ms') * 2 ** ($attempt - 1),
                fn (Throwable $exception): bool => $exception instanceof ApiErrorException && $this->isRetryable($exception),
            );
        } catch (ApiErrorException $exception) {
            throw BillingProviderException::fromStripe($exception);
        }
    }

    private function isRetryable(ApiErrorException $exception): bool
    {
        $status = $exception->getHttpStatus();

        return $status === null || $status === 429 || $status >= 500;
    }
}
