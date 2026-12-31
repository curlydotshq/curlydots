<?php

use App\Models\Team;
use App\Models\User;
use App\Modules\Billing\Enums\CreditTransactionType;
use App\Modules\Billing\Models\BillingContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use Tests\Support\FakeStripeHttpClient;

uses(RefreshDatabase::class);

const PLAN_CHECKOUT = '/api/teams/acme/billing/plan-checkout';
const CREDIT_CHECKOUT = '/api/teams/acme/billing/credit-checkout';

beforeEach(function () {
    Http::preventStrayRequests();
    Http::fake(['api.frankfurter.dev/*' => Http::response([
        ['date' => today()->toDateString(), 'base' => 'USD', 'quote' => 'EUR', 'rate' => 0.9],
        ['date' => today()->toDateString(), 'base' => 'USD', 'quote' => 'GBP', 'rate' => 0.8],
    ])]);
    config()->set('billing.enabled', true);
    config()->set('external_services.mode', 'live');
    config()->set('cashier.secret', 'sk_test_fake');
    config()->set('cache.stores.array.serialize', true);
    Mail::fake();
    Sleep::fake();

    $this->team = Team::factory()->create(['slug' => 'acme']);
    $this->team->forceFill(['stripe_id' => 'cus_team'])->save();
    $this->owner = User::factory()->asTeamOwner($this->team)->create();
    $this->consumer = ['early_start_consent' => true];
    $this->stripe = FakeStripeHttpClient::install();
});

afterEach(fn () => FakeStripeHttpClient::uninstall());

/**
 * Scripts the customer lookup and the session a successful checkout needs.
 */
function respondWithCheckout(FakeStripeHttpClient $stripe, string $session = 'cs_1'): void
{
    $stripe->respond(200, ['id' => 'cus_team', 'object' => 'customer', 'name' => Team::query()->sole()->name])
        ->respondWithList()
        ->respond(200, ['id' => $session, 'object' => 'checkout.session', 'customer' => 'cus_team', 'status' => 'open', 'url' => 'https://checkout.stripe.com/'.$session]);
}

/**
 * The valid catalog with a different monthly price for both kinds of buyer.
 *
 * @return list<array<string, mixed>>
 */
function catalogWithMonthlyPrice(int $net, int $gross): array
{
    $price = ['unit_amount' => $net, 'unit_amount_decimal' => (string) $net, 'metadata.de_gross_cents' => (string) $gross];

    return FakeStripeHttpClient::catalog(['curlydots_consumer_monthly' => $price, 'curlydots_business_monthly' => $price]);
}

test('anyone can read the plan prices, which come from one cached stripe request', function () {
    $prices = [
        'currency' => 'eur',
        'cloud_monthly_price_cents' => 1100,
        'cloud_yearly_price_cents' => 9000,
        'cloud_monthly_gross_cents' => 1309,
        'cloud_yearly_gross_cents' => 10710,
    ];
    $this->stripe->respondWithCatalog(catalogWithMonthlyPrice(1100, 1309));

    $this->getJson('/api/billing/prices')->assertOk()->assertExactJson($prices);
    $this->getJson('/api/billing/prices')->assertOk()->assertExactJson($prices);

    expect($this->stripe->countRequestsTo('/v1/prices'))->toBe(1);
    $request = $this->stripe->lastRequestTo('/v1/prices');
    expect($request['method'])->toBe('get')
        ->and($request['params']['active'])->toBeIn([true, 'true'])
        ->and($request['params']['expand'])->toBe(['data.product'])
        ->and($request['params']['lookup_keys'])->toEqualCanonicalizing([
            'curlydots_consumer_monthly', 'curlydots_consumer_yearly', 'curlydots_consumer_credit',
            'curlydots_business_monthly', 'curlydots_business_yearly', 'curlydots_business_credit',
        ]);

    $this->travel(61)->seconds();
    $this->getJson('/api/billing/prices')->assertOk();
    expect($this->stripe->countRequestsTo('/v1/prices'))->toBe(2);
});

test('public prices work in mock mode without stripe and do not exist while billing is disabled', function () {
    config()->set('external_services.mode', 'mock');
    $this->getJson('/api/billing/prices')->assertOk()->assertJsonPath('cloud_monthly_gross_cents', 1071);
    expect($this->stripe->requests)->toBe([]);

    config()->set('billing.enabled', false);
    $this->getJson('/api/billing/prices')->assertNotFound();
});

test('the overview shows the prices, limits and presets set in stripe', function () {
    $credit = [
        'custom_unit_amount' => ['minimum' => 500, 'maximum' => 20000, 'preset' => 1500],
        'metadata' => ['de_vat_basis_points' => '750', 'presets' => '1550'],
    ];
    $this->stripe->respondWithCatalog(FakeStripeHttpClient::catalog(['curlydots_consumer_credit' => $credit, 'curlydots_business_credit' => $credit]));

    $this->actingAs($this->owner)->getJson('/api/teams/acme/billing')
        ->assertOk()
        ->assertJsonPath('cloud_monthly_price_cents', 900)
        ->assertJsonPath('cloud_yearly_price_cents', 9000)
        ->assertJsonPath('credit_min_cents', 500)
        ->assertJsonPath('credit_max_cents', 20000)
        ->assertJsonPath('credit_top_ups', [['net_cents' => 1550, 'credit_usd_micros' => 15_500_000]]);
});

test('a catalog with an unusable price sells nothing', function (string $key, array $changes) {
    $this->stripe->respondWithCatalog(FakeStripeHttpClient::catalog([$key => $changes]));

    $this->getJson('/api/billing/prices')->assertStatus(503);
    $this->actingAs($this->owner)->postJson(PLAN_CHECKOUT, ['interval' => 'monthly'] + $this->consumer)->assertStatus(503);
    expect(BillingContract::query()->count())->toBe(0);
})->with([
    'missing price' => ['curlydots_business_yearly', ['lookup_key' => 'something_else']],
    'inactive price' => ['curlydots_consumer_monthly', ['active' => false]],
    'other currency' => ['curlydots_consumer_monthly', ['currency' => 'usd']],
    'tax included' => ['curlydots_consumer_monthly', ['tax_behavior' => 'inclusive']],
    'transformed quantity' => ['curlydots_consumer_monthly', ['transform_quantity' => ['divide_by' => 10, 'round' => 'up']]],
    'product not expanded' => ['curlydots_consumer_monthly', ['product' => 'prod_consumer_monthly']],
    'inactive product' => ['curlydots_consumer_credit', ['product.active' => false]],
    'tax code of the other buyer' => ['curlydots_consumer_monthly', ['product.tax_code' => 'txcd_10103001']],
    'product without terms' => ['curlydots_consumer_monthly', ['product.description' => '']],
    'wrong interval' => ['curlydots_consumer_monthly', ['recurring.interval' => 'year']],
    'several intervals' => ['curlydots_consumer_monthly', ['recurring.interval_count' => 3]],
    'metered usage' => ['curlydots_consumer_monthly', ['recurring.usage_type' => 'metered']],
    'free trial' => ['curlydots_consumer_monthly', ['recurring.trial_period_days' => 14]],
    'free plan' => ['curlydots_consumer_monthly', ['unit_amount' => 0, 'unit_amount_decimal' => '0']],
    'fraction of a cent' => ['curlydots_consumer_monthly', ['unit_amount' => null, 'unit_amount_decimal' => '900.5']],
    'different price for businesses' => ['curlydots_business_monthly', ['unit_amount' => 800, 'unit_amount_decimal' => '800']],
    'missing gross price' => ['curlydots_consumer_yearly', ['metadata' => []]],
    'gross price below net' => ['curlydots_consumer_yearly', ['metadata.de_gross_cents' => '8999']],
    'different gross price for businesses' => ['curlydots_business_yearly', ['metadata.de_gross_cents' => '10711']],
    'credit with a fixed price' => ['curlydots_consumer_credit', ['custom_unit_amount' => null, 'unit_amount' => 1000]],
    'recurring credit' => ['curlydots_consumer_credit', ['recurring' => ['interval' => 'month', 'interval_count' => 1, 'usage_type' => 'licensed']]],
    'credit without a maximum' => ['curlydots_consumer_credit', ['custom_unit_amount.maximum' => null]],
    'credit limits reversed' => ['curlydots_consumer_credit', ['custom_unit_amount.minimum' => 100001]],
    'different credit limits for businesses' => ['curlydots_business_credit', ['custom_unit_amount.maximum' => 50000]],
    'missing vat rate' => ['curlydots_consumer_credit', ['metadata' => ['presets' => '1000']]],
    'vat rate that is no number' => ['curlydots_consumer_credit', ['metadata.de_vat_basis_points' => '19%']],
    'preset outside the limits' => ['curlydots_consumer_credit', ['metadata.presets' => '999,2500']],
    'preset that is no number' => ['curlydots_consumer_credit', ['metadata.presets' => '1000, 2500']],
]);

test('while the catalog is unavailable the overview has zero prices and nothing can be bought', function (int $status, int $attempts) {
    $this->stripe->failCatalog($status);

    $this->getJson('/api/billing/prices')->assertStatus(503);
    expect($this->stripe->countRequestsTo('/v1/prices'))->toBe($attempts);

    $this->actingAs($this->owner)->getJson('/api/teams/acme/billing')
        ->assertOk()
        ->assertJsonPath('plan', 'free')
        ->assertJsonPath('cloud_monthly_price_cents', 0)
        ->assertJsonPath('cloud_yearly_price_cents', 0)
        ->assertJsonPath('credit_min_cents', 0)
        ->assertJsonPath('credit_max_cents', 0)
        ->assertJsonPath('credit_top_ups', []);
    $this->postJson(PLAN_CHECKOUT, ['interval' => 'monthly', 'expected_price_cents' => 900] + $this->consumer)->assertStatus(503);
    $this->postJson(CREDIT_CHECKOUT, ['net_cents' => 1000] + $this->consumer)->assertStatus(503);

    expect(BillingContract::query()->count())->toBe(0)
        ->and($this->stripe->countRequestsTo('/v1/checkout/sessions'))->toBe(0);

    $this->stripe->respondWithCatalog(FakeStripeHttpClient::catalog());
    respondWithCheckout($this->stripe);
    $this->postJson(CREDIT_CHECKOUT, ['net_cents' => 1000] + $this->consumer)->assertCreated();
})->with([
    'bad request' => [400, 1],
    'revoked key' => [401, 1],
    'missing permission' => [403, 1],
    'not found' => [404, 1],
    'rate limit' => [429, 3],
    'outage' => [500, 3],
]);

test('a short stripe outage is retried before prices count as unavailable', function () {
    $this->stripe->failCatalog(500, 503, 500);
    $this->getJson('/api/billing/prices')->assertStatus(503);

    expect($this->stripe->countRequestsTo('/v1/prices'))->toBe(3);
    Sleep::assertSequence([Sleep::for(250)->milliseconds(), Sleep::for(500)->milliseconds()]);
});

test('a purchase never uses cached prices when stripe is down', function () {
    $this->getJson('/api/billing/prices')->assertOk();
    $this->stripe->failCatalog(500);

    $this->actingAs($this->owner)->postJson(PLAN_CHECKOUT, ['interval' => 'monthly', 'expected_price_cents' => 900] + $this->consumer)->assertStatus(503);
    expect(BillingContract::query()->count())->toBe(0);
});

test('a plan price that changed after the review is refused until the buyer reviews the new one', function () {
    $this->actingAs($this->owner)->getJson('/api/teams/acme/billing')->assertJsonPath('cloud_monthly_price_cents', 900);
    $this->stripe->respondWithCatalog(catalogWithMonthlyPrice(1100, 1309));

    $this->postJson(PLAN_CHECKOUT, ['interval' => 'monthly', 'expected_price_cents' => 900] + $this->consumer)->assertConflict();
    expect(BillingContract::query()->count())->toBe(0)
        ->and($this->stripe->countRequestsTo('/v1/checkout/sessions'))->toBe(0);

    $this->getJson('/api/teams/acme/billing')->assertJsonPath('cloud_monthly_price_cents', 1100);
    respondWithCheckout($this->stripe);
    $this->postJson(PLAN_CHECKOUT, ['interval' => 'monthly', 'expected_price_cents' => 1100] + $this->consumer)->assertCreated();
    expect(BillingContract::query()->sole()->price_cents)->toBe(1100);
});

test('an open checkout at an older price is not offered again for the new price', function () {
    $this->actingAs($this->owner);
    respondWithCheckout($this->stripe);
    $this->postJson(PLAN_CHECKOUT, ['interval' => 'monthly', 'expected_price_cents' => 900] + $this->consumer)->assertCreated();

    $session = ['id' => 'cs_1', 'object' => 'checkout.session', 'customer' => 'cus_team'];
    $this->stripe->respondWithCatalog(catalogWithMonthlyPrice(1100, 1309))
        ->respond(200, ['status' => 'open', 'url' => 'old'] + $session)
        ->respond(200, ['status' => 'expired'] + $session);
    respondWithCheckout($this->stripe, 'cs_2');
    $this->postJson(PLAN_CHECKOUT, ['interval' => 'monthly', 'expected_price_cents' => 1100] + $this->consumer)
        ->assertCreated()->assertJsonPath('url', 'https://checkout.stripe.com/cs_2');
    expect(BillingContract::query()->orderBy('id')->pluck('price_cents')->all())->toBe([900, 1100])
        ->and($this->stripe->lastRequestTo('/v1/checkout/sessions/cs_1/expire')['method'])->toBe('post');
});

test('the expected plan price must be a positive whole number of cents when given', function (mixed $expected) {
    $this->actingAs($this->owner)->postJson(PLAN_CHECKOUT, ['interval' => 'monthly', 'expected_price_cents' => $expected] + $this->consumer)
        ->assertUnprocessable()->assertJsonValidationErrors('expected_price_cents');
})->with([0, -900, 900.5, 'nine', null]);

test('live credit checkout charges the dollars entered at the day\'s rate on the buyer\'s product', function (int $cents, bool $business, int $price, string $credit) {
    $this->stripe->respond(200, ['id' => 'cus_team', 'object' => 'customer', 'name' => $business ? 'Acme GmbH' : $this->team->name])
        ->respondWithList()
        ->respond(200, ['id' => 'cs_1', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/cs_1']);
    $buyer = $business ? ['company_name' => 'Acme GmbH'] : $this->consumer;

    $this->actingAs($this->owner)->postJson(CREDIT_CHECKOUT, ['net_cents' => $cents] + $buyer)->assertCreated();

    expect($this->stripe->lastRequestTo('/v1/checkout/sessions')['params']['line_items'])->toEqual([[
        'price_data' => [
            'product_data' => [
                'name' => "Prepaid AI credit of {$credit}",
                'description' => 'KI-Guthaben: Einmalzahlung, kein Abo. / AI credit: one-time payment, no subscription.',
                'tax_code' => config('billing.stripe.tax_codes.credit_'.($business ? 'business' : 'consumer')),
            ],
            'currency' => 'eur',
            'unit_amount' => $price,
            'tax_behavior' => 'exclusive',
        ],
        'quantity' => 1,
    ]])->and(BillingContract::query()->sole()->only(['price_cents', 'credit_usd_cents']))->toBe(['price_cents' => $price, 'credit_usd_cents' => $cents]);
})->with([
    'minimum' => [1000, false, 900, '$10.00'],
    'odd cents' => [1379, false, 1241, '$13.79'],
    'odd cents for a business' => [1379, true, 1241, '$13.79'],
    'maximum' => [100000, false, 90000, '$1,000.00'],
]);

test('credit outside the stripe limits or with fractions of a cent is refused', function (mixed $cents) {
    $this->actingAs($this->owner)->postJson(CREDIT_CHECKOUT, ['net_cents' => $cents] + $this->consumer)
        ->assertUnprocessable()->assertJsonValidationErrors('net_cents');
    expect(BillingContract::query()->count())->toBe(0)
        ->and($this->stripe->countRequestsTo('/v1/checkout/sessions'))->toBe(0);
})->with([999, 100001, 0, -1379, 1379.5, 'ten', null]);

test('in mock mode odd cents are credited in full and the same limits apply', function () {
    config()->set('external_services.mode', 'mock');
    $this->actingAs($this->owner)->postJson(CREDIT_CHECKOUT, ['net_cents' => 1379] + $this->consumer)->assertCreated();

    $purchase = $this->team->creditTransactions()->where('type', CreditTransactionType::Purchase)->sole();
    expect($purchase->amount_usd_micros)->toBe(13_790_000)
        ->and($purchase->paid_cents)->toBe(1534);

    foreach ([999, 100001] as $cents) {
        $this->postJson(CREDIT_CHECKOUT, ['net_cents' => $cents] + $this->consumer)->assertUnprocessable()->assertJsonValidationErrors('net_cents');
    }
    $this->postJson(PLAN_CHECKOUT, ['interval' => 'yearly', 'expected_price_cents' => 8999] + $this->consumer)->assertConflict();
    expect(BillingContract::query()->count())->toBe(1);
});

test('the tax rate of a country comes from a stripe checkout that is removed again, once a day', function () {
    $this->stripe->respond(200, ['id' => 'cus_probe', 'object' => 'customer'])
        ->respond(200, ['id' => 'cs_probe', 'object' => 'checkout.session', 'automatic_tax' => ['status' => 'complete'], 'total_details' => ['amount_tax' => 25500]])
        ->respond(200, ['id' => 'cs_probe', 'object' => 'checkout.session', 'status' => 'expired'])
        ->respond(200, ['id' => 'cus_probe', 'object' => 'customer', 'deleted' => true]);

    $this->actingAs($this->owner);
    foreach (range(1, 2) as $visit) {
        $this->getJson('/api/teams/acme/billing/tax-rates/FI')->assertOk()->assertExactJson(['country' => 'FI', 'percent' => 25.5]);
    }

    expect(collect($this->stripe->requests)->where('path', '!=', '/v1/prices')->map(fn (array $request): string => $request['method'].' '.$request['path'])->values()->all())->toBe([
        'post /v1/customers', 'post /v1/checkout/sessions', 'post /v1/checkout/sessions/cs_probe/expire', 'delete /v1/customers/cus_probe',
    ])->and($this->stripe->lastRequestTo('/v1/customers')['params']['shipping']['address']['country'])->toBe('FI')
        ->and($this->stripe->lastRequestTo('/v1/checkout/sessions')['params'])->toMatchArray(['customer' => 'cus_probe', 'managed_payments' => ['enabled' => 'true']]);
});

test('germany and countries taxed by address need no stripe checkout', function (string $country, ?float $percent) {
    $this->actingAs($this->owner)->getJson("/api/teams/acme/billing/tax-rates/{$country}")->assertOk()->assertJson(['country' => $country, 'percent' => $percent]);
    expect($this->stripe->countRequestsTo('/v1/customers'))->toBe(0);
})->with([['DE', 19.0], ['US', null], ['CA', null], ['IN', null]]);

test('a country without tax, or for which stripe returns none, is looked up once', function (array $session, int $status) {
    $this->stripe->respond(200, ['id' => 'cus_probe', 'object' => 'customer'])
        ->respond(200, ['id' => 'cs_probe', 'object' => 'checkout.session'] + $session)
        ->respond(200, ['id' => 'cs_probe', 'object' => 'checkout.session', 'status' => 'expired'])
        ->respond(200, ['id' => 'cus_probe', 'object' => 'customer', 'deleted' => true]);

    $this->actingAs($this->owner);
    foreach (range(1, 2) as $visit) {
        $this->getJson('/api/teams/acme/billing/tax-rates/BR')->assertStatus($status);
    }
    expect($this->stripe->countRequestsTo('/v1/checkout/sessions'))->toBe(1);
})->with([
    'no tax' => [['automatic_tax' => ['status' => 'complete'], 'total_details' => ['amount_tax' => 0]], 200],
    'unknown' => [['automatic_tax' => ['status' => 'requires_location_inputs']], 503],
]);

test('a failed tax lookup is not kept and still removes its customer', function (int $status, int $attempts, int $expected) {
    Sleep::fake();
    $this->stripe->respond(200, ['id' => 'cus_probe', 'object' => 'customer']);
    foreach (range(1, $attempts) as $attempt) {
        $this->stripe->respondWithError($status);
    }
    $this->stripe->respond(200, ['id' => 'cus_probe', 'object' => 'customer', 'deleted' => true])->respondWithError(400);

    $this->actingAs($this->owner)->getJson('/api/teams/acme/billing/tax-rates/FR')->assertStatus($expected);
    expect($this->stripe->countRequestsTo('/v1/checkout/sessions'))->toBe($attempts)
        ->and($this->stripe->lastRequestTo('/v1/customers/cus_probe')['method'])->toBe('delete');
    $this->getJson('/api/teams/acme/billing/tax-rates/FR')->assertUnprocessable();
})->with([[400, 1, 422], [503, 3, 503]]);
