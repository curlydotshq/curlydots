<?php

use App\Models\Team;
use App\Models\User;
use App\Modules\AiUsage\Contracts\AiSpendGate;
use App\Modules\AiUsage\Data\AiSpendRequest;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Enums\AiSpendReservation;
use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\Enums\ContractDeclarationOutcome;
use App\Modules\Billing\Enums\ContractDeclarationType;
use App\Modules\Billing\Enums\CreditTransactionType;
use App\Modules\Billing\Mail\ContractConfirmationMail;
use App\Modules\Billing\Mail\ContractDeclarationReceiptMail;
use App\Modules\Billing\Mail\ContractDeclarationSupportMail;
use App\Modules\Billing\Mail\ContractDeclarationVerificationMail;
use App\Modules\Billing\Models\BillingContract;
use App\Modules\Billing\Models\BillingContractDeclaration;
use App\Modules\Billing\Models\BillingDispute;
use App\Modules\Billing\Services\CreditLedger;
use App\Modules\Billing\Services\TeamBilling;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Cashier\Subscription;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\Support\FakeStripeHttpClient;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    config()->set('billing.enabled', true);
    config()->set('billing.credits.starter_grant_usd_micros', 0);
    config()->set('external_services.mode', 'live');
    config()->set('cashier.secret', 'sk_test_fake');
    config()->set('cashier.webhook.secret', 'whsec_test_secret');
    Carbon::setTestNow('2026-12-10 12:00:00');
    Sleep::fake();

    Mail::extend('failing', fn () => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            throw new RuntimeException('The mail server is down.');
        }

        public function __toString(): string
        {
            return 'failing://';
        }
    });
    config()->set('mail.mailers.failing', ['transport' => 'failing']);
    config()->set('mail.mailers.array', ['transport' => 'array']);
    config()->set('mail.default', 'array');

    $this->team = Team::factory()->create(['slug' => 'acme']);
    $this->team->forceFill(['stripe_id' => 'cus_team'])->save();
    User::factory()->asTeamOwner($this->team)->create(['email' => 'owner@acme.test']);
    $this->team->subscriptions()->create([
        'type' => TeamBilling::SUBSCRIPTION_TYPE,
        'stripe_id' => 'sub_plan',
        'stripe_status' => 'active',
        'stripe_price' => 'price_cloud_monthly',
    ]);
    $this->contract = BillingContract::factory()->plan(BillingInterval::Monthly)->create([
        'team_id' => $this->team->id,
        'buyer_email' => 'buyer@acme.test',
        'stripe_subscription_id' => 'sub_plan',
        'concluded_at' => '2026-12-07 12:00:00',
    ]);
});

afterEach(function () {
    Carbon::setTestNow();
    FakeStripeHttpClient::uninstall();
});

/**
 * The monthly subscription as Stripe returns it with latest_invoice.payments expanded:
 * €9 paid on 7 December for the month to 7 January.
 *
 * @param  list<array<string, mixed>>  $payments
 * @return array<string, mixed>
 */
function stripeMonthlyPlan(array $payments): array
{
    return [
        'id' => 'sub_plan', 'object' => 'subscription', 'status' => 'active',
        'items' => ['object' => 'list', 'data' => [['id' => 'si_1', 'object' => 'subscription_item',
            'current_period_start' => Carbon::parse('2026-12-07 12:00:00')->timestamp,
            'current_period_end' => Carbon::parse('2027-01-07 12:00:00')->timestamp]]],
        'latest_invoice' => ['id' => 'in_1', 'object' => 'invoice', 'amount_paid' => 900, 'currency' => 'eur',
            'payments' => ['object' => 'list', 'data' => $payments]],
    ];
}

/**
 * @return array<string, mixed>
 */
function paidInvoicePayment(): array
{
    return ['object' => 'invoice_payment', 'status' => 'paid', 'payment' => ['type' => 'payment_intent', 'payment_intent' => 'pi_month']];
}

function withdrawPlan(BillingContract $contract): TestResponse
{
    return declareAndConfirm('withdraw', [
        'name' => 'Bea Buyer', 'contract_number' => $contract->number, 'email' => 'buyer@acme.test',
    ]);
}

test('a renewal after receipt goes to support instead of refunding the new invoice', function () {
    $plan = stripeMonthlyPlan([paidInvoicePayment()]);
    $plan['items']['data'][0]['current_period_start'] = now()->addSecond()->timestamp;
    $stripe = FakeStripeHttpClient::install()->respond(200, $plan);

    withdrawPlan($this->contract)->assertCreated()->assertJsonPath('outcome', 'needs_review');

    expect(BillingContractDeclaration::query()->sole())->refund_due_cents->toBeNull()
        ->refund_payment_intent_id->toBeNull()
        ->and($stripe->countRequestsTo('/v1/subscriptions/sub_plan'))->toBe(1)
        ->and($stripe->countRequestsTo('/v1/refunds'))->toBe(0);
});

test('a prior external plan refund requires review before sending more money', function () {
    signedStripeEvent('charge.refunded', ['id' => 'ch_month', 'object' => 'charge', 'payment_intent' => 'pi_month', 'amount' => 900, 'amount_refunded' => 50])->assertOk();
    $stripe = FakeStripeHttpClient::install()
        ->respond(200, stripeMonthlyPlan([paidInvoicePayment()]))
        ->respond(200, ['id' => 'sub_plan', 'object' => 'subscription', 'status' => 'canceled']);

    withdrawPlan($this->contract)->assertCreated()->assertJsonPath('outcome', 'needs_review');

    expect($stripe->countRequestsTo('/v1/refunds'))->toBe(0)
        ->and(BillingContractDeclaration::query()->sole()->refunded_elsewhere_cents)->toBe(50);
});

test('without a payment to refund, the receipt says the refund is owed instead of claiming it was made', function () {
    $stripe = FakeStripeHttpClient::install()
        ->respond(200, stripeMonthlyPlan([]))
        ->respond(200, ['id' => 'sub_plan', 'object' => 'subscription', 'status' => 'canceled']);

    withdrawPlan($this->contract)
        ->assertCreated()
        ->assertJsonPath('outcome', 'refund_owed')
        ->assertJsonPath('refunded_cents', null)
        ->assertJsonPath('refund_due_cents', 813);

    expect($stripe->countRequestsTo('/v1/refunds'))->toBe(0)
        ->and($this->contract->fresh()->withdrawn_at)->not->toBeNull();
    $html = (new ContractDeclarationReceiptMail(BillingContractDeclaration::query()->sole()))->render();
    expect($html)->not->toContain('We are refunding')
        ->toContain('We owe you €8.13');
});

test('a refund retried after a stripe outage reuses one idempotency key, so stripe pays it once', function () {
    $stripe = FakeStripeHttpClient::install()
        ->respond(200, stripeMonthlyPlan([paidInvoicePayment()]))
        ->respond(200, ['id' => 'sub_plan', 'object' => 'subscription', 'status' => 'canceled'])
        ->respondWithError(500)
        ->respond(200, ['id' => 're_1', 'object' => 'refund', 'amount' => 813, 'status' => 'succeeded']);

    withdrawPlan($this->contract)->assertCreated()->assertJsonPath('outcome', 'processed')->assertJsonPath('refunded_cents', 813);

    $refunds = array_values(array_filter($stripe->requests, fn (array $request) => $request['path'] === '/v1/refunds'));
    expect($refunds)->toHaveCount(2)
        ->and(FakeStripeHttpClient::header($refunds[0], 'Idempotency-Key'))->not->toBeNull()
        ->toBe(FakeStripeHttpClient::header($refunds[1], 'Idempotency-Key'))
        ->and($refunds[0]['params'])->toBe($refunds[1]['params']);
});

test('when stripe fails after the plan was ended, the declaration keeps the refund owed and a retry pays it once', function () {
    $stripe = FakeStripeHttpClient::install()
        ->respond(200, stripeMonthlyPlan([paidInvoicePayment()]))
        ->respond(200, ['id' => 'sub_plan', 'object' => 'subscription', 'status' => 'canceled'])
        ->respondWithError(500)->respondWithError(500)->respondWithError(500);

    withdrawPlan($this->contract)
        ->assertCreated()
        ->assertJsonPath('outcome', 'processing_failed')
        ->assertJsonPath('refund_due_cents', 813);
    expect($this->contract->fresh()->withdrawn_at)->not->toBeNull();

    // The customer, unsure whether it worked, sends the form again: recorded, nothing paid twice.
    withdrawPlan($this->contract)->assertCreated()->assertJsonPath('outcome', 'already_received');

    $stripe->respond(200, ['id' => 're_1', 'object' => 'refund', 'amount' => 813, 'status' => 'succeeded']);
    $this->artisan('billing:retry-declarations')->assertSuccessful();
    $this->artisan('billing:retry-declarations')->assertSuccessful();

    $first = BillingContractDeclaration::query()->oldest('id')->first();
    expect($first->outcome)->toBe(ContractDeclarationOutcome::Processed)
        ->and($first->refunded_cents)->toBe(813)
        ->and($stripe->countRequestsTo('/v1/subscriptions/sub_plan'))->toBe(2)
        ->and($stripe->countRequestsTo('/v1/refunds'))->toBe(4)
        ->and(BillingContractDeclaration::query()->count())->toBe(2);
});

test('a submission while another one for the same contract is being processed touches nothing at stripe', function () {
    $running = BillingContractDeclaration::query()->create([
        'type' => ContractDeclarationType::Withdrawal, 'billing_contract_id' => $this->contract->id,
        'contract_number' => $this->contract->number, 'name' => 'Bea Buyer', 'email' => 'buyer@acme.test',
        'outcome' => ContractDeclarationOutcome::Pending,
    ]);
    $this->contract->forceFill(['processing_declaration_id' => $running->id])->save();
    $stripe = FakeStripeHttpClient::install();

    withdrawPlan($this->contract)->assertCreated()->assertJsonPath('outcome', 'already_received');

    expect($stripe->requests)->toBe([])
        ->and($this->contract->fresh()->processing_declaration_id)->toBe($running->id);
});

test('a result email that cannot be sent is kept, shown on the page and sent by the retry', function () {
    FakeStripeHttpClient::install()
        ->respond(200, stripeMonthlyPlan([paidInvoicePayment()]))
        ->respond(200, ['id' => 'sub_plan', 'object' => 'subscription', 'status' => 'canceled'])
        ->respond(200, ['id' => 're_1', 'object' => 'refund', 'amount' => 813, 'status' => 'succeeded']);
    Str::createRandomStringsUsing(fn (): string => 'confirm-token');
    $this->postJson('/api/contracts/withdraw', ['name' => 'Bea Buyer', 'contract_number' => $this->contract->number, 'email' => 'buyer@acme.test'])->assertCreated();
    Str::createRandomStringsNormally();

    config()->set('mail.default', 'failing');
    $this->postJson('/api/contracts/confirm', ['declaration' => BillingContractDeclaration::query()->sole()->id, 'token' => 'confirm-token'])
        ->assertCreated()
        ->assertJsonPath('outcome', 'processed')
        ->assertJsonPath('receipt_sent', false);
    expect(BillingContractDeclaration::query()->sole()->receipt_sent_at)->toBeNull();

    config()->set('mail.default', 'array');
    Mail::fake();
    $this->artisan('billing:retry-declarations')->assertSuccessful();
    $this->artisan('billing:retry-declarations')->assertSuccessful();

    Mail::assertSent(ContractDeclarationReceiptMail::class, fn (ContractDeclarationReceiptMail $mail) => $mail->hasTo('buyer@acme.test'));
    Mail::assertSent(ContractDeclarationReceiptMail::class, 1);
    expect(BillingContractDeclaration::query()->sole()->receipt_sent_at)->not->toBeNull();
});

test('emails of a new declaration that cannot be sent are sent by the retry, with a link that works', function () {
    config()->set('mail.default', 'failing');
    $form = ['name' => 'Bea Buyer', 'contract_number' => $this->contract->number, 'email' => 'buyer@acme.test'];
    $this->postJson('/api/contracts/withdraw', $form)->assertCreated()->assertJsonPath('receipt_sent', false);
    $this->postJson('/api/contracts/withdraw', ['email' => 'stranger@example.test'] + $form)->assertCreated()->assertJsonPath('receipt_sent', false);

    config()->set('mail.default', 'array');
    Mail::fake();
    $this->travel(11)->minutes();
    $this->artisan('billing:retry-declarations')->assertSuccessful();
    $this->artisan('billing:retry-declarations')->assertSuccessful();

    Mail::assertSentCount(3);
    Mail::assertSent(ContractDeclarationReceiptMail::class, 1);
    Mail::assertSent(ContractDeclarationSupportMail::class, 1);
    $verification = Mail::sent(ContractDeclarationVerificationMail::class)->sole();

    FakeStripeHttpClient::install()
        ->respond(200, stripeMonthlyPlan([paidInvoicePayment()]))
        ->respond(200, ['id' => 'sub_plan', 'object' => 'subscription', 'status' => 'canceled'])
        ->respond(200, ['id' => 're_1', 'object' => 'refund', 'amount' => 813, 'status' => 'succeeded']);
    $this->postJson('/api/contracts/confirm', ['declaration' => $verification->declaration->id, 'token' => $verification->token])
        ->assertCreated()
        ->assertJsonPath('outcome', 'processed');
});

test('a confirmation email that fails is sent when stripe delivers the webhook again, and only once', function () {
    $credit = BillingContract::factory()->create(['team_id' => $this->team->id, 'buyer_email' => 'buyer@acme.test', 'price_cents' => 1000, 'stripe_checkout_session_id' => 'cs_1']);
    $session = [
        'id' => 'cs_1', 'object' => 'checkout.session', 'customer' => 'cus_team', 'mode' => 'payment',
        'payment_intent' => 'pi_credit', 'payment_status' => 'paid', 'amount_subtotal' => 1000, 'amount_total' => 1190, 'currency' => 'eur',
        'total_details' => ['amount_tax' => 190], 'metadata' => ['contract' => $credit->number],
    ];
    $deliver = function () use ($session) {
        $payload = json_encode(['id' => 'evt_1', 'type' => 'checkout.session.completed', 'data' => ['object' => $session]], JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', "{$timestamp}.{$payload}", 'whsec_test_secret');

        return test()->call('POST', '/api/stripe/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
        ], $payload);
    };

    config()->set('mail.default', 'failing');
    $deliver()->assertStatus(500);
    expect($credit->fresh()->concluded_at)->not->toBeNull()
        ->and($credit->fresh()->confirmation_sent_at)->toBeNull()
        ->and($this->team->creditTransactions()->count())->toBe(1);

    config()->set('mail.default', 'array');
    Mail::fake();
    $deliver()->assertOk();
    $deliver()->assertOk();

    Mail::assertSent(ContractConfirmationMail::class, 1);
    expect($credit->fresh()->confirmation_sent_at)->not->toBeNull()
        ->and($this->team->creditTransactions()->count())->toBe(1);
});

/**
 * @param  array<string, mixed>  $object
 */
function signedStripeEvent(string $type, array $object): TestResponse
{
    $payload = json_encode(['id' => 'evt_'.uniqid(), 'type' => $type, 'data' => ['object' => $object]], JSON_THROW_ON_ERROR);
    $timestamp = time();
    $signature = hash_hmac('sha256', "{$timestamp}.{$payload}", 'whsec_test_secret');

    return test()->call('POST', '/api/stripe/webhook', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
    ], $payload);
}

test('a pending refund keeps the contract until stripe reports it, and only success counts as refunded', function (string $final, string $outcome, ?int $refunded) {
    FakeStripeHttpClient::install()
        ->respond(200, stripeMonthlyPlan([paidInvoicePayment()]))
        ->respond(200, ['id' => 'sub_plan', 'object' => 'subscription', 'status' => 'canceled'])
        ->respond(200, ['id' => 're_1', 'object' => 'refund', 'amount' => 813, 'status' => 'pending']);

    withdrawPlan($this->contract)->assertCreated()
        ->assertJsonPath('outcome', 'refund_pending')
        ->assertJsonPath('refunded_cents', null);
    $declaration = BillingContractDeclaration::query()->sole();
    expect($this->contract->fresh()->processing_declaration_id)->toBe($declaration->id)
        ->and($declaration->stripe_refund_id)->toBe('re_1');

    signedStripeEvent('refund.updated', ['id' => 're_1', 'object' => 'refund', 'status' => $final])->assertOk();
    signedStripeEvent('refund.updated', ['id' => 're_unknown', 'object' => 'refund', 'status' => 'succeeded'])->assertOk();

    expect($declaration->fresh())
        ->outcome->value->toBe($outcome)
        ->refunded_cents->toBe($refunded)
        ->refund_status->toBe($final)
        ->and($this->contract->fresh()->processing_declaration_id)->toBeNull();
})->with([
    'succeeded' => ['succeeded', 'processed', 813],
    'failed' => ['failed', 'refund_owed', null],
    'canceled' => ['canceled', 'refund_owed', null],
]);

test('the retry asks stripe about a refund still pending after ten minutes', function () {
    $stripe = FakeStripeHttpClient::install()
        ->respond(200, stripeMonthlyPlan([paidInvoicePayment()]))
        ->respond(200, ['id' => 'sub_plan', 'object' => 'subscription', 'status' => 'canceled'])
        ->respond(200, ['id' => 're_1', 'object' => 'refund', 'amount' => 813, 'status' => 'pending'])
        ->respond(200, ['id' => 're_1', 'object' => 'refund', 'amount' => 813, 'status' => 'succeeded']);
    withdrawPlan($this->contract)->assertCreated()->assertJsonPath('outcome', 'refund_pending');

    $this->artisan('billing:retry-declarations')->assertSuccessful();
    expect($stripe->countRequestsTo('/v1/refunds/re_1'))->toBe(0);

    $this->travel(11)->minutes();
    $this->artisan('billing:retry-declarations')->assertSuccessful();

    expect(BillingContractDeclaration::query()->sole())->outcome->toBe(ContractDeclarationOutcome::Processed)->refunded_cents->toBe(813)
        ->and($stripe->countRequestsTo('/v1/refunds'))->toBe(1)
        ->and($stripe->countRequestsTo('/v1/refunds/re_1'))->toBe(1);
});

test('a disputed payment is not refunded again and goes to support', function () {
    FakeStripeHttpClient::install()
        ->respond(200, stripeMonthlyPlan([paidInvoicePayment()]))
        ->respond(200, ['id' => 'sub_plan', 'object' => 'subscription', 'status' => 'canceled'])
        ->respond(400, ['error' => ['message' => 'Charge has been disputed.', 'type' => 'invalid_request_error', 'code' => 'charge_disputed']]);

    withdrawPlan($this->contract)->assertCreated()
        ->assertJsonPath('outcome', 'needs_review')
        ->assertJsonPath('refunded_cents', null);

    expect($this->contract->fresh())->disputed_at->not->toBeNull()
        ->processing_declaration_id->toBe(BillingContractDeclaration::query()->sole()->id);
    $this->travel(11)->minutes();
    $this->artisan('billing:retry-declarations')->assertSuccessful();
    expect(BillingContractDeclaration::query()->sole()->outcome)->toBe(ContractDeclarationOutcome::NeedsReview);
});

test('a dispute reported by stripe stops a declaration that is still running before its refund', function () {
    $stripe = FakeStripeHttpClient::install()
        ->respond(200, stripeMonthlyPlan([paidInvoicePayment()]))
        ->respond(200, ['id' => 'sub_plan', 'object' => 'subscription', 'status' => 'canceled'])
        ->respondWithError(500)->respondWithError(500)->respondWithError(500);
    withdrawPlan($this->contract)->assertCreated()->assertJsonPath('outcome', 'processing_failed');

    signedStripeEvent('charge.dispute.created', ['id' => 'dp_1', 'object' => 'dispute', 'payment_intent' => 'pi_month'])->assertOk();
    $this->artisan('billing:retry-declarations')->assertSuccessful();

    expect(BillingContractDeclaration::query()->sole()->outcome)->toBe(ContractDeclarationOutcome::NeedsReview)
        ->and($this->contract->fresh()->disputed_at)->not->toBeNull()
        ->and($stripe->countRequestsTo('/v1/refunds'))->toBe(3);
});

test('a plan without its subscription here changes nothing, goes to support and is carried out once support fixed it', function (string $state) {
    $subscription = $this->team->subscriptions()->sole();
    $original = $subscription->getAttributes();
    match ($state) {
        'missing' => $subscription->delete(),
        'other team' => $subscription->forceFill(['team_id' => Team::factory()->create()->id])->save(),
        'incomplete' => $subscription->forceFill(['stripe_status' => 'incomplete'])->save(),
    };
    $stripe = FakeStripeHttpClient::install();

    withdrawPlan($this->contract)->assertCreated()->assertJsonPath('outcome', 'needs_review');

    $declaration = BillingContractDeclaration::query()->sole();
    expect($stripe->requests)->toBe([])
        ->and($declaration)->authorized_by->toBe('email_link')->refund_due_cents->toBeNull()->refund_payment_intent_id->toBeNull()->effective_at->toBeNull()
        ->and($this->contract->fresh())->withdrawn_at->toBeNull()->ends_at->toBeNull()->processing_declaration_id->toBeNull();

    Subscription::query()->where('stripe_id', 'sub_plan')->delete();
    Subscription::query()->forceCreate($original);
    FakeStripeHttpClient::install()
        ->respond(200, stripeMonthlyPlan([paidInvoicePayment()]))
        ->respond(200, ['id' => 'sub_plan', 'object' => 'subscription', 'status' => 'canceled'])
        ->respond(200, ['id' => 're_1', 'object' => 'refund', 'amount' => 813, 'status' => 'succeeded']);
    $this->travel(2)->days();
    $this->artisan('billing:approve-declaration', ['declaration' => $declaration->id, '--by' => 'paul'])->assertSuccessful();

    expect($declaration->fresh())->outcome->toBe(ContractDeclarationOutcome::Processed)->refunded_cents->toBe(813)->authorized_by->toBe('email_link')
        ->and($this->contract->fresh()->withdrawn_at?->toDateTimeString())->toBe('2026-12-10 12:00:00');
})->with(['missing', 'other team', 'incomplete']);

test('a confirmation that crashes before it took the contract leaves the link usable', function () {
    $crash = true;
    BillingContract::saving(function () use (&$crash): void {
        if ($crash) {
            $crash = false;
            throw new RuntimeException('Database went away.');
        }
    });
    Str::createRandomStringsUsing(fn (): string => 'confirm-token');
    $this->postJson('/api/contracts/withdraw', ['name' => 'Bea Buyer', 'contract_number' => $this->contract->number, 'email' => 'buyer@acme.test'])->assertCreated();
    Str::createRandomStringsNormally();
    $declaration = BillingContractDeclaration::query()->sole();

    $this->withoutExceptionHandling();
    expect(fn () => $this->postJson('/api/contracts/confirm', ['declaration' => $declaration->id, 'token' => 'confirm-token']))->toThrow(RuntimeException::class);
    expect($declaration->fresh())->outcome->toBe(ContractDeclarationOutcome::AwaitingVerification)->authorized_at->toBeNull()
        ->and($this->contract->fresh())->processing_declaration_id->toBeNull()->withdrawn_at->toBeNull();

    FakeStripeHttpClient::install()
        ->respond(200, stripeMonthlyPlan([paidInvoicePayment()]))
        ->respond(200, ['id' => 'sub_plan', 'object' => 'subscription', 'status' => 'canceled'])
        ->respond(200, ['id' => 're_1', 'object' => 'refund', 'amount' => 813, 'status' => 'succeeded']);
    $this->postJson('/api/contracts/confirm', ['declaration' => $declaration->id, 'token' => 'confirm-token'])
        ->assertCreated()->assertJsonPath('outcome', 'processed');
});

test('a withdrawal confirmed days later is judged and refunded as of its arrival, and retried from its first failure', function () {
    Str::createRandomStringsUsing(fn (): string => 'confirm-token');
    $this->travelTo('2026-12-20 12:00:00');
    $this->postJson('/api/contracts/withdraw', ['name' => 'Bea Buyer', 'contract_number' => $this->contract->number, 'email' => 'buyer@acme.test'])->assertCreated();
    Str::createRandomStringsNormally();
    $declaration = BillingContractDeclaration::query()->sole();

    $this->travelTo('2026-12-24 12:00:00');
    $stripe = FakeStripeHttpClient::install()
        ->respond(200, stripeMonthlyPlan([paidInvoicePayment()]))
        ->respondWithError(500)->respondWithError(500)->respondWithError(500);
    $this->postJson('/api/contracts/confirm', ['declaration' => $declaration->id, 'token' => 'confirm-token'])
        ->assertCreated()->assertJsonPath('outcome', 'processing_failed');
    expect($declaration->fresh())->refund_due_cents->toBe(523)->failing_since->toDateTimeString()->toBe('2026-12-24 12:00:00')
        ->and($this->contract->fresh()->ends_at?->toDateTimeString())->toBe('2026-12-20 12:00:00');

    $stripe->respond(200, ['id' => 'sub_plan', 'object' => 'subscription', 'status' => 'canceled'])
        ->respond(200, ['id' => 're_1', 'object' => 'refund', 'amount' => 523, 'status' => 'succeeded']);
    $this->travel(2)->days();
    $this->artisan('billing:retry-declarations')->assertSuccessful();

    expect($declaration->fresh())->outcome->toBe(ContractDeclarationOutcome::Processed)->refunded_cents->toBe(523)->failing_since->toBeNull()
        ->and($stripe->lastRequestTo('/v1/refunds')['params'])->toBe(['payment_intent' => 'pi_month', 'amount' => 523]);
});

test('a final refund status is never overwritten by a late or stale report, and refund.failed leaves the refund owed', function () {
    FakeStripeHttpClient::install()
        ->respond(200, stripeMonthlyPlan([paidInvoicePayment()]))
        ->respond(200, ['id' => 'sub_plan', 'object' => 'subscription', 'status' => 'canceled'])
        ->respond(200, ['id' => 're_1', 'object' => 'refund', 'amount' => 813, 'status' => 'pending']);
    withdrawPlan($this->contract)->assertCreated()->assertJsonPath('outcome', 'refund_pending');

    signedStripeEvent('refund.failed', ['id' => 're_1', 'object' => 'refund', 'status' => 'failed'])->assertOk();
    signedStripeEvent('refund.updated', ['id' => 're_1', 'object' => 'refund', 'status' => 'pending'])->assertOk();
    signedStripeEvent('refund.updated', ['id' => 're_1', 'object' => 'refund', 'status' => 'succeeded'])->assertOk();
    $this->travel(11)->minutes();
    $this->artisan('billing:retry-declarations')->assertSuccessful();

    expect(BillingContractDeclaration::query()->sole())->outcome->toBe(ContractDeclarationOutcome::RefundOwed)->refund_status->toBe('failed')->refunded_cents->toBeNull()
        ->and($this->contract->fresh()->processing_declaration_id)->toBeNull();
});

test('a dispute of a plan payment reported before its invoice holds back every declaration until it is won', function () {
    signedStripeEvent('charge.dispute.created', ['id' => 'dp_1', 'object' => 'dispute', 'payment_intent' => 'pi_month', 'amount' => 900, 'currency' => 'eur', 'status' => 'needs_response'])->assertOk();
    $stripe = FakeStripeHttpClient::install()->respond(200, ['object' => 'list', 'data' => [paidInvoicePayment()]]);
    signedStripeEvent('invoice.paid', ['id' => 'in_1', 'object' => 'invoice', 'parent' => ['type' => 'subscription_details', 'subscription_details' => ['subscription' => 'sub_plan']]])->assertOk();
    expect($stripe->lastRequestTo('/v1/invoice_payments')['params'])->toBe(['invoice' => 'in_1', 'status' => 'paid'])
        ->and($this->contract->fresh()->disputed_at)->not->toBeNull();

    withdrawPlan($this->contract)->assertCreated()->assertJsonPath('outcome', 'needs_review');
    $declaration = BillingContractDeclaration::query()->sole();
    expect($declaration)->refund_due_cents->toBeNull()
        ->and($this->contract->fresh())->withdrawn_at->toBeNull()->processing_declaration_id->toBeNull();

    signedStripeEvent('charge.dispute.updated', ['id' => 'dp_1', 'object' => 'dispute', 'payment_intent' => 'pi_month', 'amount' => 900, 'status' => 'under_review'])->assertOk();
    expect($declaration->fresh()->outcome)->toBe(ContractDeclarationOutcome::NeedsReview);

    $stripe = FakeStripeHttpClient::install()
        ->respond(200, stripeMonthlyPlan([paidInvoicePayment()]))
        ->respond(200, ['id' => 'sub_plan', 'object' => 'subscription', 'status' => 'canceled'])
        ->respond(200, ['id' => 're_1', 'object' => 'refund', 'amount' => 813, 'status' => 'succeeded']);
    signedStripeEvent('charge.dispute.closed', ['id' => 'dp_1', 'object' => 'dispute', 'payment_intent' => 'pi_month', 'amount' => 900, 'status' => 'won'])->assertOk();
    signedStripeEvent('charge.dispute.created', ['id' => 'dp_1', 'object' => 'dispute', 'payment_intent' => 'pi_month', 'amount' => 900, 'status' => 'needs_response'])->assertOk();

    expect($declaration->fresh())->outcome->toBe(ContractDeclarationOutcome::Processed)->refunded_cents->toBe(813)->authorized_by->toBe('email_link')
        ->and($stripe->countRequestsTo('/v1/refunds'))->toBe(1)
        ->and(BillingDispute::query()->sole()->status)->toBe('won');
});

test('a dispute lost after the end was decided keeps the declaration with support and refunds nothing', function () {
    signedStripeEvent('invoice.paid', ['id' => 'in_1', 'object' => 'invoice', 'parent' => ['subscription_details' => ['subscription' => 'sub_plan']],
        'payments' => ['object' => 'list', 'data' => [paidInvoicePayment()]]])->assertOk();
    $stripe = FakeStripeHttpClient::install()
        ->respond(200, stripeMonthlyPlan([paidInvoicePayment()]))
        ->respondWithError(500)->respondWithError(500)->respondWithError(500);
    withdrawPlan($this->contract)->assertCreated()->assertJsonPath('outcome', 'processing_failed');

    signedStripeEvent('charge.dispute.created', ['id' => 'dp_1', 'object' => 'dispute', 'payment_intent' => 'pi_month', 'amount' => 900, 'status' => 'needs_response'])->assertOk();
    signedStripeEvent('charge.dispute.closed', ['id' => 'dp_1', 'object' => 'dispute', 'payment_intent' => 'pi_month', 'amount' => 900, 'status' => 'lost'])->assertOk();
    $this->travel(11)->minutes();
    $this->artisan('billing:retry-declarations')->assertSuccessful();

    expect(BillingContractDeclaration::query()->sole()->outcome)->toBe(ContractDeclarationOutcome::NeedsReview)
        ->and($stripe->countRequestsTo('/v1/refunds'))->toBe(0);
});

test('the retry never runs a declaration that is not authorized or does not hold its contract', function () {
    $stripe = FakeStripeHttpClient::install();
    $base = ['type' => ContractDeclarationType::Withdrawal, 'billing_contract_id' => $this->contract->id, 'contract_number' => $this->contract->number,
        'name' => 'Mallory', 'email' => 'buyer@acme.test', 'created_at' => now()->subHour(), 'updated_at' => now()->subHour()];
    $unauthorized = BillingContractDeclaration::query()->forceCreate($base + ['outcome' => ContractDeclarationOutcome::ProcessingFailed]);
    $this->contract->forceFill(['processing_declaration_id' => $unauthorized->id])->save();
    $unowned = BillingContractDeclaration::query()->forceCreate($base + ['outcome' => ContractDeclarationOutcome::Pending, 'authorized_at' => now()->subHour()]);

    $this->artisan('billing:retry-declarations')->assertSuccessful();

    expect($stripe->requests)->toBe([])
        ->and($unauthorized->fresh()->outcome)->toBe(ContractDeclarationOutcome::ProcessingFailed)
        ->and($unowned->fresh()->outcome)->toBe(ContractDeclarationOutcome::Pending)
        ->and($this->contract->fresh())->withdrawn_at->toBeNull()->ends_at->toBeNull();
});

test('resuming clears the cancellation only after stripe resumed the subscription', function () {
    $owner = User::query()->where('email', 'owner@acme.test')->sole();
    $this->team->subscriptions()->sole()->forceFill(['ends_at' => '2027-01-07 12:00:00'])->save();
    $this->contract->forceFill(['cancelled_at' => now(), 'ends_at' => '2027-01-07 12:00:00'])->save();
    FakeStripeHttpClient::install()->respondWithError(500)->respondWithError(500)->respondWithError(500);

    $this->actingAs($owner)->postJson('/api/teams/acme/billing/subscription/resume')->assertStatus(503);
    expect($this->contract->fresh()->cancelled_at)->not->toBeNull();

    FakeStripeHttpClient::install()->respond(200, ['id' => 'sub_plan', 'object' => 'subscription', 'status' => 'active', 'cancel_at' => null, 'cancel_at_period_end' => false,
        'items' => ['object' => 'list', 'data' => [['id' => 'si_1', 'object' => 'subscription_item', 'price' => ['id' => 'price_cloud_monthly'], 'quantity' => 1]]]]);
    $this->actingAs($owner)->postJson('/api/teams/acme/billing/subscription/resume')->assertOk();
    expect($this->contract->fresh())->cancelled_at->toBeNull()->ends_at->toBeNull();
});

/**
 * A paid €25 top-up that bought $22 of credit, with payment intent pi_topup.
 */
function paidTopUp(Team $team): BillingContract
{
    $contract = BillingContract::factory()->create([
        'team_id' => $team->id, 'buyer_email' => 'buyer@acme.test', 'stripe_checkout_session_id' => 'cs_topup',
        'stripe_payment_intent_id' => 'pi_topup', 'concluded_at' => '2026-12-07 12:00:00',
    ]);
    app(CreditLedger::class)->recordPurchase($team, 'cs_topup', 'pi_topup', 2500, 'eur', 22_000_000);

    return $contract;
}

/**
 * @return array<string, mixed>
 */
function topUpCharge(int $refunded): array
{
    return ['id' => 'ch_topup', 'object' => 'charge', 'payment_intent' => 'pi_topup', 'amount' => 2500, 'amount_refunded' => $refunded];
}

test('a refund in flight reserves the credit, and stripe confirming it before or after our status books it once', function () {
    $contract = paidTopUp($this->team);
    $ledger = app(CreditLedger::class);
    FakeStripeHttpClient::install()->respond(200, ['id' => 're_1', 'object' => 'refund', 'amount' => 2500, 'status' => 'pending']);

    withdrawPlan($contract)->assertCreated()->assertJsonPath('outcome', 'refund_pending')->assertJsonPath('refund_due_cents', 2500);
    $refundRows = fn () => $this->team->creditTransactions()->where('type', CreditTransactionType::Refund);
    expect($ledger->balanceUsdMicros($this->team))->toBe(0)->and($refundRows()->count())->toBe(0);

    signedStripeEvent('charge.refunded', topUpCharge(2500))->assertOk();
    expect($ledger->balanceUsdMicros($this->team))->toBe(0)->and($refundRows()->sum('amount_usd_micros'))->toBe(-22_000_000);

    signedStripeEvent('refund.updated', ['id' => 're_1', 'object' => 'refund', 'status' => 'succeeded'])->assertOk();
    signedStripeEvent('charge.refunded', topUpCharge(2500))->assertOk();
    expect($ledger->balanceUsdMicros($this->team))->toBe(0)
        ->and($refundRows()->sum('amount_usd_micros'))->toBe(-22_000_000)
        ->and($refundRows()->sum('paid_cents'))->toBe(2500);
});

test('an owed refund stays reserved until support pays it in the dashboard, which removes nothing twice', function () {
    $contract = paidTopUp($this->team);
    $ledger = app(CreditLedger::class);
    FakeStripeHttpClient::install()->respond(200, ['id' => 're_1', 'object' => 'refund', 'amount' => 2500, 'status' => 'failed']);

    withdrawPlan($contract)->assertCreated()->assertJsonPath('outcome', 'refund_owed');
    expect($ledger->balanceUsdMicros($this->team))->toBe(0);

    signedStripeEvent('charge.refunded', topUpCharge(1000))->assertOk();
    expect($ledger->balanceUsdMicros($this->team))->toBe(0)
        ->and($ledger->positionOf($this->team->creditTransactions()->where('type', CreditTransactionType::Purchase)->sole())['removed_cents'])->toBe(2500);

    signedStripeEvent('charge.refunded', topUpCharge(2500))->assertOk();
    expect($ledger->balanceUsdMicros($this->team))->toBe(0)
        ->and($this->team->creditTransactions()->where('type', CreditTransactionType::Refund)->sum('paid_cents'))->toBe(2500);
});

test('a refund made outside our declarations lowers what a later withdrawal refunds', function () {
    $contract = paidTopUp($this->team);
    signedStripeEvent('charge.refunded', topUpCharge(500))->assertOk();
    $stripe = FakeStripeHttpClient::install()->respond(200, ['id' => 're_1', 'object' => 'refund', 'amount' => 2000, 'status' => 'succeeded']);

    withdrawPlan($contract)->assertCreated()->assertJsonPath('outcome', 'processed')->assertJsonPath('refunded_cents', 2000);

    expect($stripe->lastRequestTo('/v1/refunds')['params'])->toBe(['payment_intent' => 'pi_topup', 'amount' => 2000])
        ->and(app(CreditLedger::class)->balanceUsdMicros($this->team))->toBe(0)
        ->and($this->team->creditTransactions()->where('type', CreditTransactionType::Refund)->sum('paid_cents'))->toBe(2500);

    signedStripeEvent('charge.refunded', topUpCharge(2500))->assertOk();
    expect(app(CreditLedger::class)->balanceUsdMicros($this->team))->toBe(0)
        ->and($this->team->creditTransactions()->where('type', CreditTransactionType::Refund)->sum('paid_cents'))->toBe(2500);
});

test('a disputed top-up backs no credit, even when the dispute arrived before the purchase, until the dispute is won', function () {
    $ledger = app(CreditLedger::class);
    signedStripeEvent('charge.dispute.created', ['id' => 'dp_1', 'object' => 'dispute', 'payment_intent' => 'pi_topup', 'amount' => 1000, 'status' => 'warning_needs_response'])->assertOk();
    $contract = paidTopUp($this->team);

    expect($ledger->balanceUsdMicros($this->team))->toBe(13_200_000)
        ->and(app(AiSpendGate::class)->reserve(new AiSpendRequest($this->team->id, 'job-1', AiCredentialSource::Platform, 'openai', 'gpt-6.1-terra', 20_000_000, 20_000_000, now()->addHour())))
        ->toBe(AiSpendReservation::Refused);

    $stripe = FakeStripeHttpClient::install();
    withdrawPlan($contract)->assertCreated()->assertJsonPath('outcome', 'needs_review');
    expect($stripe->requests)->toBe([]);

    signedStripeEvent('charge.dispute.funds_withdrawn', ['id' => 'dp_1', 'object' => 'dispute', 'payment_intent' => 'pi_topup', 'amount' => 2500, 'status' => 'needs_response'])->assertOk();
    expect($ledger->balanceUsdMicros($this->team))->toBe(0);

    FakeStripeHttpClient::install()->respond(200, ['id' => 're_1', 'object' => 'refund', 'amount' => 2500, 'status' => 'succeeded']);
    signedStripeEvent('charge.dispute.closed', ['id' => 'dp_1', 'object' => 'dispute', 'payment_intent' => 'pi_topup', 'amount' => 2500, 'status' => 'won'])->assertOk();

    expect(BillingContractDeclaration::query()->sole())->outcome->toBe(ContractDeclarationOutcome::Processed)->refunded_cents->toBe(2500)
        ->and($ledger->balanceUsdMicros($this->team))->toBe(0);
});

test('a lost dispute keeps the disputed credit removed', function () {
    $ledger = app(CreditLedger::class);
    paidTopUp($this->team);
    signedStripeEvent('charge.dispute.created', ['id' => 'dp_1', 'object' => 'dispute', 'payment_intent' => 'pi_topup', 'amount' => 2500, 'status' => 'needs_response'])->assertOk();
    signedStripeEvent('charge.dispute.closed', ['id' => 'dp_1', 'object' => 'dispute', 'payment_intent' => 'pi_topup', 'amount' => 2500, 'status' => 'lost'])->assertOk();
    signedStripeEvent('charge.dispute.funds_reinstated', ['id' => 'dp_1', 'object' => 'dispute', 'payment_intent' => 'pi_topup', 'amount' => 2500, 'status' => 'won'])->assertOk();
    signedStripeEvent('charge.dispute.updated', ['id' => 'dp_1', 'object' => 'dispute', 'payment_intent' => 'pi_topup', 'amount' => 1000, 'status' => 'under_review'])->assertOk();

    expect($ledger->balanceUsdMicros($this->team))->toBe(0)
        ->and(BillingDispute::query()->sole()->amount_cents)->toBe(2500)
        ->and(BillingDispute::query()->sole()->status)->toBe('lost');
});
