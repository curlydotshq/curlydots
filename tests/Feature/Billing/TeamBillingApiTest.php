<?php

use App\Models\Team;
use App\Models\User;
use App\Modules\AiCredentials\Models\TeamAiProviderKey;
use App\Modules\AiUsage\Data\AiUsageContext;
use App\Modules\AiUsage\Exceptions\AiCredentialsUnavailableException;
use App\Modules\AiUsage\Exceptions\AiSpendNotAllowedException;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\Enums\ContractKind;
use App\Modules\Billing\Enums\CreditTransactionType;
use App\Modules\Billing\Mail\ContractConfirmationMail;
use App\Modules\Billing\Models\BillingContract;
use App\Modules\Billing\Models\BillingContractDeclaration;
use App\Modules\Billing\Services\CreditLedger;
use App\Modules\Translations\Services\AiTranslationClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use Tests\Support\FakeStripeHttpClient;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    Http::fake(['api.frankfurter.dev/*' => Http::response([
        ['date' => today()->toDateString(), 'base' => 'USD', 'quote' => 'EUR', 'rate' => 0.9],
        ['date' => today()->toDateString(), 'base' => 'USD', 'quote' => 'GBP', 'rate' => 0.8],
    ])]);
    config()->set('billing.enabled', true);
    config()->set('external_services.mode', 'mock');
    config()->set('app.frontend_url', 'https://app.example.test');
    config()->set('cashier.secret', 'sk_test_fake');

    $this->team = Team::factory()->create(['slug' => 'acme']);
    $this->owner = User::factory()->asTeamOwner($this->team)->create();
    app(CreditLedger::class)->grantStarterCredit($this->team);
    $this->member = User::factory()->create();
    $this->team->users()->attach($this->member->id, ['role' => 'admin']);
    $this->business = ['company_name' => 'Acme GmbH', 'vat_id' => 'de 123 456 789'];
    $this->consumer = ['early_start_consent' => true];
    Mail::fake();
});

afterEach(fn () => FakeStripeHttpClient::uninstall());

test('billing endpoints do not exist while billing is disabled', function () {
    config()->set('billing.enabled', false);

    $this->actingAs($this->owner)->getJson('/api/teams/acme/billing')->assertNotFound();
    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/plan-checkout', ['interval' => 'monthly'] + $this->business)->assertNotFound();
    $this->actingAs($this->owner)->getJson('/api/user')->assertJsonPath('billing_enabled', false);
});

test('a new team starts on the free plan with the starter credit', function () {
    AiUsageRecord::factory()->create(['team_id' => $this->team->id, 'billed_usd_micros' => 1_250_000]);

    $this->actingAs($this->owner)->getJson('/api/teams/acme/billing')
        ->assertOk()
        ->assertJsonPath('plan', 'free')
        ->assertJsonPath('can_manage', true)
        ->assertJsonPath('source_key_limit', 1000)
        ->assertJsonPath('credit_balance_usd_micros', 3_750_000)
        ->assertJsonPath('ai_paused', false)
        ->assertJsonPath('ai_markup_percent', 15)
        ->assertJsonPath('cloud_monthly_price_cents', 900)
        ->assertJsonPath('cloud_yearly_price_cents', 9000)
        ->assertJsonPath('credit_top_ups.0', ['net_cents' => 1000, 'credit_usd_micros' => 10_000_000])
        ->assertJsonPath('credit_transactions.0.type', 'starter_grant');
});

test('billing calls AI paused exactly when a translation request is refused, and names the reason', function (?string $subscription, ?string $key, bool $hasCredit, bool $hostedPause, ?string $reason) {
    useAiCredentialKeys();
    if ($subscription !== null) {
        $this->team->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_1', 'stripe_status' => $subscription]);
    }
    if ($key !== null) {
        $factory = TeamAiProviderKey::factory()->for($this->team);
        ($key === 'rejected' ? $factory->rejected() : $factory)->create();
    }
    if (! $hasCredit) {
        AiUsageRecord::factory()->create(['team_id' => $this->team->id, 'billed_usd_micros' => 5_000_000]);
    }
    if ($hostedPause) {
        DB::table('hosted_spend_controls')->update(['paused' => true]);
    }

    $this->actingAs($this->owner)->getJson('/api/teams/acme/billing')
        ->assertOk()
        ->assertJsonPath('ai_paused', $reason !== null)
        ->assertJsonPath('ai_paused_reason', $reason);
    expect($this->team->aiProviderKey()->value('last_used_at'))->toBeNull();

    try {
        app(AiTranslationClient::class)->translate('Translate "Hello" to German.', new AiUsageContext($this->team->id));
        $refused = false;
    } catch (AiCredentialsUnavailableException|AiSpendNotAllowedException) {
        $refused = true;
    }
    expect($refused)->toBe($reason !== null);
})->with([
    'own key on Cloud, no credit' => ['active', 'active', false, false, null],
    'own key on Cloud during the hosted pause' => ['active', 'active', false, true, null],
    'rejected key, with credit' => ['active', 'rejected', true, false, 'key_rejected'],
    'own key on Free, with credit' => [null, 'active', true, false, 'plan_required'],
    'own key, failed payment' => ['past_due', 'active', true, false, 'payment_failed'],
    'no key, failed payment' => ['past_due', null, true, false, 'payment_failed'],
    'no key, no credit' => ['active', null, false, false, 'insufficient_credit'],
    'no key, with credit' => ['active', null, true, false, null],
    'no key, with credit, during the hosted pause' => ['active', null, true, true, 'spend_paused'],
]);

test('personal tokens cannot read billing details or manage purchases even for the owner', function (array $abilities) {
    $this->withToken($this->owner->createToken('cli', $abilities)->plainTextToken);
    $this->getJson('/api/teams/acme/billing')->assertForbidden();
    foreach (['plan-checkout', 'credit-checkout', 'portal', 'subscription/cancel', 'subscription/resume'] as $action) {
        $this->postJson('/api/teams/acme/billing/'.$action)->assertForbidden();
    }
    expect(BillingContract::query()->count())->toBe(0);
})->with([[['mcp:read']], [['*']]]);

test('only the team owner can start purchases', function () {
    $this->actingAs($this->member)->getJson('/api/teams/acme/billing')->assertOk()->assertJsonPath('can_manage', false);

    $this->actingAs($this->member)->postJson('/api/teams/acme/billing/plan-checkout', ['interval' => 'monthly'] + $this->business)->assertForbidden();
    $this->actingAs($this->member)->postJson('/api/teams/acme/billing/credit-checkout', ['net_cents' => 1000] + $this->business)->assertForbidden();
    $this->actingAs($this->member)->postJson('/api/teams/acme/billing/portal')->assertForbidden();
    expect($this->team->subscriptions()->count())->toBe(0);
});

test('purchases reject intervals and amounts that are not offered', function () {
    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/plan-checkout', ['interval' => 'weekly'] + $this->business)
        ->assertUnprocessable()->assertJsonValidationErrors('interval');
    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/credit-checkout', ['net_cents' => 1] + $this->business)
        ->assertUnprocessable()->assertJsonValidationErrors('net_cents');
});

test('in mock mode the cloud plan checkout completes locally without stripe', function () {
    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/plan-checkout', ['interval' => 'yearly', 'locale' => 'de'] + $this->business)
        ->assertCreated()
        ->assertJsonPath('url', 'https://app.example.test/t/acme/billing?checkout=plan&order='.BillingContract::query()->sole()->number);
    expect(BillingContract::query()->sole())
        ->locale->toBe('de')
        ->terms_version->toBe('2026-12-29')
        ->terms_sha256->toBe(hash_file('sha256', resource_path('legal/terms/2026-12-29/de.json')));

    $this->actingAs($this->owner)->getJson('/api/teams/acme/billing')
        ->assertJsonPath('plan', 'cloud')
        ->assertJsonPath('source_key_limit', null)
        ->assertJsonPath('has_billing_account', true);

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/plan-checkout', ['interval' => 'monthly'] + $this->business)->assertStatus(409);
});

test('mock plan confirmations add reference VAT unless reverse charged', function (string $interval, ?string $vatId, string $charged) {
    $buyer = $vatId === null ? $this->consumer : ['vat_id' => $vatId] + $this->business;
    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/plan-checkout', ['interval' => $interval] + $buyer)->assertCreated();

    Mail::assertSent(ContractConfirmationMail::class, fn (ContractConfirmationMail $mail) => str_contains($mail->render(), $charged));
})->with([
    ['monthly', null, 'Charged: €10.71 including €1.71 VAT.'],
    ['yearly', null, 'Charged: €107.10 including €17.10 VAT.'],
    ['yearly', 'DE123456789', 'Charged: €107.10 including €17.10 VAT.'],
    ['yearly', 'ATU12345678', 'Charged: €90.00 including €0.00 VAT.'],
]);

test('in mock mode a credit top-up adds the dollars ordered', function () {
    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/credit-checkout', ['net_cents' => 2500] + $this->business)
        ->assertCreated()
        ->assertJsonPath('url', 'https://app.example.test/t/acme/billing?checkout=credit&order='.BillingContract::query()->sole()->number);

    $purchase = $this->team->creditTransactions()->where('type', CreditTransactionType::Purchase)->sole();
    expect($purchase->amount_usd_micros)->toBe(25_000_000)
        ->and($purchase->paid_cents)->toBe(2781)
        ->and($purchase->paid_currency)->toBe('eur');

    $this->actingAs($this->owner)->getJson('/api/teams/acme/billing')->assertJsonPath('credit_balance_usd_micros', 30_000_000);
});

test('a purchase confirmed on an older terms version is refused before anything is recorded', function () {
    $this->actingAs($this->owner)->getJson('/api/teams/acme/billing')->assertJsonPath('terms_version', '2026-12-29');

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/credit-checkout', ['net_cents' => 1000, 'terms_version' => '2026-01-01'] + $this->business)
        ->assertStatus(409);
    expect(BillingContract::query()->count())->toBe(0);

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/credit-checkout', ['net_cents' => 1000, 'terms_version' => '2026-12-29'] + $this->business)
        ->assertCreated();
});

test('the customer portal needs a billing account', function () {
    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/portal')->assertUnprocessable();
});

test('live plan checkout for a business puts its vat id on the stripe customer and uses the business price', function () {
    config()->set('external_services.mode', 'live');
    $stripe = FakeStripeHttpClient::install()
        ->respond(200, ['id' => 'cus_123', 'object' => 'customer'])
        ->respondWithList()->respondWithList()->respondWithList()
        ->respond(200, ['id' => 'txi_1', 'object' => 'tax_id', 'type' => 'eu_vat', 'value' => 'DE123456789'])
        ->respond(200, ['id' => 'cs_123', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_123']);

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/plan-checkout', ['interval' => 'yearly'] + $this->business)
        ->assertCreated()
        ->assertJsonPath('url', 'https://checkout.stripe.com/c/pay/cs_123');

    expect($stripe->lastRequestTo('/v1/customers')['params'])->toMatchArray([
        'name' => 'Acme GmbH',
        'email' => $this->owner->email,
        'metadata' => ['team' => $this->team->public_id],
    ]);
    expect($stripe->lastRequestTo('/v1/customers/cus_123/tax_ids')['params'])->toBe(['type' => 'eu_vat', 'value' => 'DE123456789']);

    $contract = BillingContract::query()->sole();
    $session = $stripe->lastRequestTo('/v1/checkout/sessions')['params'];
    expect($session['mode'])->toBe('subscription')
        ->and($session['customer'])->toBe('cus_123')
        ->and($session['managed_payments'])->toBe(['enabled' => 'true'])
        ->and($session['subscription_data']['metadata'])->toMatchArray(['type' => 'default', 'contract' => $contract->number])
        ->and($session['metadata'])->toBe(['contract' => $contract->number, 'company_name' => 'Acme GmbH', 'vat_id' => 'DE123456789'])
        ->and($session['success_url'])->toBe('https://app.example.test/t/acme/billing?checkout=plan&order='.BillingContract::query()->sole()->number)
        ->and($session['line_items'])->toBe([['price' => 'price_business_yearly', 'quantity' => 1]])
        ->and($session)->not->toHaveKeys(['submit_type', 'automatic_tax', 'tax_id_collection', 'customer_update', 'invoice_creation', 'custom_text']);
    expect($this->team->fresh()->stripe_id)->toBe('cus_123')
        ->and($contract->is_business)->toBeTrue()
        ->and($contract->early_start_consented_at)->toBeNull()
        ->and($contract->concluded_at)->toBeNull();
});

test('live checkout does not add a vat id stripe already has', function () {
    config()->set('external_services.mode', 'live');
    $this->team->forceFill(['stripe_id' => 'cus_existing'])->save();
    $stripe = FakeStripeHttpClient::install()
        ->respond(200, ['id' => 'cus_existing', 'object' => 'customer', 'name' => 'Acme GmbH'])
        ->respondWithList([['id' => 'txi_1', 'object' => 'tax_id', 'type' => 'eu_vat', 'value' => 'DE123456789']])
        ->respond(200, ['id' => 'cs_1', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_1']);

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/credit-checkout', ['net_cents' => 1000] + $this->business)->assertCreated();

    expect(collect($stripe->requests)->where('method', 'post')->pluck('path')->all())->toBe(['/v1/checkout/sessions']);
});

test('live checkout reports a vat id stripe refuses as a validation error', function () {
    config()->set('external_services.mode', 'live');
    $this->team->forceFill(['stripe_id' => 'cus_existing'])->save();
    FakeStripeHttpClient::install()
        ->respond(200, ['id' => 'cus_existing', 'object' => 'customer', 'name' => 'Acme GmbH'])
        ->respondWithList()->respondWithList()->respondWithList()
        ->respondWithError(400, 'Invalid value for eu_vat.');

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/credit-checkout', ['net_cents' => 1000] + $this->business)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('vat_id');
});

test('live credit checkout for a consumer uses the pay button and the consumer product', function () {
    config()->set('external_services.mode', 'live');
    $this->team->forceFill(['stripe_id' => 'cus_existing'])->save();
    $stripe = FakeStripeHttpClient::install()
        ->respond(200, ['id' => 'cus_existing', 'object' => 'customer', 'name' => $this->team->name])
        ->respondWithList()
        ->respond(200, ['id' => 'cs_456', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_456']);

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/credit-checkout', ['net_cents' => 5000] + $this->consumer)
        ->assertCreated()
        ->assertJsonPath('url', 'https://checkout.stripe.com/c/pay/cs_456');

    $contract = BillingContract::query()->sole();
    $session = $stripe->lastRequestTo('/v1/checkout/sessions')['params'];
    expect($session['mode'])->toBe('payment')
        ->and($contract->stripe_checkout_session_id)->toBe('cs_456')
        ->and($session['submit_type'])->toBe('pay')
        ->and($session['locale'])->toBe('en')
        ->and($session['customer'])->toBe('cus_existing')
        ->and($session['managed_payments'])->toBe(['enabled' => 'true'])
        ->and($session['payment_intent_data']['metadata'])->toBe(['contract' => $contract->number])
        ->and($session['line_items'])->toEqual([[
            'price_data' => [
                'product_data' => [
                    'name' => 'Prepaid AI credit of $50.00',
                    'description' => 'KI-Guthaben: Einmalzahlung, kein Abo. / AI credit: one-time payment, no subscription.',
                    'tax_code' => config('billing.stripe.tax_codes.credit_consumer'),
                ],
                'currency' => 'eur', 'unit_amount' => 4500, 'tax_behavior' => 'exclusive',
            ],
            'quantity' => 1,
        ]])
        ->and($session)->not->toHaveKey('custom_text')
        ->and($session['metadata'])->toBe(['contract' => $contract->number]);
    expect($stripe->lastRequestTo('/v1/customers/cus_existing/tax_ids')['method'])->toBe('get')
        ->and($contract->is_business)->toBeFalse()
        ->and($contract->early_start_consented_at)->not->toBeNull()
        ->and($this->team->creditTransactions()->where('type', CreditTransactionType::Purchase)->count())->toBe(0);
});

test('live plan checkout for a consumer uses the consumer price and stripe\'s subscription button', function () {
    config()->set('external_services.mode', 'live');
    $this->team->forceFill(['stripe_id' => 'cus_existing'])->save();
    $stripe = FakeStripeHttpClient::install()
        ->respond(200, ['id' => 'cus_existing', 'object' => 'customer', 'name' => $this->team->name])
        ->respondWithList()
        ->respond(200, ['id' => 'cs_9', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_9']);

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/plan-checkout', ['interval' => 'monthly', 'locale' => 'de'] + $this->consumer)->assertCreated();

    $session = $stripe->lastRequestTo('/v1/checkout/sessions')['params'];
    expect($session)->not->toHaveKeys(['submit_type', 'custom_text'])
        ->and($session['locale'])->toBe('de')
        ->and($session['line_items'])->toBe([['price' => 'price_consumer_monthly', 'quantity' => 1]])
        ->and(BillingContract::query()->sole()->price_cents)->toBe(900);
});

test('consumers must ask for the early start before paying', function () {
    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/plan-checkout', ['interval' => 'monthly'])
        ->assertUnprocessable()->assertJsonValidationErrors('early_start_consent');
    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/credit-checkout', ['net_cents' => 1000, 'early_start_consent' => false])
        ->assertUnprocessable()->assertJsonValidationErrors('early_start_consent');

    expect(BillingContract::query()->count())->toBe(0);
});

test('live checkout leaves managed payments off when it is disabled', function () {
    config()->set('external_services.mode', 'live');
    config()->set('billing.stripe.managed_payments', false);
    $stripe = FakeStripeHttpClient::install()
        ->respond(200, ['id' => 'cus_123', 'object' => 'customer'])
        ->respondWithList()
        ->respond(200, ['id' => 'cs_123', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_123']);

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/plan-checkout', ['interval' => 'monthly'] + $this->consumer)->assertCreated();

    expect($stripe->lastRequestTo('/v1/checkout/sessions')['params'])->not->toHaveKey('managed_payments');
});

test('live checkout retries stripe outages with backoff', function () {
    config()->set('external_services.mode', 'live');
    Sleep::fake();
    $this->team->forceFill(['stripe_id' => 'cus_existing'])->save();
    $stripe = FakeStripeHttpClient::install()
        ->respond(200, ['id' => 'cus_existing', 'object' => 'customer', 'name' => $this->team->name])
        ->respondWithList()
        ->respondWithError(500)
        ->respondWithError(503)
        ->respond(200, ['id' => 'cs_789', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_789']);

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/plan-checkout', ['interval' => 'monthly'] + $this->consumer)
        ->assertCreated()
        ->assertJsonPath('url', 'https://checkout.stripe.com/c/pay/cs_789');

    expect($stripe->countRequestsTo('/v1/checkout/sessions'))->toBe(3);
    Sleep::assertSequence([Sleep::for(250)->milliseconds(), Sleep::for(500)->milliseconds()]);
});

test('live checkout gives up after repeated stripe outages', function () {
    config()->set('external_services.mode', 'live');
    Sleep::fake();
    $this->team->forceFill(['stripe_id' => 'cus_existing'])->save();
    $stripe = FakeStripeHttpClient::install()->respond(200, ['id' => 'cus_existing', 'object' => 'customer', 'name' => $this->team->name])->respondWithList();
    foreach (range(1, 3) as $attempt) {
        $stripe->respondWithError(502);
    }

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/plan-checkout', ['interval' => 'monthly'] + $this->consumer)
        ->assertStatus(503)
        ->assertJsonPath('message', 'Stripe is not reachable right now. Please try again in a few minutes.');

    expect($stripe->countRequestsTo('/v1/checkout/sessions'))->toBe(3);

    $stripe->respond(200, ['id' => 'cus_existing', 'object' => 'customer', 'name' => $this->team->name])
        ->respondWithList()
        ->respond(200, ['id' => 'cs_retry', 'object' => 'checkout.session', 'url' => 'retry']);
    $this->postJson('/api/teams/acme/billing/plan-checkout', ['interval' => 'monthly'] + $this->consumer)->assertCreated();
    $contract = BillingContract::query()->sole();
    expect($contract->stripe_checkout_session_id)->toBe('cs_retry');
    $keys = collect($stripe->requests)->where('path', '/v1/checkout/sessions')->map(fn ($request) => FakeStripeHttpClient::header($request, 'Idempotency-Key'));
    expect($keys->count())->toBe(4)->and($keys->unique()->values()->all())->toBe(['checkout-'.$contract->number]);
});

test('plan checkout serializes requests and only replaces an expired session', function () {
    config()->set('external_services.mode', 'live');
    $path = '/api/teams/acme/billing/plan-checkout';
    $order = ['interval' => 'monthly'] + $this->consumer;
    $customer = ['id' => 'cus_team', 'object' => 'customer', 'name' => $this->team->name];
    $open = ['id' => 'cs_open', 'object' => 'checkout.session', 'customer' => 'cus_team', 'status' => 'open', 'url' => 'first'];
    $stripe = FakeStripeHttpClient::install()->respond(200, $customer)->respondWithList()->respond(200, $open)
        ->respond(200, $open)->respond(200, $customer)->respondWithList()
        ->respond(200, $open)->respondWithError(400)->respond(200, ['status' => 'complete'] + $open)
        ->respond(200, ['status' => 'complete'] + $open)
        ->respond(200, ['status' => 'expired'] + $open)
        ->respond(200, $customer)->respondWithList()->respond(200, ['id' => 'cs_next', 'url' => 'second'] + $open);

    $this->actingAs($this->owner);
    Cache::lock('billing:checkout:'.$this->team->id, 60)->get(fn () => $this->postJson($path, $order)->assertConflict());
    expect(BillingContract::query()->count())->toBe(0);
    $this->postJson($path, $order)->assertCreated()->assertJsonPath('url', 'first');
    $this->postJson($path, $order)->assertCreated()->assertJsonPath('url', 'first');
    $this->postJson($path, ['interval' => 'yearly'] + $order)->assertConflict();
    $this->postJson($path, $order)->assertConflict();
    expect(BillingContract::query()->sole()->stripe_checkout_session_id)->toBe('cs_open')
        ->and($stripe->countRequestsTo('/v1/checkout/sessions/cs_open/expire'))->toBe(1)
        ->and($stripe->countRequestsTo('/v1/checkout/sessions'))->toBe(1);
    $this->postJson($path, $order)->assertCreated()->assertJsonPath('url', 'second');
    expect($stripe->countRequestsTo('/v1/checkout/sessions'))->toBe(2);

    BillingContract::query()->where('stripe_checkout_session_id', 'cs_next')->update(['concluded_at' => now(), 'stripe_subscription_id' => 'sub_pending']);
    $this->postJson($path, $order)->assertConflict();
});

test('changing interval expires the previous checkout only after verifying the customer and expiry', function () {
    config()->set('external_services.mode', 'live');
    $path = '/api/teams/acme/billing/plan-checkout';
    $customer = ['id' => 'cus_team', 'object' => 'customer', 'name' => $this->team->name];
    $open = ['id' => 'cs_month', 'object' => 'checkout.session', 'customer' => 'cus_team', 'status' => 'open', 'url' => 'monthly'];
    $stripe = FakeStripeHttpClient::install()->respond(200, $customer)->respondWithList()->respond(200, $open)
        ->respond(200, ['customer' => 'cus_other'] + $open)
        ->respond(200, $open)->respond(200, $open)
        ->respond(200, $open)->respond(200, ['status' => 'expired'] + $open)
        ->respond(200, $customer)->respondWithList()->respond(200, ['id' => 'cs_year', 'url' => 'yearly'] + $open);

    $this->actingAs($this->owner)->postJson($path, ['interval' => 'monthly'] + $this->consumer)->assertCreated();
    $yearly = ['interval' => 'yearly'] + $this->consumer;
    $this->postJson($path, $yearly)->assertConflict();
    expect($stripe->countRequestsTo('/v1/checkout/sessions/cs_month/expire'))->toBe(0);
    $this->postJson($path, $yearly)->assertConflict();
    expect(BillingContract::query()->sole()->stripe_checkout_session_id)->toBe('cs_month');
    $this->postJson($path, $yearly)->assertCreated()->assertJsonPath('url', 'yearly');
    expect($stripe->countRequestsTo('/v1/checkout/sessions/cs_month/expire'))->toBe(2)
        ->and($stripe->lastRequestTo('/v1/checkout/sessions')['params']['line_items'][0]['price'])->toBe('price_consumer_yearly');
});

test('changing the buyer closes an outstanding credit checkout before removing its tax ID', function (?string $vatId) {
    config()->set('external_services.mode', 'live');
    $this->team->forceFill(['stripe_id' => 'cus_team'])->save();
    $customer = ['id' => 'cus_team', 'object' => 'customer', 'name' => 'Acme GmbH'];
    $oldId = ['id' => 'txi_old', 'object' => 'tax_id', 'type' => 'eu_vat', 'value' => 'DE123456789'];
    $open = ['id' => 'cs_credit', 'object' => 'checkout.session', 'customer' => 'cus_team', 'status' => 'open', 'url' => 'old'];
    $stripe = FakeStripeHttpClient::install()->respond(200, $customer)->respondWithList([$oldId])->respond(200, $open)
        ->respond(200, $customer)->respondWithList([$oldId])->respondWithList([$open])
        ->respond(200, ['status' => 'expired'] + $open)->respondWithList();
    if ($vatId !== null) {
        $stripe->respond(200, ['id' => 'txi_new', 'object' => 'tax_id', 'type' => 'gb_vat', 'value' => $vatId]);
    }
    $stripe->respond(200, ['id' => 'txi_old', 'object' => 'tax_id', 'deleted' => true]);
    if ($vatId === null) {
        $stripe->respond(200, ['name' => $this->team->name] + $customer);
    }
    $stripe->respond(200, ['id' => 'cs_plan', 'url' => 'new'] + $open);

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/credit-checkout', ['net_cents' => 1000] + $this->business)->assertCreated();
    $buyer = $vatId === null ? $this->consumer : ['vat_id' => $vatId] + $this->business;
    $this->postJson('/api/teams/acme/billing/plan-checkout', ['interval' => 'monthly'] + $buyer)->assertCreated()->assertJsonPath('url', 'new');
    expect(collect($stripe->requests)->where('method', '!=', 'get')->pluck('path')->all())->toBe([
        '/v1/checkout/sessions', '/v1/checkout/sessions/cs_credit/expire',
        ...($vatId === null
            ? ['/v1/customers/cus_team/tax_ids/txi_old', '/v1/customers/cus_team']
            : ['/v1/customers/cus_team/tax_ids', '/v1/customers/cus_team/tax_ids/txi_old']),
        '/v1/checkout/sessions',
    ])->and($stripe->lastRequestTo('/v1/customers/cus_team/tax_ids/txi_old')['method'])->toBe('delete')
        ->and($stripe->lastRequestTo('/v1/customers/cus_team/tax_ids')['params']['value'] ?? null)->toBe($vatId)
        ->and($this->team->fresh()->billing_vat_id)->toBe($vatId);
})->with([null, 'GB123456789']);

test('credit checkout cannot change the VAT identity of a subscription before its webhook', function () {
    config()->set('external_services.mode', 'live');
    $this->team->forceFill(['stripe_id' => 'cus_team', 'billing_vat_id' => 'DE123456789'])->save();
    $stripe = FakeStripeHttpClient::install()->respond(200, ['id' => 'cus_team', 'object' => 'customer'])
        ->respondWithList([['id' => 'txi_old', 'object' => 'tax_id', 'type' => 'eu_vat', 'value' => 'DE123456789']])
        ->respondWithList()->respondWithList([['id' => 'sub_1', 'object' => 'subscription', 'status' => 'active']]);

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/credit-checkout', ['net_cents' => 1000] + $this->consumer)->assertConflict();
    expect(collect($stripe->requests)->pluck('method')->unique()->all())->toBe(['get'])
        ->and($this->team->fresh()->billing_vat_id)->toBe('DE123456789')
        ->and(BillingContract::query()->count())->toBe(0);
});

/**
 * Puts the team on Stripe under a name, as a purchase by that buyer leaves it.
 *
 * @return array<string, mixed> The customer as Stripe returns it.
 */
function existingStripeCustomer(Team $team, string $name, ?string $savedCompany): array
{
    $team->forceFill(['stripe_id' => 'cus_team', 'billing_company_name' => $savedCompany])->save();

    return ['id' => 'cus_team', 'object' => 'customer', 'name' => $name];
}

test('a new buyer is renamed on the existing stripe customer before checkout opens', function (string $action, ?string $from, ?string $to) {
    config()->set('external_services.mode', 'live');
    $customer = existingStripeCustomer($this->team, $from ?? $this->team->name, $from);
    $name = $to ?? $this->team->name;
    $stripe = FakeStripeHttpClient::install()->respond(200, $customer)->respondWithList()
        ->respondWithList()->respondWithList()->respond(200, ['name' => $name] + $customer)
        ->respond(200, ['id' => 'cs_1', 'object' => 'checkout.session', 'url' => 'new']);

    $order = $action === 'credit-checkout' ? ['net_cents' => 1000] : ['interval' => 'monthly'];
    $buyer = $to === null ? $this->consumer : ['company_name' => $to];
    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/'.$action, $order + $buyer)->assertCreated()->assertJsonPath('url', 'new');

    expect(collect($stripe->requests)->where('method', 'post')->pluck('path')->all())->toBe(['/v1/customers/cus_team', '/v1/checkout/sessions'])
        ->and($stripe->lastRequestTo('/v1/customers/cus_team')['params'])->toBe(['name' => $name])
        ->and($this->team->fresh()->billing_company_name)->toBe($to);
})->with(['credit-checkout', 'plan-checkout'])->with([
    'company to consumer' => ['Acme GmbH', null],
    'consumer to company' => [null, 'Acme GmbH'],
    'company to company' => ['Acme GmbH', 'Beta GmbH'],
]);

test('no checkout opens unless stripe takes the new name', function (int $status, array $body, int $expected) {
    config()->set('external_services.mode', 'live');
    Sleep::fake();
    $customer = existingStripeCustomer($this->team, 'Acme GmbH', 'Acme GmbH');
    $stripe = FakeStripeHttpClient::install()->respond(200, $customer)->respondWithList()->respondWithList()->respondWithList();
    foreach (range(1, $status >= 500 ? 3 : 1) as $attempt) {
        $stripe->respond($status, $body + $customer);
    }

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/credit-checkout', ['net_cents' => 1000] + $this->consumer)->assertStatus($expected);
    expect($stripe->countRequestsTo('/v1/checkout/sessions'))->toBe(1)
        ->and($stripe->lastRequestTo('/v1/checkout/sessions')['method'])->toBe('get')
        ->and(BillingContract::query()->count())->toBe(0)
        ->and($this->team->fresh()->billing_company_name)->toBe('Acme GmbH');
})->with([
    'unconfirmed' => [200, [], 409],
    'rejected' => [400, ['error' => ['message' => 'Invalid name.', 'type' => 'invalid_request_error']], 422],
    'outage' => [503, ['error' => ['message' => 'Down.', 'type' => 'api_error']], 503],
]);

test('a new buyer closes the previous buyer\'s open checkout before the rename', function (string $expiry) {
    config()->set('external_services.mode', 'live');
    $customer = existingStripeCustomer($this->team, 'Acme GmbH', 'Acme GmbH');
    BillingContract::factory()->create(['team_id' => $this->team->id, 'company_name' => 'Acme GmbH', 'is_business' => true, 'stripe_checkout_session_id' => 'cs_old', 'concluded_at' => null]);
    $open = ['id' => 'cs_old', 'object' => 'checkout.session', 'customer' => 'cus_team', 'status' => 'open', 'url' => 'old'];
    $stripe = FakeStripeHttpClient::install()->respond(200, $customer)->respondWithList()->respondWithList([$open])
        ->respond(200, ['status' => $expiry] + $open);
    if ($expiry === 'expired') {
        $stripe->respondWithList()->respond(200, ['name' => $this->team->name] + $customer)->respond(200, ['id' => 'cs_new', 'url' => 'new'] + $open);
    }

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/credit-checkout', ['net_cents' => 1000] + $this->consumer)
        ->assertStatus($expiry === 'expired' ? 201 : 409);
    expect(collect($stripe->requests)->where('method', 'post')->pluck('path')->all())->toBe([
        '/v1/checkout/sessions/cs_old/expire',
        ...($expiry === 'expired' ? ['/v1/customers/cus_team', '/v1/checkout/sessions'] : []),
    ]);
})->with(['expired', 'complete']);

test('an open checkout we cannot match to an order blocks a new name', function () {
    config()->set('external_services.mode', 'live');
    $customer = existingStripeCustomer($this->team, 'Acme GmbH', 'Acme GmbH');
    $stripe = FakeStripeHttpClient::install()->respond(200, $customer)->respondWithList()
        ->respondWithList([['id' => 'cs_unknown', 'object' => 'checkout.session', 'customer' => 'cus_team', 'status' => 'open']]);

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/credit-checkout', ['net_cents' => 1000] + $this->consumer)->assertConflict();
    expect(collect($stripe->requests)->pluck('method')->unique()->all())->toBe(['get']);
});

test('a top-up cannot rename the buyer of a subscription before its webhook', function () {
    config()->set('external_services.mode', 'live');
    $customer = existingStripeCustomer($this->team, 'Acme GmbH', 'Acme GmbH');
    $contract = BillingContract::factory()->create(['team_id' => $this->team->id, 'company_name' => 'Acme GmbH', 'is_business' => true, 'stripe_checkout_session_id' => 'cs_plan']);
    $stripe = FakeStripeHttpClient::install()->respond(200, $customer)->respondWithList()->respondWithList()
        ->respondWithList([['id' => 'sub_1', 'object' => 'subscription', 'status' => 'active', 'metadata' => ['contract' => $contract->number]]]);

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/credit-checkout', ['net_cents' => 1000] + $this->consumer)
        ->assertConflict()->assertJsonPath('message', 'Use the company name of the current subscription.');
    expect(collect($stripe->requests)->pluck('method')->unique()->all())->toBe(['get'])
        ->and(BillingContract::query()->count())->toBe(1);
});

test('the buyer of a subscription can top up before its webhook, which also corrects a stale stripe name', function () {
    config()->set('external_services.mode', 'live');
    $customer = existingStripeCustomer($this->team, 'Old GmbH', 'Acme GmbH');
    $contract = BillingContract::factory()->create(['team_id' => $this->team->id, 'company_name' => 'Acme GmbH', 'is_business' => true, 'stripe_checkout_session_id' => 'cs_plan', 'stripe_subscription_id' => 'sub_1', 'concluded_at' => now()]);
    BillingContract::factory()->create(['team_id' => $this->team->id, 'company_name' => 'Acme GmbH', 'is_business' => true, 'stripe_checkout_session_id' => 'cs_other_tab', 'concluded_at' => null]);
    $open = ['id' => 'cs_other_tab', 'object' => 'checkout.session', 'customer' => 'cus_team', 'status' => 'open', 'url' => 'other'];
    $stripe = FakeStripeHttpClient::install()->respond(200, $customer)->respondWithList()->respondWithList([$open])
        ->respondWithList([['id' => 'sub_1', 'object' => 'subscription', 'status' => 'active', 'metadata' => ['contract' => $contract->number]]])
        ->respond(200, ['name' => 'Acme GmbH'] + $customer)
        ->respond(200, ['id' => 'cs_new', 'url' => 'new'] + $open);

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/credit-checkout', ['net_cents' => 1000, 'company_name' => 'Acme GmbH'])
        ->assertCreated()->assertJsonPath('url', 'new');
    expect(collect($stripe->requests)->where('method', 'post')->pluck('path')->all())->toBe(['/v1/customers/cus_team', '/v1/checkout/sessions']);
});

test('credit bought during a plan leaves the plan\'s buyer on stripe and in the saved details', function (?string $savedCompany, array $buyer) {
    config()->set('external_services.mode', 'live');
    existingStripeCustomer($this->team, 'Name entered at Stripe', $savedCompany);
    $this->team->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_1', 'stripe_status' => 'active']);
    $stripe = FakeStripeHttpClient::install()->respond(200, ['id' => 'cs_new', 'object' => 'checkout.session', 'url' => 'new']);

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/credit-checkout', ['net_cents' => 1000] + $buyer)
        ->assertCreated()->assertJsonPath('url', 'new');
    expect(collect($stripe->requests)->where('method', 'post')->pluck('path')->all())->toBe(['/v1/checkout/sessions'])
        ->and($stripe->lastRequestTo('/v1/checkout/sessions')['params']['customer'])->toBe('cus_team')
        ->and($this->team->fresh()->billing_company_name)->toBe($savedCompany);
})->with([
    'details only given to stripe' => [null, ['early_start_consent' => true]],
    'another company' => ['Acme GmbH', ['company_name' => 'Beta GmbH', 'vat_id' => 'DE123456789']],
]);

test('the billing details show what stripe prints on invoices', function (string $name, ?string $businessName, ?string $saved, ?string $expected) {
    config()->set('external_services.mode', 'live');
    $customer = existingStripeCustomer($this->team, $name === 'team' ? $this->team->name : $name, $saved);
    FakeStripeHttpClient::install()->respond(200, ['business_name' => $businessName, 'tax_ids' => ['object' => 'list', 'data' => [['id' => 'txi_1', 'object' => 'tax_id', 'type' => 'eu_vat', 'value' => 'DE123456789']]]] + $customer);

    $this->actingAs($this->owner)->getJson('/api/teams/acme/billing/details')->assertOk()
        ->assertJson(['company_name' => $expected, 'vat_id' => 'DE123456789', 'invoice_name' => $customer['name'], 'country' => null, 'payment_method' => null]);
})->with([
    'company entered at stripe' => ['Stripe GmbH', 'Stripe GmbH', null, 'Stripe GmbH'],
    'renamed at stripe' => ['Renamed GmbH', 'Stripe GmbH', 'Stripe GmbH', 'Renamed GmbH'],
    'cardholder of a consumer' => ['Jane Doe', null, null, null],
    'company given in our app' => ['Acme GmbH', null, 'Acme GmbH', 'Acme GmbH'],
    'old business name of a consumer' => ['team', 'Old GmbH', null, null],
]);

test('the billing details show the address, country and the card that pays the plan', function () {
    config()->set('external_services.mode', 'live');
    $customer = existingStripeCustomer($this->team, 'Acme GmbH', 'Acme GmbH');
    $card = fn (string $last4): array => ['id' => 'pm_'.$last4, 'object' => 'payment_method', 'type' => 'card', 'card' => ['brand' => 'visa', 'last4' => $last4, 'exp_month' => 2, 'exp_year' => 2027]];
    FakeStripeHttpClient::install()->respond(200, [
        'email' => 'billing@acme.test',
        'address' => ['line1' => 'Rue 1', 'line2' => null, 'postal_code' => '75001', 'city' => 'Paris', 'state' => null, 'country' => 'FR'],
        'invoice_settings' => ['default_payment_method' => $card('1111')],
        'subscriptions' => ['object' => 'list', 'data' => [['id' => 'sub_1', 'object' => 'subscription', 'default_payment_method' => $card('4242')]]],
    ] + $customer);

    $this->actingAs($this->owner)->getJson('/api/teams/acme/billing/details')->assertOk()->assertExactJson([
        'company_name' => 'Acme GmbH', 'vat_id' => null, 'invoice_name' => 'Acme GmbH', 'email' => 'billing@acme.test',
        'address' => 'Rue 1, 75001 Paris', 'country' => 'FR',
        'payment_method' => ['type' => 'card', 'brand' => 'visa', 'last4' => '4242', 'exp_month' => 2, 'exp_year' => 2027],
    ]);
});

test('the owner can change the company on future invoices while a plan runs', function (?string $company, ?string $vatId) {
    config()->set('external_services.mode', 'live');
    $customer = existingStripeCustomer($this->team, 'Acme GmbH', 'Acme GmbH');
    $this->team->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_1', 'stripe_status' => 'active']);
    $contract = BillingContract::factory()->create(['team_id' => $this->team->id, 'company_name' => 'Acme GmbH', 'is_business' => true, 'stripe_subscription_id' => 'sub_1', 'concluded_at' => now()]);
    $name = $company ?? $this->team->name;
    $stripe = FakeStripeHttpClient::install()->respondWithList([['id' => 'txi_old', 'object' => 'tax_id', 'type' => 'eu_vat', 'value' => 'DE123456789']]);
    if ($vatId !== null) {
        $stripe->respond(200, ['id' => 'txi_new', 'object' => 'tax_id', 'type' => 'eu_vat', 'value' => $vatId]);
    }
    $stripe->respond(200, ['id' => 'txi_old', 'object' => 'tax_id', 'deleted' => true])->respond(200, ['name' => $name] + $customer)
        ->respond(200, ['name' => $name, 'business_name' => $company, 'tax_ids' => ['object' => 'list', 'data' => $vatId === null ? [] : [['id' => 'txi_new', 'object' => 'tax_id', 'type' => 'eu_vat', 'value' => $vatId]]]] + $customer);

    $this->actingAs($this->owner)->putJson('/api/teams/acme/billing/details', ['company_name' => $company, 'vat_id' => $vatId])
        ->assertOk()->assertJson(['company_name' => $company, 'vat_id' => $vatId, 'invoice_name' => $name]);
    expect(collect($stripe->requests)->where('method', 'post')->last()['params'])->toBe(['name' => $name, 'business_name' => (string) $company])
        ->and($this->team->fresh()->only(['billing_company_name', 'billing_vat_id']))->toBe(['billing_company_name' => $company, 'billing_vat_id' => $vatId])
        ->and($contract->fresh()->company_name)->toBe('Acme GmbH');
})->with(['another company' => ['Beta GmbH', 'ATU12345678'], 'no company' => [null, null]]);

test('a VAT ID that cannot be used changes nothing', function (string $vatId) {
    config()->set('external_services.mode', 'live');
    existingStripeCustomer($this->team, 'Acme GmbH', 'Acme GmbH');
    $stripe = FakeStripeHttpClient::install();
    if ($vatId === 'DE1234') {
        $stripe->respondWithList([['id' => 'txi_old', 'object' => 'tax_id', 'type' => 'eu_vat', 'value' => 'DE123456789']])
            ->respondWithList()->respondWithList()->respondWithError(400, 'Invalid value for eu_vat.');
    }

    $this->actingAs($this->owner)->putJson('/api/teams/acme/billing/details', ['company_name' => 'Beta GmbH', 'vat_id' => $vatId])
        ->assertUnprocessable()->assertJsonValidationErrors('vat_id');
    expect(collect($stripe->requests)->where('method', 'delete')->all())->toBe([])
        ->and($stripe->countRequestsTo('/v1/customers/cus_team'))->toBe(0)
        ->and($this->team->fresh()->billing_company_name)->toBe('Acme GmbH');
})->with(['rejected by stripe' => 'DE1234', 'unsupported country' => 'US123456789']);

test('only the owner can see and change billing details', function () {
    $details = ['company_name' => 'Beta GmbH', 'vat_id' => null, 'country' => 'AT'];
    $this->actingAs($this->member)->putJson('/api/teams/acme/billing/details', $details)->assertForbidden();
    $this->actingAs($this->member)->getJson('/api/teams/acme/billing/details')->assertForbidden();
    expect($this->team->fresh()->billing_country)->toBeNull();
});

test('the owner saves who they buy as before the first purchase, without stripe', function (array $buyer) {
    config()->set('external_services.mode', 'live');
    $stripe = FakeStripeHttpClient::install();

    $this->actingAs($this->owner)->putJson('/api/teams/acme/billing/details', $buyer + ['country' => 'AT'])
        ->assertOk()->assertJson($buyer + ['country' => 'AT']);
    expect($stripe->requests)->toBe([])
        ->and($this->team->fresh()->only(['billing_company_name', 'billing_vat_id', 'billing_country']))
        ->toBe(['billing_company_name' => $buyer['company_name'], 'billing_vat_id' => $buyer['vat_id'], 'billing_country' => 'AT']);
})->with([
    'individual' => [['company_name' => null, 'vat_id' => null]],
    'company' => [['company_name' => 'Acme GmbH', 'vat_id' => 'ATU12345678']],
]);

test('a purchase keeps the saved country', function () {
    $this->actingAs($this->owner)->getJson('/api/teams/acme/billing')->assertJsonPath('billing_country', null);
    $this->putJson('/api/teams/acme/billing/details', ['country' => 'AT'])->assertOk();
    $this->postJson('/api/teams/acme/billing/credit-checkout', ['net_cents' => 1000] + $this->consumer)->assertCreated();
    $this->getJson('/api/teams/acme/billing')->assertJsonPath('billing_country', 'AT');
});

test('billing details need a company name with a VAT ID and a two-letter country', function (array $details, string $field) {
    $this->actingAs($this->owner)->putJson('/api/teams/acme/billing/details', $details)->assertUnprocessable()->assertJsonValidationErrors($field);
    expect($this->team->fresh()->billing_country)->toBeNull();
})->with([
    [['vat_id' => 'DE123456789', 'country' => 'DE'], 'company_name'],
    [['country' => 'Austria'], 'country'],
    [['country' => 'RU'], 'country'],
]);

test('changing the buyer without a running plan closes the previous buyer\'s open checkout first', function () {
    config()->set('external_services.mode', 'live');
    $customer = existingStripeCustomer($this->team, 'Acme GmbH', 'Acme GmbH');
    BillingContract::factory()->create(['team_id' => $this->team->id, 'company_name' => 'Acme GmbH', 'is_business' => true, 'stripe_checkout_session_id' => 'cs_old', 'concluded_at' => null]);
    $open = ['id' => 'cs_old', 'object' => 'checkout.session', 'customer' => 'cus_team', 'status' => 'open', 'url' => 'old'];
    $renamed = ['name' => $this->team->name, 'business_name' => ''] + $customer;
    $stripe = FakeStripeHttpClient::install()->respondWithList()->respondWithList([$open])
        ->respond(200, ['status' => 'expired'] + $open)->respondWithList()->respond(200, $renamed)->respond(200, $renamed);

    $this->actingAs($this->owner)->putJson('/api/teams/acme/billing/details', ['country' => 'AT'])
        ->assertOk()->assertJson(['company_name' => null, 'invoice_name' => $this->team->name]);
    expect(collect($stripe->requests)->where('method', 'post')->pluck('path')->all())->toBe(['/v1/checkout/sessions/cs_old/expire', '/v1/customers/cus_team'])
        ->and($this->team->fresh()->only(['billing_company_name', 'billing_country']))->toBe(['billing_company_name' => null, 'billing_country' => 'AT']);
});

test('a new buyer replaces the previous one once the plan has ended', function () {
    config()->set('external_services.mode', 'live');
    $customer = existingStripeCustomer($this->team, 'Acme GmbH', 'Acme GmbH');
    $this->team->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_1', 'stripe_status' => 'canceled', 'ends_at' => now()->subDay()]);
    $stripe = FakeStripeHttpClient::install()->respond(200, $customer)->respondWithList()->respondWithList()->respondWithList()
        ->respond(200, ['name' => 'Beta GmbH'] + $customer)
        ->respond(200, ['id' => 'cs_new', 'object' => 'checkout.session', 'url' => 'new']);

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/credit-checkout', ['net_cents' => 1000, 'company_name' => 'Beta GmbH'])->assertCreated();
    expect($stripe->lastRequestTo('/v1/customers/cus_team')['params'])->toBe(['name' => 'Beta GmbH'])
        ->and($this->team->fresh()->billing_company_name)->toBe('Beta GmbH');
});

test('an open plan checkout is not offered again under a stale stripe name', function () {
    config()->set('external_services.mode', 'live');
    $customer = existingStripeCustomer($this->team, $this->team->name, null);
    $stale = ['name' => 'Acme GmbH'] + $customer;
    $open = ['id' => 'cs_old', 'object' => 'checkout.session', 'customer' => 'cus_team', 'status' => 'open', 'url' => 'old'];
    $stripe = FakeStripeHttpClient::install()->respond(200, $customer)->respondWithList()->respond(200, $open)
        ->respond(200, $open)->respond(200, $stale)->respond(200, ['status' => 'expired'] + $open)
        ->respond(200, $stale)->respondWithList()->respondWithList()->respondWithList()->respond(200, $customer)
        ->respond(200, ['id' => 'cs_new', 'url' => 'new'] + $open);

    $order = ['interval' => 'monthly'] + $this->consumer;
    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/plan-checkout', $order)->assertCreated()->assertJsonPath('url', 'old');
    $this->postJson('/api/teams/acme/billing/plan-checkout', $order)->assertCreated()->assertJsonPath('url', 'new');
    expect($stripe->lastRequestTo('/v1/customers/cus_team')['params'])->toBe(['name' => $this->team->name]);
});

test('an unpaid delayed checkout can be replaced only once Stripe confirms the matching subscription ended', function () {
    config()->set('external_services.mode', 'live');
    $path = '/api/teams/acme/billing/plan-checkout';
    $order = ['interval' => 'monthly'] + $this->consumer;
    $customer = ['id' => 'cus_team', 'object' => 'customer', 'name' => $this->team->name];
    $open = ['id' => 'cs_first', 'object' => 'checkout.session', 'customer' => 'cus_team', 'status' => 'open', 'url' => 'first'];
    $unpaid = ['status' => 'complete', 'mode' => 'subscription', 'subscription' => 'sub_first', 'payment_status' => 'unpaid'] + $open;
    $subscription = ['id' => 'sub_first', 'customer' => 'cus_team', 'object' => 'subscription'];
    $stripe = FakeStripeHttpClient::install()->respond(200, $customer)->respondWithList()->respond(200, $open)
        ->respond(200, $unpaid)->respond(200, ['status' => 'past_due'] + $subscription)
        ->respond(200, $unpaid)->respond(200, ['status' => 'canceled', 'customer' => 'cus_other'] + $subscription)
        ->respond(200, $unpaid)->respond(200, ['status' => 'incomplete_expired'] + $subscription)
        ->respond(200, $customer)->respondWithList()->respond(200, ['id' => 'cs_second', 'url' => 'second'] + $open);

    $this->actingAs($this->owner)->postJson($path, $order)->assertCreated();
    $this->postJson($path, $order)->assertConflict();
    $this->postJson($path, $order)->assertConflict();
    $this->postJson($path, $order)->assertCreated()->assertJsonPath('url', 'second');
    expect($stripe->countRequestsTo('/v1/checkout/sessions'))->toBe(2);
});

/** A plan whose renewal is unpaid, with the owner's notice sent the given number of days ago. */
function unpaidPlan(Team $team, int $noticeDaysAgo): BillingContract
{
    config()->set('external_services.mode', 'live');
    existingStripeCustomer($team, $team->name, null);
    $team->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_old', 'stripe_status' => 'past_due'])
        ->forceFill(['payment_failure_notified_at' => now()->subDays($noticeDaysAgo)])->save();

    return BillingContract::factory()->create([
        'team_id' => $team->id, 'kind' => ContractKind::Plan, 'billing_interval' => BillingInterval::Monthly,
        'stripe_subscription_id' => 'sub_old', 'concluded_at' => now()->subMonths(2),
    ]);
}

test('buying cloud after the grace period ends the unpaid plan and writes off its invoice', function () {
    $this->freezeSecond();
    $contract = unpaidPlan($this->team, 15);
    $subscription = ['id' => 'sub_old', 'object' => 'subscription', 'customer' => 'cus_team'];
    $customer = ['id' => 'cus_team', 'object' => 'customer', 'name' => $this->team->name];
    $this->actingAs($this->owner)->getJson('/api/teams/acme/billing')
        ->assertJsonPath('plan', 'free')->assertJsonPath('payment_failed', false)->assertJsonPath('ai_paused', false);

    $stripe = FakeStripeHttpClient::install()
        ->respond(200, ['status' => 'past_due'] + $subscription)->respond(200, ['status' => 'canceled'] + $subscription)
        ->respondWithList([['id' => 'in_open', 'object' => 'invoice', 'status' => 'open']])->respond(200, ['id' => 'in_open', 'object' => 'invoice', 'status' => 'void'])
        ->respond(200, $customer)->respondWithList()->respond(200, ['id' => 'cs_new', 'object' => 'checkout.session', 'url' => 'new']);
    $this->postJson('/api/teams/acme/billing/plan-checkout', ['interval' => 'monthly'] + $this->consumer)->assertCreated()->assertJsonPath('url', 'new');

    expect($stripe->lastRequestTo('/v1/subscriptions/sub_old')['method'])->toBe('delete')
        ->and($stripe->lastRequestTo('/v1/invoices')['params'])->toMatchArray(['subscription' => 'sub_old', 'status' => 'open'])
        ->and($stripe->countRequestsTo('/v1/invoices/in_open/void'))->toBe(1)
        ->and($contract->fresh()->ends_at)->not->toBeNull();
    $this->getJson('/api/teams/acme/billing')
        ->assertJsonPath('plan', 'free')->assertJsonPath('subscription_status', 'canceled')
        ->assertJsonPath('payment_failed_downgrade_at', now()->subDay()->toIso8601String());
});

test('an unpaid plan is not ended while the owner can still save it or just paid', function (int $noticeDaysAgo, array $responses) {
    $contract = unpaidPlan($this->team, $noticeDaysAgo);
    $stripe = FakeStripeHttpClient::install();
    foreach ($responses as $response) {
        $stripe->respond(200, $response);
    }

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/plan-checkout', ['interval' => 'monthly'] + $this->consumer)->assertConflict();
    expect(collect($stripe->requests)->where('method', '!=', 'get'))->toBeEmpty()
        ->and($this->team->subscriptions()->sole()->stripe_status)->toBe('past_due')
        ->and($contract->fresh()->ends_at)->toBeNull();
})->with([
    'day 13' => [13, []],
    'paid before the webhook arrived' => [15, [['id' => 'sub_old', 'object' => 'subscription', 'status' => 'active']]],
]);

test('live checkout does not retry when stripe rejects the request', function (int $status) {
    config()->set('external_services.mode', 'live');
    Sleep::fake();
    $this->team->forceFill(['stripe_id' => 'cus_existing'])->save();
    $stripe = FakeStripeHttpClient::install()
        ->respond(200, ['id' => 'cus_existing', 'object' => 'customer', 'name' => $this->team->name])
        ->respondWithList()
        ->respondWithError($status, 'Managed Payments is not enabled for this account.');

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/credit-checkout', ['net_cents' => 1000] + $this->consumer)
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Stripe rejected the billing request. Please try again later or contact support.');

    expect($stripe->countRequestsTo('/v1/checkout/sessions'))->toBe(1);
    Sleep::assertNeverSlept();
})->with([400, 401, 403, 404]);

test('live portal opens a stripe customer portal session', function () {
    config()->set('billing.stripe.portal_configuration', 'bpc_curlydots');
    config()->set('external_services.mode', 'live');
    $this->team->forceFill(['stripe_id' => 'cus_existing'])->save();
    $stripe = FakeStripeHttpClient::install()
        ->respond(200, ['id' => 'bps_1', 'object' => 'billing_portal.session', 'url' => 'https://billing.stripe.com/p/session/bps_1']);

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/portal')
        ->assertCreated()
        ->assertJsonPath('url', 'https://billing.stripe.com/p/session/bps_1');

    expect($stripe->lastRequestTo('/v1/billing_portal/sessions')['params'])->toMatchArray([
        'configuration' => 'bpc_curlydots',
        'customer' => 'cus_existing',
        'return_url' => 'https://app.example.test/t/acme/billing',
    ]);
});

test('consumers can buy without company details', function () {
    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/credit-checkout', ['net_cents' => 1000] + $this->consumer)->assertCreated();

    expect($this->team->fresh()->billing_company_name)->toBeNull()
        ->and($this->team->creditTransactions()->where('type', CreditTransactionType::Purchase)->count())->toBe(1);
});

test('businesses can give a company name and vat id, which is checked and kept', function () {
    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/credit-checkout', ['net_cents' => 1000, 'vat_id' => '123456789'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('vat_id');

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/credit-checkout', ['net_cents' => 1000] + $this->business)
        ->assertCreated();

    $this->actingAs($this->owner)->getJson('/api/teams/acme/billing')
        ->assertJsonPath('billing_company_name', 'Acme GmbH')
        ->assertJsonPath('billing_vat_id', 'DE123456789')
        ->assertJsonPath('terms_url', 'https://curlydots.com/terms')
        ->assertJsonPath('privacy_url', 'https://curlydots.com/privacy');
});

test('in mock mode the owner can cancel at the end of the period and resume before it ends', function () {
    $this->freezeSecond();
    $this->actingAs($this->member)->postJson('/api/teams/acme/billing/subscription/cancel')->assertForbidden();
    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/subscription/cancel')->assertStatus(409);
    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/plan-checkout', ['interval' => 'monthly'] + $this->business)->assertCreated();

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/subscription/cancel')
        ->assertOk()
        ->assertJsonPath('plan', 'cloud')
        ->assertJsonPath('subscription_cancelled', true)
        ->assertJsonPath('subscription_ends_at', now()->addMonth()->toIso8601String());
    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/subscription/cancel')->assertStatus(409);

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/subscription/resume')
        ->assertOk()
        ->assertJsonPath('subscription_cancelled', false)
        ->assertJsonPath('subscription_ends_at', null);
    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/subscription/resume')->assertStatus(409);
});

test('the owner sees when a cancelled plan would end and what is refunded, exactly as cancelling then does it', function (string $interval, int $daysAgo, string $endsAt, int $refundCents) {
    $this->travelTo('2026-12-27 12:00:00');
    $this->actingAs($this->owner)->getJson('/api/teams/acme/billing/subscription/cancellation')->assertStatus(409);
    $this->travelTo(now()->subDays($daysAgo));
    $this->postJson('/api/teams/acme/billing/plan-checkout', ['interval' => $interval] + $this->business)->assertCreated();
    $this->travelTo('2026-12-27 12:00:00');

    $preview = $this->getJson('/api/teams/acme/billing/subscription/cancellation')
        ->assertOk()
        ->assertExactJson(['ends_at' => $endsAt, 'refund_cents' => $refundCents, 'currency' => 'eur'])
        ->json();
    expect(BillingContract::query()->sole()->cancelled_at)->toBeNull();
    $this->actingAs($this->member)->getJson('/api/teams/acme/billing/subscription/cancellation')->assertForbidden();

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/subscription/cancel')
        ->assertOk()
        ->assertJsonPath('subscription_ends_at', $preview['ends_at']);
    expect((int) BillingContractDeclaration::query()->sole()->refund_due_cents)->toBe($refundCents);
})->with([
    'monthly' => ['monthly', 10, '2027-01-17T12:00:00+00:00', 0],
    'yearly in the first year' => ['yearly', 100, '2027-09-18T12:00:00+00:00', 0],
    // Bought 2025-10-23, renewed 2026-10-23: 269 of 365 days are left after the notice ends on 2027-01-27.
    'yearly after the first renewal' => ['yearly', 430, '2027-01-27T12:00:00+00:00', (int) floor(10710 * 269 / 365)],
]);

test('billing says that credit is low only while it is running out and the team needs it', function (int $usedMicros, bool $ownKey, bool $isLow) {
    useAiCredentialKeys();
    if ($ownKey) {
        $this->team->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_1', 'stripe_status' => 'active']);
        TeamAiProviderKey::factory()->for($this->team)->create();
    }
    AiUsageRecord::factory()->create(['team_id' => $this->team->id, 'billed_usd_micros' => $usedMicros]);

    $this->actingAs($this->owner)->getJson('/api/teams/acme/billing')->assertOk()->assertJsonPath('credit_low', $isLow);
})->with([
    'exactly $1.00 left' => [4_000_000, false, false],
    'just under $1.00 left' => [4_000_001, false, true],
    'used up, which has its own message' => [5_000_000, false, false],
    'own key' => [4_900_000, true, false],
]);

test('live cancel asks stripe to stop renewing and keeps the plan until the period ends', function () {
    config()->set('external_services.mode', 'live');
    $this->team->forceFill(['stripe_id' => 'cus_existing'])->save();
    $subscription = $this->team->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_live', 'stripe_status' => 'active']);
    $subscription->items()->create(['stripe_id' => 'si_live', 'stripe_product' => 'prod_cloud', 'stripe_price' => 'price_cloud']);
    $periodEnd = now()->addDays(12)->startOfSecond();
    $stripe = FakeStripeHttpClient::install()
        ->respond(200, ['id' => 'sub_live', 'object' => 'subscription', 'status' => 'active', 'cancel_at_period_end' => true])
        ->respond(200, ['id' => 'si_live', 'object' => 'subscription_item', 'current_period_end' => $periodEnd->timestamp]);

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/subscription/cancel')
        ->assertOk()
        ->assertJsonPath('plan', 'cloud')
        ->assertJsonPath('ai_paused', false)
        ->assertJsonPath('subscription_cancelled', true)
        ->assertJsonPath('subscription_ends_at', $periodEnd->toIso8601String());

    expect($stripe->lastRequestTo('/v1/subscriptions/sub_live')['params'])->toBe(['cancel_at_period_end' => 'true']);
});

test('the billing page shows prices in the currency of the saved country', function (?string $country, string $currency, int $monthly, int $yearly, int $creditPer10000Dollars) {
    $this->team->forceFill(['billing_country' => $country])->save();

    $this->actingAs($this->owner)->getJson('/api/teams/acme/billing')
        ->assertJsonPath('currency', $currency)
        ->assertJsonPath('cloud_monthly_price_cents', $monthly)
        ->assertJsonPath('cloud_yearly_price_cents', $yearly)
        ->assertJsonPath('credit_currency', $currency)
        ->assertJsonPath('credit_price_cents_per_10000_usd', $creditPer10000Dollars);
})->with([
    'no country yet' => [null, 'eur', 900, 9000, 934990],
    'euro country' => ['AT', 'eur', 900, 9000, 934990],
    'cents' => ['GB', 'gbp', 750, 7500, 782080],
    'no cents' => ['JP', 'jpy', 1600, 16000, 1619700],
    'shared currency' => ['LI', 'chf', 850, 8500, 864470],
    'no price in its currency' => ['TR', 'eur', 900, 9000, 934990],
    'dollars' => ['US', 'usd', 1000, 10000, 1000000],
]);

test('stripe charges the local price the buyer reviewed', function () {
    config()->set('external_services.mode', 'live');
    $this->team->forceFill(['stripe_id' => 'cus_team', 'billing_country' => 'GB'])->save();
    $customer = ['id' => 'cus_team', 'object' => 'customer', 'name' => $this->team->name];
    $stripe = FakeStripeHttpClient::install()
        ->respond(200, $customer)->respondWithList()->respond(200, ['id' => 'cs_credit', 'object' => 'checkout.session', 'url' => 'credit'])
        ->respond(200, $customer)->respondWithList()->respond(200, ['id' => 'cs_plan', 'object' => 'checkout.session', 'url' => 'plan']);
    $lineItem = fn (): array => $stripe->lastRequestTo('/v1/checkout/sessions')['params']['line_items'][0]['price_data'];

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/credit-checkout', ['net_cents' => 1234, 'currency' => 'gbp', 'expected_price_cents' => 987] + $this->consumer)->assertCreated();
    expect($lineItem())->toMatchArray(['currency' => 'gbp', 'unit_amount' => 987])->not->toHaveKey('recurring');

    $this->postJson('/api/teams/acme/billing/plan-checkout', ['interval' => 'yearly', 'currency' => 'gbp', 'expected_price_cents' => 7500] + $this->consumer)->assertCreated();
    expect($lineItem())->toMatchArray(['currency' => 'gbp', 'unit_amount' => 7500, 'recurring' => ['interval' => 'year']]);
});

test('an order reviewed at another price or currency is refused', function (string $action, array $order) {
    $this->team->forceFill(['billing_country' => 'US'])->save();

    $this->actingAs($this->owner)->postJson("/api/teams/acme/billing/{$action}", $order + $this->consumer)->assertConflict();
    expect(BillingContract::query()->count())->toBe(0);
})->with([
    'plan price' => ['plan-checkout', ['interval' => 'monthly', 'currency' => 'usd', 'expected_price_cents' => 900]],
    'plan currency' => ['plan-checkout', ['interval' => 'monthly', 'currency' => 'eur', 'expected_price_cents' => 1000]],
    'credit price' => ['credit-checkout', ['net_cents' => 1000, 'currency' => 'usd', 'expected_price_cents' => 999]],
    'euros assumed' => ['credit-checkout', ['net_cents' => 1000]],
]);

test('credit paid in another currency adds the dollar amount ordered', function () {
    $this->team->forceFill(['billing_country' => 'JP'])->save();

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/credit-checkout', ['net_cents' => 2500, 'currency' => 'jpy', 'expected_price_cents' => 4049] + $this->consumer)->assertCreated();

    $purchase = $this->team->creditTransactions()->where('type', CreditTransactionType::Purchase)->sole();
    expect($purchase->amount_usd_micros)->toBe(25_000_000)
        ->and($purchase->paid_currency)->toBe('jpy');
    Mail::assertSent(ContractConfirmationMail::class, function (ContractConfirmationMail $mail): bool {
        $mail->assertSeeInHtml('¥4,049')->assertSeeInHtml('$25.00');

        return true;
    });
});

test('a running plan keeps its price and currency when the list or the country changes', function () {
    $this->team->forceFill(['billing_country' => 'US'])->save();
    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/plan-checkout', ['interval' => 'monthly', 'currency' => 'usd', 'expected_price_cents' => 1000] + $this->consumer)->assertCreated();
    config()->set('billing.local_prices.usd.monthly', 12);
    $this->team->forceFill(['billing_country' => 'GB'])->save();

    $this->getJson('/api/teams/acme/billing')
        ->assertJsonPath('plan', 'cloud')
        ->assertJsonPath('plan_interval', 'monthly')
        ->assertJsonPath('currency', 'usd')
        ->assertJsonPath('cloud_monthly_price_cents', 1000)
        ->assertJsonPath('credit_price_cents_per_10000_usd', 1000000);
});

test('the owner opens the stripe invoice of a contract', function (array $contract, array $responses, ?string $url, string $path) {
    config()->set('external_services.mode', 'live');
    $contract = BillingContract::factory()->create(['team_id' => $this->team->id, 'stripe_checkout_session_id' => 'cs_1', 'concluded_at' => now()] + $contract);
    $stripe = FakeStripeHttpClient::install()->respond(200, $responses);

    $response = $this->actingAs($this->owner)->getJson("/api/teams/acme/billing/contracts/{$contract->number}/invoice");
    $url === null ? $response->assertNotFound() : $response->assertOk()->assertExactJson(['url' => $url]);
    expect($stripe->requests)->toHaveCount(1)->and($stripe->lastRequestTo($path))->not->toBeNull();
    if ($contract->stripe_subscription_id !== null) {
        expect($stripe->requests[0]['params'])->toMatchArray(['subscription' => 'sub_1']);
    }
})->with([
    'credit' => [[], ['id' => 'cs_1', 'object' => 'checkout.session', 'invoice' => ['id' => 'in_1', 'object' => 'invoice', 'hosted_invoice_url' => 'https://invoice.stripe.com/i/1']], 'https://invoice.stripe.com/i/1', '/v1/checkout/sessions/cs_1'],
    'credit without an invoice' => [[], ['id' => 'cs_1', 'object' => 'checkout.session', 'invoice' => null], null, '/v1/checkout/sessions/cs_1'],
    'plan whose renewal is still a draft' => [
        ['kind' => ContractKind::Plan, 'billing_interval' => BillingInterval::Monthly, 'stripe_subscription_id' => 'sub_1'],
        ['object' => 'list', 'has_more' => false, 'data' => [
            ['id' => 'in_3', 'object' => 'invoice', 'hosted_invoice_url' => null],
            ['id' => 'in_2', 'object' => 'invoice', 'hosted_invoice_url' => 'https://invoice.stripe.com/i/2'],
            ['id' => 'in_1', 'object' => 'invoice', 'hosted_invoice_url' => 'https://invoice.stripe.com/i/1'],
        ]],
        'https://invoice.stripe.com/i/2', '/v1/invoices',
    ],
    'plan whose unpaid renewal was voided' => [
        ['kind' => ContractKind::Plan, 'billing_interval' => BillingInterval::Monthly, 'stripe_subscription_id' => 'sub_1'],
        ['object' => 'list', 'has_more' => false, 'data' => [
            ['id' => 'in_2', 'object' => 'invoice', 'status' => 'void', 'hosted_invoice_url' => 'https://invoice.stripe.com/i/2'],
            ['id' => 'in_1', 'object' => 'invoice', 'status' => 'paid', 'hosted_invoice_url' => 'https://invoice.stripe.com/i/1'],
        ]],
        'https://invoice.stripe.com/i/1', '/v1/invoices',
    ],
]);

test('a stripe failure while opening an invoice is shown to the owner', function (int $stripeStatus, int $attempts, int $status) {
    config()->set('external_services.mode', 'live');
    Sleep::fake();
    $contract = BillingContract::factory()->create(['team_id' => $this->team->id, 'stripe_checkout_session_id' => 'cs_1', 'concluded_at' => now()]);
    $stripe = FakeStripeHttpClient::install();
    foreach (range(1, $attempts) as $attempt) {
        $stripe->respondWithError($stripeStatus);
    }

    $this->actingAs($this->owner)->getJson("/api/teams/acme/billing/contracts/{$contract->number}/invoice")->assertStatus($status);
    expect($stripe->requests)->toHaveCount($attempts);
})->with(['rejection' => [404, 1, 422], 'outage' => [500, 3, 503]]);

test('invoices of other teams, unpaid orders and for members stay closed', function () {
    $paid = BillingContract::factory()->create(['team_id' => $this->team->id, 'concluded_at' => now()]);
    $unpaid = BillingContract::factory()->create(['team_id' => $this->team->id, 'concluded_at' => null]);
    $foreign = BillingContract::factory()->create(['concluded_at' => now()]);
    $url = fn (BillingContract $contract): string => "/api/teams/acme/billing/contracts/{$contract->number}/invoice";

    $this->actingAs($this->member)->getJson($url($paid))->assertForbidden();
    $this->actingAs($this->owner)->getJson($url($unpaid))->assertNotFound();
    $this->getJson($url($foreign))->assertNotFound();
    $this->getJson($url($paid))->assertOk()->assertJsonPath('url', 'https://app.example.test/t/acme/billing');
});
