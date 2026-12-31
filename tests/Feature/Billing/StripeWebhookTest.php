<?php

use App\Models\Team;
use App\Models\User;
use App\Modules\AiUsage\Contracts\AiSpendGate;
use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\Enums\ContractKind;
use App\Modules\Billing\Enums\CreditTransactionType;
use App\Modules\Billing\Enums\TeamPlan;
use App\Modules\Billing\Exceptions\BillingProviderException;
use App\Modules\Billing\Jobs\SendPaymentFailureNotice;
use App\Modules\Billing\Mail\ContractConfirmationMail;
use App\Modules\Billing\Models\BillingContract;
use App\Modules\Billing\Models\CreditTransaction;
use App\Modules\Billing\Services\CreditLedger;
use App\Modules\Billing\Services\TeamBilling;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeStripeHttpClient;

uses(RefreshDatabase::class);

const WEBHOOK_SECRET = 'whsec_test_secret';

beforeEach(function () {
    config()->set('billing.enabled', true);
    config()->set('cashier.webhook.secret', WEBHOOK_SECRET);

    $this->team = Team::factory()->create();
    $this->team->forceFill(['stripe_id' => 'cus_team'])->save();
    $this->owner = User::factory()->asTeamOwner($this->team)->create(['email' => 'owner@acme.test']);
    app(CreditLedger::class)->grantStarterCredit($this->team);
});

afterEach(function () {
    Carbon::setTestNow();
    FakeStripeHttpClient::uninstall();
});

test('Cashier registers the signed billing endpoint for subscriptions, purchases, refunds and disputes', function (): void {
    expect(route('cashier.webhook', absolute: false))->toBe('/api/stripe/webhook')
        ->and(config('cashier.webhook.events'))->toContain(
            'customer.subscription.updated', 'checkout.session.completed', 'checkout.session.async_payment_succeeded',
            'invoice.paid', 'charge.refunded', 'charge.refund.updated', 'refund.updated', 'refund.failed',
            'charge.dispute.created', 'charge.dispute.updated', 'charge.dispute.closed',
            'charge.dispute.funds_withdrawn', 'charge.dispute.funds_reinstated',
        );
});

/**
 * @param  array<string, mixed>  $object
 */
function sendStripeEvent(string $type, array $object, ?string $secret = WEBHOOK_SECRET): TestResponse
{
    $payload = json_encode(['id' => 'evt_'.uniqid(), 'type' => $type, 'data' => ['object' => $object]], JSON_THROW_ON_ERROR);
    $timestamp = time();
    $signature = hash_hmac('sha256', "{$timestamp}.{$payload}", $secret ?? '');

    return test()->call('POST', '/api/stripe/webhook', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
    ], $payload);
}

/**
 * A completed checkout of €25 plus €4.75 VAT, for the given contract.
 *
 * @return array<string, mixed>
 */
function paidCreditSession(string $contract, string $id = 'cs_paid', string $status = 'paid'): array
{
    return [
        'id' => $id,
        'object' => 'checkout.session',
        'customer' => 'cus_team',
        'mode' => 'payment',
        'payment_intent' => 'pi_123',
        'payment_status' => $status,
        'currency' => 'eur',
        'amount_subtotal' => 2500,
        'amount_total' => 2975,
        'total_details' => ['amount_tax' => 475],
        'metadata' => ['contract' => $contract],
    ];
}

/**
 * @return array<string, mixed>
 */
function stripeSubscription(string $status): array
{
    return [
        'id' => 'sub_123',
        'object' => 'subscription',
        'customer' => 'cus_team',
        'status' => $status,
        'metadata' => ['type' => 'default'],
        'cancel_at_period_end' => false,
        'items' => ['data' => [['id' => 'si_1', 'price' => ['id' => 'price_cloud', 'product' => 'prod_cloud'], 'quantity' => 1]]],
    ];
}

test('a paid credit checkout concludes the contract, adds the net credit once and confirms it once', function () {
    Mail::fake();
    $contract = BillingContract::factory()->create(['team_id' => $this->team->id, 'buyer_email' => 'buyer@acme.test', 'stripe_checkout_session_id' => 'cs_paid']);

    sendStripeEvent('checkout.session.completed', paidCreditSession($contract->number))->assertOk();
    sendStripeEvent('checkout.session.completed', paidCreditSession($contract->number))->assertOk();

    $purchase = $this->team->creditTransactions()->where('type', CreditTransactionType::Purchase)->sole();
    expect($purchase->amount_usd_micros)->toBe(25_000_000)
        ->and($purchase->paid_cents)->toBe(2975)
        ->and($purchase->stripe_checkout_session_id)->toBe('cs_paid')
        ->and($purchase->stripe_payment_intent_id)->toBe('pi_123')
        ->and($contract->fresh()->concluded_at)->not->toBeNull()
        ->and($contract->fresh()->stripe_payment_intent_id)->toBe('pi_123');
    Mail::assertSent(ContractConfirmationMail::class, 1);
    Mail::assertSent(ContractConfirmationMail::class, fn (ContractConfirmationMail $mail) => $mail->hasTo('buyer@acme.test'));
});

test('a top-up credits the dollars ordered, whatever VAT stripe added and whatever currency the buyer saw', function (array $charge, int $paidCents, string $charged) {
    Mail::fake();
    $contract = BillingContract::factory()->create(['team_id' => $this->team->id, 'price_cents' => 1000, 'stripe_checkout_session_id' => 'cs_paid']);

    sendStripeEvent('checkout.session.completed', $charge + paidCreditSession($contract->number))->assertOk();

    expect($this->team->creditTransactions()->where('type', CreditTransactionType::Purchase)->sole())
        ->amount_usd_micros->toBe(10_000_000)
        ->paid_cents->toBe($paidCents)
        ->paid_currency->toBe('eur');
    Mail::assertSent(ContractConfirmationMail::class, fn (ContractConfirmationMail $mail) => str_contains($mail->render(), 'Prepaid AI credit of $10.00')
        && str_contains($mail->render(), '€10.00 plus VAT, one-time payment. '.$charged));
})->with([
    'German consumer, 19% VAT' => [['amount_subtotal' => 1000, 'amount_total' => 1190, 'total_details' => ['amount_tax' => 190]], 1190, 'Charged: €11.90 including €1.90 VAT.'],
    'Austrian consumer, 20% VAT' => [['amount_subtotal' => 1000, 'amount_total' => 1200, 'total_details' => ['amount_tax' => 200]], 1200, 'Charged: €12.00 including €2.00 VAT.'],
    'business under reverse charge' => [['amount_subtotal' => 1000, 'amount_total' => 1000, 'total_details' => ['amount_tax' => 0]], 1000, 'Charged: €10.00 including €0.00 VAT.'],
    'shown in US dollars through adaptive pricing (Stripe keeps the session in euros)' => [[
        'amount_subtotal' => 1000, 'amount_total' => 1190, 'total_details' => ['amount_tax' => 190], 'currency_conversion' => null,
        'presentment_details' => ['presentment_amount' => 1392, 'presentment_currency' => 'usd'],
    ], 1190, 'Charged: €11.90 including €1.90 VAT. You paid $13.92, converted by Stripe at its own exchange rate.'],
]);

test('a different net amount is reported and never credits more than the contract', function (array $charge, int $creditUsdMicros) {
    Mail::fake();
    Exceptions::fake();
    $contract = BillingContract::factory()->create(['team_id' => $this->team->id, 'price_cents' => 1000, 'stripe_checkout_session_id' => 'cs_paid']);

    sendStripeEvent('checkout.session.completed', $charge + paidCreditSession($contract->number))->assertOk();

    expect($this->team->creditTransactions()->where('type', CreditTransactionType::Purchase)->sole()->amount_usd_micros)->toBe($creditUsdMicros);
    Exceptions::assertReported(fn (BillingProviderException $exception) => str_contains($exception->getMessage(), $contract->number));
})->with([
    'less net than contracted' => [['amount_subtotal' => 900, 'amount_total' => 1071, 'total_details' => ['amount_tax' => 171]], 9_000_000],
    'more net than contracted' => [['amount_subtotal' => 1100, 'amount_total' => 1309, 'total_details' => ['amount_tax' => 209]], 10_000_000],
    'discount before VAT' => [['amount_subtotal' => 1000, 'amount_total' => 952, 'total_details' => ['amount_tax' => 152, 'amount_discount' => 200]], 8_000_000],
]);

test('only an issued paid credit session with consistent totals can fulfill the order', function (array $changes, string $event) {
    Mail::fake();
    Exceptions::fake();
    $contract = BillingContract::factory()->create(['team_id' => $this->team->id, 'stripe_checkout_session_id' => 'cs_paid']);

    sendStripeEvent($event, $changes + paidCreditSession($contract->number))->assertOk();

    expect($contract->refresh()->concluded_at)->toBeNull()
        ->and($contract->stripe_checkout_session_id)->toBe('cs_paid')
        ->and($this->team->creditTransactions()->where('type', CreditTransactionType::Purchase)->exists())->toBeFalse();
    Mail::assertNothingSent();
})->with([
    'unrelated session' => [['id' => 'cs_other']],
    'wrong customer' => [['customer' => 'cus_other']],
    'wrong mode' => [['mode' => 'subscription']],
    'no intent' => [['payment_intent' => null]],
    'empty intent' => [['payment_intent' => '']],
    'free checkout' => [['payment_status' => 'no_payment_required']],
    'missing total' => [['amount_total' => null]],
    'missing subtotal' => [['amount_subtotal' => null]],
    'missing VAT' => [['total_details' => []]],
    'unexplained shortfall' => [['amount_total' => 2100]],
    'negative tax' => [['total_details' => ['amount_tax' => -475]]],
    'no net paid' => [['amount_total' => 0, 'total_details' => ['amount_tax' => 0, 'amount_discount' => 2500]]],
    'another currency' => [['currency' => 'usd']],
])->with(['checkout.session.completed', 'checkout.session.async_payment_succeeded']);

test('metadata alone cannot bind an unissued order to a session', function () {
    Mail::fake();
    $contract = BillingContract::factory()->create(['team_id' => $this->team->id]);
    sendStripeEvent('checkout.session.completed', paidCreditSession($contract->number))->assertOk();
    expect($contract->refresh()->concluded_at)->toBeNull()->and($contract->stripe_checkout_session_id)->toBeNull();
    Mail::assertNothingSent();
});

test('a delayed payment is credited only when stripe reports it succeeded', function () {
    Mail::fake();
    $contract = BillingContract::factory()->create(['team_id' => $this->team->id, 'stripe_checkout_session_id' => 'cs_sepa']);

    sendStripeEvent('checkout.session.completed', paidCreditSession($contract->number, 'cs_sepa', 'unpaid'))->assertOk();
    expect($this->team->creditTransactions()->where('type', CreditTransactionType::Purchase)->count())->toBe(0)
        ->and($contract->fresh()->concluded_at)->toBeNull();

    sendStripeEvent('checkout.session.async_payment_succeeded', paidCreditSession($contract->number, 'cs_sepa'))->assertOk();
    expect($this->team->creditTransactions()->where('type', CreditTransactionType::Purchase)->count())->toBe(1);
});

test('a paid plan checkout confirms the actual VAT and total without adding credit', function (int $tax, string $charged) {
    Mail::fake();
    $contract = BillingContract::factory()->plan()->create(['team_id' => $this->team->id, 'stripe_checkout_session_id' => 'cs_paid']);

    $session = ['mode' => 'subscription', 'subscription' => 'sub_123', 'payment_intent' => null,
        'amount_subtotal' => 900, 'amount_total' => 900 + $tax, 'total_details' => ['amount_tax' => $tax]] + paidCreditSession($contract->number);
    sendStripeEvent('checkout.session.completed', ['subscription' => null] + $session)->assertOk();
    sendStripeEvent('checkout.session.async_payment_succeeded', ['amount_total' => 899 + $tax, 'amount_subtotal' => 899] + $session)->assertOk();
    sendStripeEvent('checkout.session.completed', ['amount_total' => 900, 'total_details' => ['amount_tax' => 144]] + $session)->assertOk();
    expect($contract->refresh()->concluded_at)->toBeNull();
    sendStripeEvent('checkout.session.completed', $session)->assertOk();

    expect($contract->fresh()->stripe_subscription_id)->toBe('sub_123')
        ->and($contract->fresh()->concluded_at)->not->toBeNull()
        ->and($this->team->creditTransactions()->where('type', CreditTransactionType::Purchase)->count())->toBe(0);
    Mail::assertSent(ContractConfirmationMail::class, 1);
    Mail::assertSent(ContractConfirmationMail::class, fn (ContractConfirmationMail $mail) => str_contains($mail->render(), '€9.00 per month plus VAT, charged in advance. '.$charged));
})->with([
    [171, 'Charged: €10.71 including €1.71 VAT.'],
    [180, 'Charged: €10.80 including €1.80 VAT.'],
    [0, 'Charged: €9.00 including €0.00 VAT.'],
]);

test('checkout sessions for unknown contracts change nothing', function () {
    Mail::fake();
    sendStripeEvent('checkout.session.completed', paidCreditSession('CD-UNKNOWN'))->assertOk();
    sendStripeEvent('checkout.session.completed', ['metadata' => []] + paidCreditSession('CD-UNKNOWN'))->assertOk();

    expect($this->team->creditTransactions()->where('type', CreditTransactionType::Purchase)->count())->toBe(0);
    Mail::assertNothingSent();
});

test('webhooks with a wrong signature are rejected', function () {
    sendStripeEvent('checkout.session.completed', paidCreditSession('CD-ANY'), 'whsec_forged')->assertForbidden();

    expect($this->team->creditTransactions()->where('type', CreditTransactionType::Purchase)->count())->toBe(0);
});

test('webhooks are refused while no signing secret is configured', function () {
    config()->set('cashier.webhook.secret', null);

    sendStripeEvent('checkout.session.completed', paidCreditSession('CD-ANY'))->assertStatus(503);

    expect($this->team->creditTransactions()->where('type', CreditTransactionType::Purchase)->count())->toBe(0);
});

test('webhooks do not exist while billing is disabled', function () {
    config()->set('billing.enabled', false);

    sendStripeEvent('checkout.session.completed', paidCreditSession('CD-ANY'))->assertNotFound();
});

test('a mail outage does not start the payment grace period or suppress the retry', function () {
    sendStripeEvent('customer.subscription.created', stripeSubscription('active'))->assertOk();
    Carbon::setTestNow('2026-12-01 09:00:00');
    config(['mail.default' => 'missing-transport']);
    sendStripeEvent('customer.subscription.updated', stripeSubscription('past_due'))->assertStatus(500);
    $billing = app(TeamBilling::class);
    expect($billing->hasFailedPayment($this->team->fresh()))->toBeTrue()
        ->and($billing->failedPaymentDowngradeAt($this->team->fresh()))->toBeNull();

    $this->travel(2)->days();
    config(['mail.default' => 'array']);
    sendStripeEvent('customer.subscription.updated', stripeSubscription('past_due'))->assertOk();
    expect(Mail::mailer()->getSymfonyTransport()->messages())->toHaveCount(1);
    expect($billing->failedPaymentDowngradeAt($this->team->fresh())->toDateTimeString())->toBe('2026-12-17 09:00:00');
});

test('a queued notice retries a rejected handoff and skips recovered subscriptions', function () {
    Queue::fake([SendPaymentFailureNotice::class]);
    sendStripeEvent('customer.subscription.created', stripeSubscription('active'))->assertOk();
    sendStripeEvent('customer.subscription.updated', stripeSubscription('past_due'))->assertOk();
    $job = Queue::pushed(SendPaymentFailureNotice::class)->sole();
    $billing = app(TeamBilling::class);
    Event::listen(MessageSending::class, fn () => false);
    expect(fn () => $job->handle($billing))->toThrow(RuntimeException::class, 'Payment failure notice was not sent')
        ->and($billing->failedPaymentDowngradeAt($this->team->fresh()))->toBeNull();

    sendStripeEvent('customer.subscription.updated', stripeSubscription('active'))->assertOk();
    $job->handle($billing);
    expect(Mail::mailer()->getSymfonyTransport()->messages())->toBeEmpty();
});

test('a failed renewal pauses ai at once, emails the owner once and drops to free 14 days later', function () {
    $messages = Mail::mailer()->getSymfonyTransport()->messages();
    Carbon::setTestNow('2026-12-01 09:00:00');
    $billing = app(TeamBilling::class);
    $gate = app(AiSpendGate::class);

    sendStripeEvent('customer.subscription.created', stripeSubscription('active'))->assertOk();
    expect($billing->plan($this->team->fresh()))->toBe(TeamPlan::Cloud)
        ->and($gate->canSpend($this->team->fresh()))->toBeTrue();

    sendStripeEvent('customer.subscription.updated', stripeSubscription('past_due'))->assertOk();
    sendStripeEvent('customer.subscription.updated', stripeSubscription('past_due'))->assertOk();
    $notice = $messages->sole()->getOriginalMessage();
    expect($notice->getTo()[0]->getAddress())->toBe('owner@acme.test')
        ->and($notice->getHtmlBody())->toContain('Dec 15, 2026')
        ->and($billing->failedPaymentDowngradeAt($this->team->fresh())->toDateTimeString())->toBe('2026-12-15 09:00:00');
    expect($gate->canSpend($this->team->fresh()))->toBeFalse()
        ->and($billing->plan($this->team->fresh()))->toBe(TeamPlan::Cloud)
        ->and($billing->sourceKeyLimit($this->team->fresh()))->toBeNull();

    Carbon::setTestNow('2026-12-15 08:59:00');
    expect($billing->plan($this->team->fresh()))->toBe(TeamPlan::Cloud);
    Carbon::setTestNow('2026-12-15 09:00:01');
    expect($billing->plan($this->team->fresh()))->toBe(TeamPlan::Free)
        ->and($billing->sourceKeyLimit($this->team->fresh()))->toBe(1000);

    sendStripeEvent('customer.subscription.updated', stripeSubscription('active'))->assertOk();
    expect($billing->plan($this->team->fresh()))->toBe(TeamPlan::Cloud)
        ->and($gate->canSpend($this->team->fresh()))->toBeTrue()
        ->and($billing->failedPaymentDowngradeAt($this->team->fresh()))->toBeNull();

    sendStripeEvent('customer.subscription.updated', stripeSubscription('past_due'))->assertOk();
    expect($messages)->toHaveCount(2);
});

test('a partial refund in stripe, VAT included, removes the same share of the credit once', function () {
    CreditTransaction::factory()->purchase()->create([
        'team_id' => $this->team->id, 'amount_usd_micros' => 10_000_000, 'paid_cents' => 1190, 'stripe_payment_intent_id' => 'pi_topup',
    ]);

    sendStripeEvent('charge.refunded', ['id' => 'ch_1', 'object' => 'charge', 'payment_intent' => 'pi_topup', 'amount' => 1190, 'amount_refunded' => 595])->assertOk();
    sendStripeEvent('charge.refunded', ['id' => 'ch_1', 'object' => 'charge', 'payment_intent' => 'pi_topup', 'amount' => 1190, 'amount_refunded' => 595])->assertOk();

    expect($this->team->creditTransactions()->where('type', CreditTransactionType::Refund)->sole())
        ->amount_usd_micros->toBe(-5_000_000)
        ->paid_cents->toBe(595);
});

test('a cancelled subscription returns the team to the free plan', function () {
    sendStripeEvent('customer.subscription.created', stripeSubscription('active'))->assertOk();
    sendStripeEvent('customer.subscription.deleted', ['ended_at' => now()->subMinute()->timestamp] + stripeSubscription('canceled'))->assertOk();

    expect(app(TeamBilling::class)->plan($this->team->fresh()))->toBe(TeamPlan::Free);
});

/**
 * @return array<string, mixed>
 */
function endedSubscription(?string $reason, string $id = 'sub_123', string $created = '2026-11-01 09:00:00'): array
{
    return ['id' => $id, 'created' => Carbon::parse($created)->timestamp, 'cancellation_details' => ['reason' => $reason]] + stripeSubscription('canceled');
}

test('an event older than the cancellation cannot bring the plan back', function (string $type, string $status) {
    sendStripeEvent('customer.subscription.created', stripeSubscription('active'))->assertOk();
    sendStripeEvent('customer.subscription.deleted', endedSubscription('cancellation_requested'))->assertOk();
    $endsAt = $this->team->subscriptions()->sole()->ends_at;

    $this->travel(1)->hours();
    sendStripeEvent($type, stripeSubscription($status))->assertOk();
    sendStripeEvent('customer.subscription.deleted', endedSubscription('cancellation_requested'))->assertOk();

    expect($this->team->subscriptions()->sole())->stripe_status->toBe('canceled')->ends_at->toEqual($endsAt)
        ->and(app(TeamBilling::class)->plan($this->team->fresh()))->toBe(TeamPlan::Free)
        ->and(app(AiSpendGate::class)->canSpend($this->team->fresh()))->toBeTrue()
        ->and(Mail::mailer()->getSymfonyTransport()->messages())->toBeEmpty();
})->with([
    ['customer.subscription.updated', 'active'],
    ['customer.subscription.updated', 'past_due'],
    ['customer.subscription.created', 'active'],
]);

test('a cancellation that arrives before every other event of its subscription still ends it', function (string $type) {
    sendStripeEvent('customer.subscription.deleted', endedSubscription('cancellation_requested'))->assertOk();
    sendStripeEvent($type, stripeSubscription('active'))->assertOk();

    expect($this->team->subscriptions()->sole())->stripe_status->toBe('canceled')
        ->and(app(TeamBilling::class)->plan($this->team->fresh()))->toBe(TeamPlan::Free);
})->with(['customer.subscription.created', 'customer.subscription.updated']);

test('an update that reports the cancellation ends the plan like the deletion event', function () {
    sendStripeEvent('customer.subscription.created', stripeSubscription('active'))->assertOk();
    sendStripeEvent('customer.subscription.updated', endedSubscription('cancellation_requested'))->assertOk();

    expect(app(TeamBilling::class)->plan($this->team->fresh()))->toBe(TeamPlan::Free);
});

test('a subscription stripe cancels for failed payment before our notice keeps cloud for 14 days after the notice', function (array $earlierStatuses) {
    Queue::fake([SendPaymentFailureNotice::class]);
    $billing = app(TeamBilling::class);
    $gate = app(AiSpendGate::class);
    Carbon::setTestNow('2026-12-01 09:00:00');
    foreach ($earlierStatuses as $type => $status) {
        sendStripeEvent($type, stripeSubscription($status))->assertOk();
    }
    sendStripeEvent('customer.subscription.deleted', endedSubscription('payment_failed'))->assertOk();
    expect($billing->plan($this->team->fresh()))->toBe(TeamPlan::Cloud)
        ->and($billing->failedPaymentDowngradeAt($this->team->fresh()))->toBeNull()
        ->and($gate->canSpend($this->team->fresh()))->toBeFalse();

    Carbon::setTestNow('2026-12-04 09:00:00');
    Queue::pushed(SendPaymentFailureNotice::class)->each(fn (SendPaymentFailureNotice $job) => $job->handle($billing));
    sendStripeEvent('customer.subscription.updated', stripeSubscription('active'))->assertOk();
    sendStripeEvent('customer.subscription.deleted', endedSubscription('payment_failed'))->assertOk();
    expect(Mail::mailer()->getSymfonyTransport()->messages())->toHaveCount(1)
        ->and($billing->failedPaymentDowngradeAt($this->team->fresh())->toDateTimeString())->toBe('2026-12-18 09:00:00');

    Carbon::setTestNow('2026-12-18 08:59:00');
    expect($billing->plan($this->team->fresh()))->toBe(TeamPlan::Cloud)
        ->and($gate->canSpend($this->team->fresh()))->toBeFalse();
    Carbon::setTestNow('2026-12-18 09:00:01');
    expect($billing->plan($this->team->fresh()))->toBe(TeamPlan::Free)
        ->and($billing->hasFailedPayment($this->team->fresh()))->toBeFalse()
        ->and($gate->canSpend($this->team->fresh()))->toBeTrue();

    sendStripeEvent('customer.subscription.deleted', endedSubscription('payment_failed'))->assertOk();
    expect($billing->plan($this->team->fresh()))->toBe(TeamPlan::Free)
        ->and(Mail::mailer()->getSymfonyTransport()->messages())->toHaveCount(1);
})->with([
    'after past_due' => [['customer.subscription.created' => 'active', 'customer.subscription.updated' => 'past_due']],
    'past_due missed' => [['customer.subscription.created' => 'active']],
    'every earlier event missed' => [[]],
]);

test('a plan stripe ends unpaid leaves no payable invoice, also when voiding only works on the redelivery', function () {
    config(['external_services.mode' => 'live', 'cashier.secret' => 'sk_test_fake']);
    $contract = BillingContract::factory()->create(['team_id' => $this->team->id, 'kind' => ContractKind::Plan, 'billing_interval' => BillingInterval::Monthly, 'stripe_subscription_id' => 'sub_123', 'concluded_at' => now()->subMonth()]);
    sendStripeEvent('customer.subscription.created', stripeSubscription('active'))->assertOk();
    $stripe = FakeStripeHttpClient::install()
        ->respondWithError(400)
        ->respondWithList([['id' => 'in_open', 'object' => 'invoice', 'status' => 'open']])->respond(200, ['id' => 'in_open', 'object' => 'invoice', 'status' => 'void']);

    sendStripeEvent('customer.subscription.deleted', endedSubscription('payment_failed'))->assertUnprocessable();
    expect(Mail::mailer()->getSymfonyTransport()->messages())->toHaveCount(1);
    sendStripeEvent('customer.subscription.deleted', endedSubscription('payment_failed'))->assertOk();

    expect($stripe->countRequestsTo('/v1/invoices/in_open/void'))->toBe(1)
        ->and($stripe->lastRequestTo('/v1/invoices')['params'])->toMatchArray(['subscription' => 'sub_123', 'status' => 'open'])
        ->and($contract->fresh()->ends_at)->toEqual($this->team->subscriptions()->sole()->ends_at)
        ->and(Mail::mailer()->getSymfonyTransport()->messages())->toHaveCount(1);
});

test('a cancellation for failed payment during the grace period does not change its end', function () {
    $billing = app(TeamBilling::class);
    Carbon::setTestNow('2026-12-01 09:00:00');
    sendStripeEvent('customer.subscription.created', stripeSubscription('active'))->assertOk();
    sendStripeEvent('customer.subscription.updated', stripeSubscription('past_due'))->assertOk();
    Carbon::setTestNow('2026-12-06 09:00:00');
    sendStripeEvent('customer.subscription.deleted', endedSubscription('payment_failed'))->assertOk();

    expect($billing->plan($this->team->fresh()))->toBe(TeamPlan::Cloud)
        ->and($billing->hasFailedPayment($this->team->fresh()))->toBeTrue()
        ->and($billing->failedPaymentDowngradeAt($this->team->fresh())->toDateTimeString())->toBe('2026-12-15 09:00:00')
        ->and(Mail::mailer()->getSymfonyTransport()->messages())->toHaveCount(1);
});

test('any other cancellation of an unpaid subscription ends cloud at once and withdraws the notice', function (?string $reason) {
    Queue::fake([SendPaymentFailureNotice::class]);
    $billing = app(TeamBilling::class);
    sendStripeEvent('customer.subscription.created', stripeSubscription('active'))->assertOk();
    sendStripeEvent('customer.subscription.updated', stripeSubscription('past_due'))->assertOk();
    sendStripeEvent('customer.subscription.deleted', endedSubscription($reason))->assertOk();
    Queue::pushed(SendPaymentFailureNotice::class)->sole()->handle($billing);

    expect($billing->plan($this->team->fresh()))->toBe(TeamPlan::Free)
        ->and($billing->hasFailedPayment($this->team->fresh()))->toBeFalse()
        ->and(Mail::mailer()->getSymfonyTransport()->messages())->toBeEmpty();
})->with(['cancellation_requested', 'payment_disputed', null]);

test('an owner can restart Cloud during grace only once Stripe ends the failed subscription', function () {
    config(['external_services.mode' => 'mock']);
    sendStripeEvent('customer.subscription.created', stripeSubscription('active'))->assertOk();
    sendStripeEvent('customer.subscription.updated', stripeSubscription('past_due'))->assertOk();
    $url = "/api/teams/{$this->team->slug}/billing/plan-checkout";
    $order = ['interval' => 'monthly', 'early_start_consent' => true];
    $this->actingAs($this->owner)->postJson($url, $order)->assertConflict();
    sendStripeEvent('customer.subscription.deleted', endedSubscription('payment_failed'))->assertOk();
    $this->postJson($url, $order)->assertCreated();
    $this->postJson($url, $order)->assertConflict();
    expect(app(TeamBilling::class)->hasFailedPayment($this->team->fresh()))->toBeFalse();
});

test('a replacement subscription takes over once paid and is untouched by late events of the old one', function () {
    Queue::fake([SendPaymentFailureNotice::class]);
    $billing = app(TeamBilling::class);
    $replacement = fn (string $status): array => ['id' => 'sub_new', 'items' => ['data' => [['id' => 'si_new'] + stripeSubscription($status)['items']['data'][0]]]] + stripeSubscription($status);
    Carbon::setTestNow('2026-12-01 09:00:00');
    sendStripeEvent('customer.subscription.created', stripeSubscription('active'))->assertOk();
    sendStripeEvent('customer.subscription.deleted', endedSubscription('payment_failed'))->assertOk();
    $job = Queue::pushed(SendPaymentFailureNotice::class)->sole();

    Carbon::setTestNow('2026-12-02 09:00:00');
    sendStripeEvent('customer.subscription.created', $replacement('incomplete'))->assertOk();
    expect($billing->plan($this->team->fresh()))->toBe(TeamPlan::Cloud)
        ->and($billing->hasFailedPayment($this->team->fresh()))->toBeTrue();

    sendStripeEvent('customer.subscription.updated', $replacement('active'))->assertOk();
    $job->handle($billing);
    sendStripeEvent('customer.subscription.deleted', endedSubscription('payment_failed'))->assertOk();
    expect($billing->plan($this->team->fresh()))->toBe(TeamPlan::Cloud)
        ->and($billing->hasFailedPayment($this->team->fresh()))->toBeFalse()
        ->and(Mail::mailer()->getSymfonyTransport()->messages())->toBeEmpty();
    Queue::assertPushed(SendPaymentFailureNotice::class, 1);

    sendStripeEvent('customer.subscription.deleted', ['id' => 'sub_new'] + endedSubscription('cancellation_requested'))->assertOk();
    expect($billing->plan($this->team->fresh()))->toBe(TeamPlan::Free)
        ->and($billing->hasFailedPayment($this->team->fresh()))->toBeFalse();
});

test('a missed old cancellation that arrives after the replacement changes nothing', function () {
    $billing = app(TeamBilling::class);
    Carbon::setTestNow('2026-12-02 09:00:00');
    sendStripeEvent('customer.subscription.created', stripeSubscription('active'))->assertOk();
    Carbon::setTestNow('2026-12-03 09:00:00');
    $old = ['items' => ['data' => [['id' => 'si_old'] + stripeSubscription('canceled')['items']['data'][0]]]] + endedSubscription('payment_failed', 'sub_old');
    sendStripeEvent('customer.subscription.deleted', $old)->assertOk();
    expect($billing->plan($this->team->fresh()))->toBe(TeamPlan::Cloud)
        ->and($billing->hasFailedPayment($this->team->fresh()))->toBeFalse();

    sendStripeEvent('customer.subscription.deleted', endedSubscription('cancellation_requested'))->assertOk();
    expect($billing->plan($this->team->fresh()))->toBe(TeamPlan::Free)
        ->and(Mail::mailer()->getSymfonyTransport()->messages())->toBeEmpty();
});

test('a first payment that never came is acknowledged and leaves the team on free', function (bool $created) {
    if ($created) {
        sendStripeEvent('customer.subscription.created', stripeSubscription('incomplete'))->assertOk();
    }
    sendStripeEvent('customer.subscription.updated', stripeSubscription('incomplete_expired'))->assertOk();
    sendStripeEvent('customer.subscription.updated', stripeSubscription('incomplete_expired'))->assertOk();
    sendStripeEvent('customer.subscription.updated', stripeSubscription('incomplete'))->assertOk();

    $billing = app(TeamBilling::class);
    expect($billing->subscription($this->team->fresh()))->toBeNull()
        ->and($billing->plan($this->team->fresh()))->toBe(TeamPlan::Free)
        ->and($this->team->subscriptions()->sole()->ended())->toBeTrue()
        ->and(Mail::mailer()->getSymfonyTransport()->messages())->toBeEmpty();
})->with(['known' => true, 'created event missed' => false]);

test('subscription events of unknown customers are acknowledged', function (string $type, string $status) {
    sendStripeEvent($type, ['customer' => 'cus_unknown'] + stripeSubscription($status))->assertOk();
    expect($this->team->subscriptions()->count())->toBe(0);
})->with([
    ['customer.subscription.updated', 'active'],
    ['customer.subscription.updated', 'incomplete_expired'],
    ['customer.subscription.deleted', 'canceled'],
]);

test('a notice whose eight attempts all fail is reported once with its cause', function () {
    config(['queue.default' => 'database', 'mail.default' => 'missing-transport']);
    Exceptions::fake();
    sendStripeEvent('customer.subscription.created', stripeSubscription('active'))->assertOk();
    sendStripeEvent('customer.subscription.updated', stripeSubscription('past_due'))->assertOk();
    $givenUp = fn (Throwable $exception): bool => $exception instanceof RuntimeException && str_contains($exception->getMessage(), 'was given up');

    foreach (range(1, 8) as $attempt) {
        expect(collect(Exceptions::reported())->filter($givenUp))->toBeEmpty();
        $this->artisan('queue:work', ['--once' => true, '--sleep' => 0]);
        $this->travel(13)->hours();
    }

    $report = collect(Exceptions::reported())->filter($givenUp)->sole();
    expect($report->getMessage())->toContain('subscription '.$this->team->subscriptions()->sole()->id)
        ->and($report->getPrevious())->toBeInstanceOf(InvalidArgumentException::class)
        ->and(app(TeamBilling::class)->plan($this->team->fresh()))->toBe(TeamPlan::Cloud)
        ->and(app(TeamBilling::class)->failedPaymentDowngradeAt($this->team->fresh()))->toBeNull()
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(1);
});
