<?php

use App\Models\Team;
use App\Models\User;
use App\Modules\AiUsage\Contracts\AiSpendGate;
use App\Modules\AiUsage\Data\AiSpendRequest;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Enums\AiSpendReservation;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\Enums\CreditTransactionType;
use App\Modules\Billing\Enums\TeamPlan;
use App\Modules\Billing\Mail\ContractConfirmationMail;
use App\Modules\Billing\Mail\ContractDeclarationReceiptMail;
use App\Modules\Billing\Mail\ContractDeclarationSupportMail;
use App\Modules\Billing\Mail\ContractDeclarationVerificationMail;
use App\Modules\Billing\Models\BillingContract;
use App\Modules\Billing\Models\BillingContractDeclaration;
use App\Modules\Billing\Models\CreditTransaction;
use App\Modules\Billing\Services\CreditLedger;
use App\Modules\Billing\Services\TeamBilling;
use App\Modules\Billing\Services\TermsVersions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeStripeHttpClient;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('billing.enabled', true);
    config()->set('billing.credits.starter_grant_usd_micros', 0);
    config()->set('external_services.mode', 'mock');
    config()->set('cashier.secret', 'sk_test_fake');
    Carbon::setTestNow('2026-12-10 12:00:00');
    Mail::fake();
    config(['billing.support_email' => 'support@example.org', 'billing.support_phone' => '+49 30 000000']);

    $this->team = Team::factory()->create(['slug' => 'acme']);
    $this->team->forceFill(['stripe_id' => 'cus_team'])->save();
    $this->owner = User::factory()->asTeamOwner($this->team)->create(['email' => 'owner@acme.test', 'name' => 'Olga Owner']);
});

afterEach(function () {
    Carbon::setTestNow();
    FakeStripeHttpClient::uninstall();
});

/**
 * A concluded €25 top-up that bought $22 of credit.
 */
function concludedTopUp(Team $team, string $concludedAt = '2026-12-05 12:00:00', bool $business = false): BillingContract
{
    $session = 'cs_'.Str::random(8);
    $paymentIntent = 'pi_'.Str::random(8);
    $factory = BillingContract::factory();
    $contract = ($business ? $factory->business() : $factory)->create([
        'team_id' => $team->id,
        'buyer_email' => 'buyer@acme.test',
        'stripe_checkout_session_id' => $session,
        'stripe_payment_intent_id' => $paymentIntent,
        'concluded_at' => $concludedAt,
    ]);
    CreditTransaction::factory()->purchase()->create([
        'team_id' => $team->id,
        'amount_usd_micros' => 22_000_000,
        'paid_cents' => 2500,
        'stripe_checkout_session_id' => $session,
        'stripe_payment_intent_id' => $paymentIntent,
    ]);

    return $contract;
}

function concludedPlan(Team $team, BillingInterval $interval, string $concludedAt, bool $business = false): BillingContract
{
    $team->subscriptions()->create([
        'type' => TeamBilling::SUBSCRIPTION_TYPE,
        'stripe_id' => 'sub_plan',
        'stripe_status' => 'active',
        'stripe_price' => 'price_cloud_'.$interval->value,
    ]);
    $factory = BillingContract::factory()->plan($interval);

    return ($business ? $factory->business() : $factory)->create([
        'team_id' => $team->id,
        'buyer_email' => 'buyer@acme.test',
        'stripe_subscription_id' => 'sub_plan',
        'concluded_at' => $concludedAt,
    ]);
}

/**
 * @param  array<string, string>  $overrides
 */
function sendDeclaration(string $type, BillingContract|string $contract, array $overrides = []): TestResponse
{
    return declareAndConfirm($type, $overrides + [
        'name' => 'Bea Buyer',
        'contract_number' => is_string($contract) ? $contract : $contract->number,
        'email' => 'buyer@acme.test',
    ]);
}

test('withdrawal waits for open holds, blocks new work and refunds only the unused remainder', function () {
    $contract = concludedTopUp($this->team);
    $gate = app(AiSpendGate::class);
    $request = fn (string $key) => new AiSpendRequest($this->team->id, $key, AiCredentialSource::Platform, 'openai', 'gpt-6.1-terra', 200_000, 200_000, now()->addHour());
    expect($gate->reserve($request('pending')))->toBe(AiSpendReservation::Held);
    sendDeclaration('withdraw', $contract)->assertCreated();
    expect($contract->refresh()->processing_declaration_id)->not->toBeNull()
        ->and($gate->reserve($request('new')))->toBe(AiSpendReservation::Refused)
        ->and($this->team->creditTransactions()->count())->toBe(1);
    $gate->settle('pending', AiUsageRecord::factory()->create([
        'team_id' => $this->team->id, 'list_price_usd_micros' => 1_000_000, 'billed_usd_micros' => 1_100_000,
    ]));
    $this->travel(15)->minutes();
    $this->artisan('billing:retry-declarations')->assertSuccessful();
    expect(BillingContractDeclaration::query()->sole()->refunded_cents)->toBe(2375)
        ->and(app(CreditLedger::class)->balanceUsdMicros($this->team))->toBe(0);
});

test('a consumer withdraws a top-up without login and gets back the share of the credit not used', function () {
    $contract = concludedTopUp($this->team);
    AiUsageRecord::factory()->create(['team_id' => $this->team->id, 'billed_usd_micros' => 5_500_000]);

    sendDeclaration('withdraw', $contract, ['contract_number' => strtolower($contract->number), 'email' => 'BUYER@acme.test'])
        ->assertCreated()
        ->assertJsonPath('outcome', 'processed')
        ->assertJsonPath('refunded_cents', 1875)
        ->assertJsonPath('received_at', now()->toIso8601String());

    expect($contract->fresh()->withdrawn_at)->not->toBeNull()
        ->and($this->team->creditTransactions()->where('type', CreditTransactionType::Refund)->sole())
        ->amount_usd_micros->toBe(-16_500_000)
        ->paid_cents->toBe(1875);
    Mail::assertSent(ContractDeclarationReceiptMail::class, fn (ContractDeclarationReceiptMail $mail) => $mail->hasTo('BUYER@acme.test')
        && $mail->hasBcc('support@example.org'));
    expect(BillingContractDeclaration::query()->sole())
        ->name->toBe('Bea Buyer')
        ->type->value->toBe('withdrawal');
});

test('usage draws on the oldest top-up first, so withdrawing a newer one refunds it in full', function () {
    concludedTopUp($this->team);
    $newer = BillingContract::factory()->create([
        'team_id' => $this->team->id, 'buyer_email' => 'buyer@acme.test', 'stripe_checkout_session_id' => 'cs_new',
        'stripe_payment_intent_id' => 'pi_new', 'concluded_at' => now()->subDay(), 'price_cents' => 1000,
    ]);
    CreditTransaction::factory()->purchase()->create([
        'team_id' => $this->team->id, 'amount_usd_micros' => 8_800_000, 'paid_cents' => 1000,
        'stripe_checkout_session_id' => 'cs_new', 'stripe_payment_intent_id' => 'pi_new',
    ]);
    AiUsageRecord::factory()->create(['team_id' => $this->team->id, 'billed_usd_micros' => 20_000_000]);

    sendDeclaration('withdraw', $newer)->assertCreated()->assertJsonPath('refunded_cents', 1000);
});

test('a withdrawal after the 14 days, by a business, or for an unknown contract is recorded and left to support', function () {
    $contract = concludedTopUp($this->team, '2026-11-20 12:00:00');
    sendDeclaration('withdraw', $contract)->assertCreated()->assertJsonPath('outcome', 'withdrawal_period_over');

    $business = concludedTopUp($this->team, business: true);
    sendDeclaration('withdraw', $business)->assertCreated()->assertJsonPath('outcome', 'not_consumer');

    sendDeclaration('withdraw', $business, ['email' => 'stranger@example.test'])->assertCreated()->assertJsonPath('outcome', 'unmatched');
    sendDeclaration('withdraw', 'CD-NOPE')->assertCreated()->assertJsonPath('outcome', 'unmatched');

    expect($this->team->creditTransactions()->where('type', CreditTransactionType::Refund)->count())->toBe(0)
        ->and(BillingContractDeclaration::query()->count())->toBe(4);
    Mail::assertSent(ContractDeclarationReceiptMail::class, 4);
    Mail::assertSent(ContractDeclarationSupportMail::class, 4);
    Mail::assertNotSent(ContractDeclarationVerificationMail::class);
});

test('withdrawing a monthly plan ends it now and refunds the days not used', function () {
    $contract = concludedPlan($this->team, BillingInterval::Monthly, '2026-12-07 12:00:00');

    sendDeclaration('withdraw', $contract)->assertCreated()->assertJsonPath('refunded_cents', 967);

    expect(app(TeamBilling::class)->plan($this->team->fresh()))->toBe(TeamPlan::Free)
        ->and($contract->fresh()->withdrawn_at)->not->toBeNull();
    sendDeclaration('withdraw', $contract)->assertCreated()->assertJsonPath('outcome', 'already_ended');
});

test('cancelling a plan ends it at the end of the billing month or the first year', function (BillingInterval $interval, string $concludedAt, string $endsAt) {
    $contract = concludedPlan($this->team, $interval, $concludedAt);

    sendDeclaration('cancel', $contract)
        ->assertCreated()
        ->assertJsonPath('outcome', 'processed')
        ->assertJsonPath('effective_at', Carbon::parse($endsAt)->toIso8601String())
        ->assertJsonPath('refund_due_cents', 0)
        ->assertJsonPath('refunded_cents', null);

    expect(app(TeamBilling::class)->subscription($this->team->fresh())->ends_at->toDateTimeString())->toBe($endsAt);
    sendDeclaration('cancel', $contract)->assertCreated()->assertJsonPath('outcome', 'already_ended');
})->with([
    'monthly' => [BillingInterval::Monthly, '2026-11-25 12:00:00', '2026-12-25 12:00:00'],
    'yearly in its first year' => [BillingInterval::Yearly, '2026-03-01 12:00:00', '2027-03-01 12:00:00'],
]);

test('after its first year a yearly plan ends one month after cancelling, with the rest refunded, for consumers and businesses', function (bool $business) {
    $contract = concludedPlan($this->team, BillingInterval::Yearly, '2025-03-01 12:00:00', $business);

    sendDeclaration('cancel', $contract)
        ->assertCreated()
        ->assertJsonPath('effective_at', '2027-01-10T12:00:00+00:00')
        ->assertJsonPath('refunded_cents', 1467);

    expect(app(TeamBilling::class)->subscription($this->team->fresh())->ends_at->toDateTimeString())->toBe('2027-01-10 12:00:00');
})->with(['consumer' => false, 'business' => true]);

test('live: cancelling a renewed yearly plan schedules the end in stripe and refunds the rest of the year', function (bool $priorRefund) {
    config()->set('external_services.mode', 'live');
    $contract = concludedPlan($this->team, BillingInterval::Yearly, '2025-03-01 12:00:00');
    $subscription = [
        'id' => 'sub_plan', 'object' => 'subscription', 'status' => 'active',
        'items' => ['object' => 'list', 'data' => [['id' => 'si_1', 'object' => 'subscription_item',
            'current_period_start' => Carbon::parse('2026-03-01 12:00:00')->timestamp,
            'current_period_end' => Carbon::parse('2027-03-01 12:00:00')->timestamp]]],
        'latest_invoice' => ['id' => 'in_1', 'object' => 'invoice', 'amount_paid' => 9000, 'payments' => ['object' => 'list', 'data' => [
            ['object' => 'invoice_payment', 'status' => 'paid', 'payment' => ['type' => 'payment_intent', 'payment_intent' => 'pi_year']],
        ]]],
    ];
    $stripe = FakeStripeHttpClient::install()
        ->respond(200, $subscription)
        ->respond(200, $subscription)
        ->respond(200, ['id' => 'sub_plan', 'object' => 'subscription', 'status' => 'active', 'cancel_at' => Carbon::parse('2027-01-10 12:00:00')->timestamp])
        ->respond(200, ['id' => 're_1', 'object' => 'refund', 'amount' => 1232, 'status' => 'succeeded']);

    if ($priorRefund) {
        app(CreditLedger::class)->recordRefund('pi_year', 9000, 200);
        sendDeclaration('cancel', $contract)->assertCreated()->assertJsonPath('outcome', 'needs_review');
        expect($stripe->countRequestsTo('/v1/refunds'))->toBe(0);

        return;
    }

    sendDeclaration('cancel', $contract)->assertCreated()->assertJsonPath('refunded_cents', 1232);

    Mail::assertSent(ContractDeclarationVerificationMail::class, fn (ContractDeclarationVerificationMail $mail): bool => $mail->endsAt?->toDateTimeString() === '2027-01-10 12:00:00');
    expect($stripe->lastRequestTo('/v1/subscriptions/sub_plan')['params'])->toMatchArray([
        'cancel_at' => (string) Carbon::parse('2027-01-10 12:00:00')->timestamp,
        'proration_behavior' => 'none',
    ])->and($stripe->lastRequestTo('/v1/refunds')['params'])->toBe(['payment_intent' => 'pi_year', 'amount' => 1232]);
})->with([false, true]);

test('live: a refund stripe refuses is recorded as owed for support, with the withdrawal in effect and the credit reserved', function () {
    config()->set('external_services.mode', 'live');
    $contract = concludedTopUp($this->team);
    $stripe = FakeStripeHttpClient::install()->respondWithError(400, 'Charge already refunded.');

    sendDeclaration('withdraw', $contract)
        ->assertCreated()
        ->assertJsonPath('outcome', 'refund_owed')
        ->assertJsonPath('refund_due_cents', 2500)
        ->assertJsonPath('refunded_cents', null);

    expect($stripe->countRequestsTo('/v1/refunds'))->toBe(1)
        ->and($contract->fresh()->withdrawn_at)->not->toBeNull()
        ->and($contract->fresh()->processing_declaration_id)->toBeNull()
        ->and($this->team->creditTransactions()->where('type', CreditTransactionType::Refund)->count())->toBe(0)
        ->and(app(CreditLedger::class)->balanceUsdMicros($this->team))->toBe(0);
    $this->artisan('billing:retry-declarations')->assertSuccessful();
    expect($stripe->countRequestsTo('/v1/refunds'))->toBe(1);
    Mail::assertSent(ContractDeclarationReceiptMail::class, 1);
});

test('stripe reporting our own refund afterwards books no credit twice', function () {
    $contract = concludedTopUp($this->team);
    sendDeclaration('withdraw', $contract)->assertCreated()->assertJsonPath('refunded_cents', 2500);

    app(CreditLedger::class)->recordRefund((string) $contract->stripe_payment_intent_id, 2500, 2500);

    expect($this->team->creditTransactions()->where('type', CreditTransactionType::Refund)->sum('amount_usd_micros'))->toBe(-22_000_000);
});

test('the owner cancels in the billing settings through the same contract flow', function () {
    concludedPlan($this->team, BillingInterval::Monthly, '2026-11-25 12:00:00');

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/subscription/cancel')
        ->assertOk()
        ->assertJsonPath('subscription_cancelled', true)
        ->assertJsonPath('subscription_ends_at', '2026-12-25T12:00:00+00:00');

    expect(BillingContractDeclaration::query()->sole())->email->toBe('owner@acme.test')->outcome->value->toBe('processed');

    $this->actingAs($this->owner)->postJson('/api/teams/acme/billing/subscription/resume')->assertOk()->assertJsonPath('subscription_cancelled', false);
});

test('the public forms validate input and do not exist while billing is disabled', function () {
    $this->postJson('/api/contracts/cancel', ['name' => '', 'email' => 'no', 'cancellation_kind' => 'whenever', 'requested_effective_date' => '1.2.2027', 'locale' => 'fr'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name', 'email', 'cancellation_kind', 'requested_effective_date', 'locale'])
        ->assertJsonMissingValidationErrors(['contract_number']);

    $this->getJson('/api/contracts')->assertNoContent();

    config()->set('billing.enabled', false);
    sendDeclaration('cancel', 'CD-ANY')->assertNotFound();
    $this->getJson('/api/contracts')->assertNotFound();
});

test('the confirmation email carries the contract, the early-start consent and the withdrawal and cancellation links', function () {
    config()->set('app.frontend_url', 'https://app.example.test');
    $contract = concludedPlan($this->team, BillingInterval::Yearly, '2026-12-09 12:00:00');

    $html = (new ContractConfirmationMail($contract))->render();

    expect($html)->toContain($contract->number)
        ->toContain('€90.00 per year plus VAT')
        ->toContain('the plan continues indefinitely and is billed yearly in advance')
        ->toContain(e(BillingContract::earlyStartConsent('en')))
        ->toContain('until 23 December 2026')
        ->toContain('https://app.example.test/withdraw?contract='.$contract->number)
        ->toContain('Cancel contracts here')
        ->toContain('+49 30 000000');
});

/**
 * Sends the contract's confirmation through the array mailer and returns its
 * attachments as file name => content.
 *
 * @return array<string, string>
 */
function sentTermsAttachments(BillingContract $contract): array
{
    $mailer = (new MailManager(app()))->mailer('array');
    $mailer->to($contract->buyer_email)->send(new ContractConfirmationMail($contract));
    $message = $mailer->getSymfonyTransport()->messages()->last()->getOriginalMessage();

    return collect($message->getAttachments())->mapWithKeys(fn ($part): array => [$part->getFilename() => $part->getBody()])->all();
}

test('the confirmation attaches the accepted terms in the contract language, with the withdrawal notice and model form', function (string $locale, string $file, array $expected) {
    $contract = BillingContract::factory()->plan()->state(['locale' => $locale])->create(['team_id' => $this->team->id, 'concluded_at' => now()]);

    $attachments = sentTermsAttachments($contract);

    expect(array_keys($attachments))->toBe([$file])
        ->and($contract->terms_version)->toBe('2026-12-29')
        ->and($contract->terms_sha256)->toBe(hash_file('sha256', resource_path("legal/terms/2026-12-29/{$locale}.json")));
    foreach ([...$expected, $contract->number] as $text) {
        expect($attachments[$file])->toContain(e($text));
    }
})->with([
    'english' => ['en', 'CurlyDots-terms-2026-12-29.html', ['Version 2026-12-29', 'we are the seller and your contractual partner', '17. Right of withdrawal for consumers', 'Model withdrawal form', '6. Term, billing and cancellation']],
    'german' => ['de', 'CurlyDots-AGB-2026-12-29.html', ['Version 2026-12-29', 'wir sind Verkäufer und Ihr Vertragspartner', '17. Widerrufsbelehrung für Verbraucher', 'Muster-Widerrufsformular', 'Abrechnungsmonat']],
]);

test('a resent confirmation keeps the terms version of the purchase, and edited terms are never sent', function () {
    config()->set('billing.terms_version', '2026-12-21a');
    $contract = BillingContract::factory()->plan()->create(['team_id' => $this->team->id, 'concluded_at' => now()]);
    $source = sys_get_temp_dir().'/terms-source-'.uniqid();
    mkdir($source);
    foreach (['en-US', 'de-DE'] as $file) {
        $legal = json_decode((string) file_get_contents(resource_path('legal/terms/2026-12-21a/'.substr($file, 0, 2).'.json')), true);
        $legal['terms']['title'] = 'Newer terms';
        file_put_contents("{$source}/{$file}.json", json_encode(['legal' => ['terms' => $legal['terms']]]));
    }

    try {
        $this->artisan('billing:snapshot-terms', ['version' => '2099-01-01'])->assertFailed();
        $this->artisan('billing:snapshot-terms', ['version' => '2099-01-01', '--source' => $source])->assertSuccessful();
        $this->artisan('billing:snapshot-terms', ['version' => '2099-01-01', '--source' => $source])->assertFailed();
        config()->set('billing.terms_version', '2099-01-01');

        $attachments = sentTermsAttachments($contract->fresh());
        expect(array_keys($attachments))->toBe(['CurlyDots-terms-2026-12-21a.html'])
            ->and(reset($attachments))->not->toContain('Newer terms')
            ->and(BillingContract::factory()->create()->terms_version)->toBe('2099-01-01');

        $contract->forceFill(['terms_sha256' => str_repeat('0', 64)])->save();
        expect(fn () => sentTermsAttachments($contract->fresh()))->toThrow(RuntimeException::class, 'changed after it was accepted');
    } finally {
        File::deleteDirectory(resource_path('legal/terms/2099-01-01'));
        File::deleteDirectory($source);
    }
});

test('the receipt states when the declaration arrived and what happens to the contract', function () {
    $contract = concludedTopUp($this->team);
    sendDeclaration('cancel', $contract)->assertCreated();

    $html = (new ContractDeclarationReceiptMail(BillingContractDeclaration::query()->sole()))->render();

    expect($html)->toContain('10 December 2026, 12:00:00 UTC')
        ->toContain('Your contract ends on 10 December 2026.')
        ->toContain('We are refunding €25.00');
});

test('without a contract number, the name and email of the buyer or team owner identify a single running contract', function (string $name, string $email) {
    $contract = concludedPlan($this->team, BillingInterval::Monthly, '2026-11-25 12:00:00');
    $contract->forceFill(['buyer_user_id' => User::factory()->create(['name' => 'Bea Buyer'])->id])->save();

    sendDeclaration('cancel', $contract, ['contract_number' => '', 'name' => $name, 'email' => $email])
        ->assertCreated()
        ->assertJsonPath('outcome', 'processed')
        ->assertJsonPath('contract_number', $contract->number)
        ->assertJsonPath('requested_effective_date', null)
        ->assertJsonPath('effective_at', '2026-12-25T12:00:00+00:00');

    expect($contract->fresh()->cancelled_at)->not->toBeNull();
})->with([
    'buyer' => ['bea buyer', 'Buyer@Acme.test'],
    'team owner' => ['  Olga   Owner ', 'owner@acme.test'],
]);

test('without a contract number, an ambiguous or unconfirmed match goes to review and changes no contract', function () {
    $plan = concludedPlan($this->team, BillingInterval::Monthly, '2026-11-25 12:00:00');
    $topUp = concludedTopUp($this->team);

    sendDeclaration('cancel', $plan, ['contract_number' => '', 'name' => 'Olga Owner', 'email' => 'owner@acme.test'])
        ->assertCreated()
        ->assertJsonPath('outcome', 'needs_review')
        ->assertJsonPath('contract_number', null);

    $topUp->forceFill(['ends_at' => now()->subDay()])->save();
    sendDeclaration('cancel', $plan, ['contract_number' => '', 'name' => 'Someone Else', 'email' => 'owner@acme.test'])
        ->assertCreated()
        ->assertJsonPath('outcome', 'needs_review')
        ->assertJsonPath('contract_number', null);

    sendDeclaration('cancel', $plan, ['contract_number' => '', 'name' => 'Olga Owner', 'email' => 'stranger@example.test'])
        ->assertCreated()
        ->assertJsonPath('outcome', 'unmatched');

    expect($plan->fresh())->cancelled_at->toBeNull()->ends_at->toBeNull()
        ->and(app(TeamBilling::class)->subscription($this->team->fresh())->ends_at)->toBeNull()
        ->and(BillingContractDeclaration::query()->pluck('billing_contract_id')->all())->toBe([null, $plan->id, null]);
    Mail::assertSent(ContractDeclarationReceiptMail::class, 3);
    Mail::assertSent(ContractDeclarationSupportMail::class, 3);
    Mail::assertNotSent(ContractDeclarationVerificationMail::class);
});

test('without a contract number, a withdrawal ignores contracts it can no longer withdraw from', function () {
    concludedTopUp($this->team, '2026-11-01 12:00:00');
    $recent = concludedTopUp($this->team);

    sendDeclaration('withdraw', $recent, ['contract_number' => '', 'name' => 'Olga Owner', 'email' => 'owner@acme.test'])
        ->assertCreated()
        ->assertJsonPath('outcome', 'processed')
        ->assertJsonPath('contract_number', $recent->number);
});

test('an extraordinary cancellation or one for a chosen date is stored as sent and left to support', function (array $fields, string $receiptText) {
    $contract = concludedPlan($this->team, BillingInterval::Yearly, '2026-03-01 12:00:00');

    sendDeclaration('cancel', $contract, $fields)
        ->assertCreated()
        ->assertJsonPath('outcome', 'needs_review')
        ->assertJsonPath('cancellation_kind', $fields['cancellation_kind'])
        ->assertJsonPath('received_at', now()->toIso8601String());

    $declaration = BillingContractDeclaration::query()->sole();
    expect($declaration)
        ->billing_contract_id->toBe($contract->id)
        ->reason->toBe($fields['reason'] ?? null)
        ->and($declaration->requested_effective_date?->toDateString())->toBe($fields['requested_effective_date'] ?? null)
        ->and($contract->fresh()->cancelled_at)->toBeNull()
        ->and(app(TeamBilling::class)->subscription($this->team->fresh())->ends_at)->toBeNull();

    $html = (new ContractDeclarationReceiptMail($declaration))->render();
    expect($html)->toContain($receiptText)->toContain('Until then nothing changes.');
})->with([
    'extraordinary' => [['cancellation_kind' => 'extraordinary', 'reason' => 'The service was down for three weeks.'], 'The service was down for three weeks.'],
    'chosen date' => [['cancellation_kind' => 'ordinary', 'requested_effective_date' => '2027-06-30'], '30 June 2027'],
]);

test('a chosen end date that is empty or has passed is asked for again, in the language of the form', function (string $date, string $locale, string $message) {
    $contract = concludedPlan($this->team, BillingInterval::Monthly, '2026-11-25 12:00:00');

    sendDeclaration('cancel', $contract, ['requested_effective_date' => $date, 'locale' => $locale])
        ->assertUnprocessable()
        ->assertJsonPath('errors.requested_effective_date', [$message]);

    expect(BillingContractDeclaration::query()->count())->toBe(0);
    Mail::assertNothingSent();
})->with([
    'empty' => ['', 'en', 'Please choose a date, or select “At the earliest possible date”.'],
    'empty, German' => ['', 'de', 'Bitte wählen Sie ein Datum oder „Zum nächstmöglichen Zeitpunkt“.'],
    'passed everywhere' => ['2026-12-08', 'en', 'This date has passed. Please choose a later date, or select “At the earliest possible date”.'],
    'passed everywhere, German' => ['2026-12-08', 'de', 'Dieses Datum liegt in der Vergangenheit. Bitte wählen Sie ein späteres Datum oder „Zum nächstmöglichen Zeitpunkt“.'],
]);

test('a chosen date up to the earliest possible end cancels at that end', function (string $date, string $concludedAt, string $endsAt) {
    $contract = concludedPlan($this->team, BillingInterval::Monthly, $concludedAt);

    sendDeclaration('cancel', $contract, ['requested_effective_date' => $date])
        ->assertCreated()
        ->assertJsonPath('outcome', 'processed')
        ->assertJsonPath('requested_effective_date', $date)
        ->assertJsonPath('effective_at', $endsAt);

    expect(app(TeamBilling::class)->subscription($this->team->fresh())->ends_at->toIso8601String())->toBe($endsAt);
})->with([
    'today for customers west of UTC' => ['2026-12-09', '2026-11-25 12:00:00', '2026-12-25T12:00:00+00:00'],
    'before the end' => ['2026-12-15', '2026-11-25 12:00:00', '2026-12-25T12:00:00+00:00'],
    'the last day' => ['2026-12-25', '2026-11-25 12:00:00', '2026-12-25T12:00:00+00:00'],
    'the last day in Germany' => ['2026-12-26', '2026-11-25 23:30:00', '2026-12-25T23:30:00+00:00'],
]);

test('a chosen date after the earliest possible end goes to support and leaves the contract free to be cancelled', function () {
    $contract = concludedPlan($this->team, BillingInterval::Monthly, '2026-11-25 12:00:00');

    sendDeclaration('cancel', $contract, ['requested_effective_date' => '2026-12-26'])->assertCreated()->assertJsonPath('outcome', 'needs_review');

    expect($contract->fresh())->cancelled_at->toBeNull()->ends_at->toBeNull()->processing_declaration_id->toBeNull()
        ->and(app(TeamBilling::class)->subscription($this->team->fresh())->ends_at)->toBeNull();
    sendDeclaration('cancel', $contract)->assertCreated()->assertJsonPath('outcome', 'processed');
});

test('support carries out an unmatched cancellation for an early date, but not for a later one', function (string $date, bool $carriedOut) {
    $contract = concludedPlan($this->team, BillingInterval::Monthly, '2026-11-25 12:00:00');
    sendDeclaration('cancel', 'CD-TYPO', ['requested_effective_date' => $date])->assertJsonPath('outcome', 'unmatched');

    $command = $this->artisan('billing:approve-declaration', ['declaration' => BillingContractDeclaration::query()->sole()->id, '--by' => 'paul', '--contract' => $contract->number]);
    $carriedOut ? $command->assertSuccessful()->run() : $command->assertFailed()->run();

    expect($contract->fresh()->ends_at?->toDateString())->toBe($carriedOut ? '2026-12-25' : null);
    Mail::assertSent(ContractDeclarationReceiptMail::class, $carriedOut ? 2 : 1);
})->with(['early' => ['2026-12-15', true], 'later' => ['2026-12-26', false]]);

test('the receipt is in the language of the form, with everything that was submitted', function () {
    $contract = concludedTopUp($this->team);

    sendDeclaration('cancel', $contract, ['locale' => 'de'])->assertCreated()->assertJsonPath('outcome', 'processed');
    sendDeclaration('withdraw', 'CD-NOPE')->assertCreated();
    $this->withHeader('Accept-Language', 'de-DE,de;q=0.9,en;q=0.8')
        ->postJson('/api/contracts/withdraw', ['name' => 'Bea Buyer', 'email' => 'buyer@acme.test'])->assertCreated();

    [$cancellation, $english, $fromHeader] = BillingContractDeclaration::query()->orderBy('id')->get()->all();
    $mail = new ContractDeclarationReceiptMail($cancellation);
    $html = $mail->render();

    expect($cancellation->locale)->toBe('de')->and($english->locale)->toBe('en')->and($fromHeader->locale)->toBe('de')
        ->and($html)->toContain('Wir haben Ihre Kündigung erhalten')
        ->toContain('10. Dezember 2026, 12:00:00 UTC')
        ->toContain('Ordentliche Kündigung')
        ->toContain('Zum nächstmöglichen Zeitpunkt')
        ->toContain('Ihr Vertrag endet am 10. Dezember 2026.')
        ->toContain('Wir erstatten 25,00');
    $mail->assertHasSubject("Wir haben Ihre Kündigung erhalten ({$contract->number})");
});

test('the confirmation email is in the language the buyer ordered in and links the German terms online', function () {
    config()->set('app.frontend_url', 'https://app.example.test');
    $contract = concludedPlan($this->team, BillingInterval::Yearly, '2026-12-09 12:00:00');
    $contract->forceFill(['locale' => 'de', 'terms_sha256' => app(TermsVersions::class)->sha256('2026-12-29', 'de')])->save();

    $mail = new ContractConfirmationMail($contract);
    $html = $mail->render();

    $mail->assertHasSubject("Ihre CurlyDots-Bestellung {$contract->number}");
    expect($html)->toContain('90,00')
        ->toContain('pro Jahr zuzüglich Umsatzsteuer')
        ->toContain(e(BillingContract::earlyStartConsent('de')))
        ->toContain('bis zum 23. Dezember 2026 widerrufen')
        ->toContain('https://app.example.test/withdraw?contract='.$contract->number.'&amp;lang=de')
        ->toContain('Verträge hier kündigen')
        ->toContain('https://curlydots.com/de-de/agb')
        ->toContain('in der Fassung 2026-12-29');
});

test('withdrawing a net-priced top-up refunds the unused share of everything paid, VAT included', function () {
    $contract = concludedTopUp($this->team);
    $contract->forceFill(['price_cents' => 1000])->save();
    CreditTransaction::query()->where('stripe_checkout_session_id', $contract->stripe_checkout_session_id)
        ->update(['amount_usd_micros' => 10_000_000, 'paid_cents' => 1190]);
    AiUsageRecord::factory()->create(['team_id' => $this->team->id, 'billed_usd_micros' => 2_500_000]);

    sendDeclaration('withdraw', $contract)->assertCreated()->assertJsonPath('refunded_cents', 892);

    expect($this->team->creditTransactions()->where('type', CreditTransactionType::Refund)->sole())
        ->amount_usd_micros->toBe(-7_495_798)
        ->paid_cents->toBe(892);
});

test('a public declaration only records its arrival, discloses no contract and asks the address on file to confirm', function () {
    $contract = concludedTopUp($this->team);

    $response = $this->postJson('/api/contracts/withdraw', [
        'name' => 'Olga Owner', 'email' => 'owner@acme.test', 'locale' => 'de',
    ])->assertCreated();

    expect(array_keys($response->json()))->toEqualCanonicalizing(['type', 'received_at', 'receipt_sent'])
        ->and($contract->fresh())->processing_declaration_id->toBeNull()->withdrawn_at->toBeNull()
        ->and(BillingContractDeclaration::query()->sole())->outcome->value->toBe('awaiting_verification')->authorized_at->toBeNull()->contract_number->toBeNull()
        ->and($this->team->creditTransactions()->count())->toBe(1);
    Mail::assertSentCount(1);
    Mail::assertSent(ContractDeclarationVerificationMail::class, fn (ContractDeclarationVerificationMail $mail): bool => $mail->hasTo('owner@acme.test') && ! $mail->hasBcc('support@example.org'));

    $declaration = BillingContractDeclaration::query()->sole();
    $verification = new ContractDeclarationVerificationMail($declaration, 'tok', $declaration->created_at);
    $verification->assertHasSubject("Bitte bestätigen Sie Ihren Widerruf von Vertrag {$contract->number}");
    expect($verification->render())->toContain('/contracts/confirm?declaration='.$declaration->id.'&amp;token=tok&amp;lang=de')
        ->toContain('10. Dezember 2026, 12:00:00 UTC')
        ->toContain('Olga Owner')
        ->toContain('Ich widerrufe diesen Vertrag.')
        ->toContain('Der Link gilt bis 17. Dezember 2026, 12:00:00 UTC');
});

test('with a wrong contract number, the email offers the one contract of that address, and confirming ends that one', function () {
    $contract = concludedPlan($this->team, BillingInterval::Monthly, '2026-11-25 12:00:00');
    $form = ['name' => 'Olga Owner', 'contract_number' => 'CD-WRONG123', 'email' => 'owner@acme.test'];

    $response = sendDeclaration('cancel', 'CD-WRONG123', $form)
        ->assertCreated()
        ->assertJsonPath('outcome', 'processed')
        ->assertJsonPath('contract_number', $contract->number);

    expect($response->json('effective_at'))->toBe('2026-12-25T12:00:00+00:00')
        ->and($contract->fresh()->cancelled_at)->not->toBeNull();
    Mail::assertNotSent(ContractDeclarationSupportMail::class);

    $contract->forceFill(['cancelled_at' => null, 'ends_at' => null])->save();
    $this->postJson('/api/contracts/cancel', $form)->assertCreated()->assertJsonMissingPath('contract_number');
    $mail = new ContractDeclarationVerificationMail(BillingContractDeclaration::query()->latest('id')->first(), 'tok', Carbon::parse('2026-12-25'));
    $mail->assertHasSubject('Your cancellation: we did not find contract CD-WRONG123');
    expect($mail->render())->toContain('No contract with the number CD-WRONG123 belongs to your email address')
        ->toContain("Did you mean your Cloud plan, contract {$contract->number}?")
        ->toContain("Confirm cancellation of {$contract->number}")
        ->toContain('the contract ends on 25 December 2026');
});

test('with a wrong contract number, no contract is offered when several could be meant, the name differs or it already ended', function (Closure $arrange, string $name) {
    $plan = concludedPlan($this->team, BillingInterval::Monthly, '2026-11-25 12:00:00');
    $arrange($plan, $this->team);

    $this->postJson('/api/contracts/cancel', ['name' => $name, 'contract_number' => 'CD-WRONG123', 'email' => 'owner@acme.test'])->assertCreated();

    expect(BillingContractDeclaration::query()->sole())->outcome->value->toBe('unmatched')->billing_contract_id->toBeNull();
    Mail::assertNotSent(ContractDeclarationVerificationMail::class);
})->with([
    'several' => [fn (BillingContract $plan, Team $team) => concludedTopUp($team), 'Olga Owner'],
    'another name' => [fn () => null, 'Someone Else'],
    'already cancelled' => [fn (BillingContract $plan) => $plan->forceFill(['cancelled_at' => now(), 'ends_at' => now()->addDays(15)])->save(), 'Olga Owner'],
]);

test('the confirmation email names the chosen date, and an end only when that date does not go to support', function (string $date, string $shown, ?string $endsAt) {
    $contract = concludedPlan($this->team, BillingInterval::Monthly, '2026-11-25 12:00:00');
    $this->postJson('/api/contracts/cancel', ['name' => 'Bea Buyer', 'contract_number' => $contract->number, 'email' => 'buyer@acme.test', 'requested_effective_date' => $date])->assertCreated();

    $mail = Mail::sent(ContractDeclarationVerificationMail::class)->sole();
    expect($mail->endsAt?->toDateString())->toBe($endsAt)
        ->and($mail->render())->toContain($shown)
        ->and(str_contains($mail->render(), 'Once you confirm, the contract ends on'))->toBe($endsAt !== null);
})->with([
    'before the earliest end' => ['2026-12-15', '15 December 2026', '2026-12-25'],
    'after it' => ['2026-12-26', '26 December 2026', null],
]);

test('when no contract is found, the customer is told so without a hint at other contracts, and support is emailed', function () {
    $contract = concludedTopUp($this->team);

    $send = function (string $number): string {
        $this->postJson('/api/contracts/cancel', ['name' => 'Bea Buyer', 'contract_number' => $number, 'email' => 'stranger@example.test'])->assertCreated();
        $mail = new ContractDeclarationReceiptMail(BillingContractDeclaration::query()->latest('id')->first());
        $mail->assertHasSubject("Your cancellation: we did not find contract {$number}");

        return str_replace($number, 'NUMBER', $mail->render());
    };

    expect($send($contract->number))->toBe($send('CD-WRONG123'))
        ->toContain('No contract with the number NUMBER belongs to your email address, so no contract has changed.');

    $declaration = BillingContractDeclaration::query()->latest('id')->first();
    Mail::assertSent(ContractDeclarationReceiptMail::class, fn (ContractDeclarationReceiptMail $mail): bool => $mail->hasTo('stranger@example.test') && ! $mail->hasBcc('support@example.org'));
    Mail::assertSent(ContractDeclarationSupportMail::class, 2);
    Mail::assertSent(ContractDeclarationSupportMail::class, fn (ContractDeclarationSupportMail $mail): bool => $mail->hasTo('support@example.org')
        && $mail->hasReplyTo('stranger@example.test')
        && str_contains($mail->render(), "billing:approve-declaration {$declaration->id} --by=YOUR_NAME --contract=CONTRACT_NUMBER"));
});

test('support is emailed once about a declaration nobody confirmed, unless another one ended the contract', function () {
    $contract = concludedTopUp($this->team);
    $form = ['name' => 'Bea Buyer', 'contract_number' => $contract->number, 'email' => 'buyer@acme.test'];
    $this->postJson('/api/contracts/cancel', $form)->assertCreated();
    Mail::assertNotSent(ContractDeclarationSupportMail::class);

    $this->travel(8)->days();
    $this->artisan('billing:retry-declarations')->assertSuccessful();
    $this->artisan('billing:retry-declarations')->assertSuccessful();
    Mail::assertSent(ContractDeclarationSupportMail::class, 1);
    Mail::assertSent(ContractDeclarationSupportMail::class, fn (ContractDeclarationSupportMail $mail): bool => $mail->hasSubject('CurlyDots cancellation '.BillingContractDeclaration::query()->sole()->id.' needs you: not confirmed within 7 days'));

    $this->postJson('/api/contracts/cancel', $form)->assertCreated();
    $forgotten = BillingContractDeclaration::query()->latest('id')->first();
    sendDeclaration('cancel', $contract)->assertCreated()->assertJsonPath('outcome', 'processed');
    $this->travel(8)->days();
    $this->artisan('billing:retry-declarations')->assertSuccessful();
    expect($forgotten->fresh()->outcome->value)->toBe('already_ended');
    Mail::assertSent(ContractDeclarationSupportMail::class, 1);
});

test('a declaration sent with an address not on file never mails that address a confirmation link', function () {
    $contract = concludedTopUp($this->team);

    $this->postJson('/api/contracts/withdraw', ['name' => 'Bea Buyer', 'contract_number' => $contract->number, 'email' => 'attacker@example.test'])
        ->assertCreated()
        ->assertJsonMissingPath('outcome');

    Mail::assertNotSent(ContractDeclarationVerificationMail::class);
    expect(BillingContractDeclaration::query()->sole()->authorized_at)->toBeNull()
        ->and($contract->fresh()->processing_declaration_id)->toBeNull();
});

test('a wrong, reused or expired link changes nothing, and an unconfirmed declaration goes to support', function () {
    $contract = concludedTopUp($this->team);
    $form = ['name' => 'Bea Buyer', 'contract_number' => $contract->number, 'email' => 'buyer@acme.test'];

    Str::createRandomStringsUsing(fn (): string => 'first-token');
    $this->postJson('/api/contracts/cancel', $form)->assertCreated();
    Str::createRandomStringsNormally();
    $first = BillingContractDeclaration::query()->sole();

    $this->postJson('/api/contracts/confirm', ['declaration' => $first->id, 'token' => 'guessed'])->assertStatus(410);
    expect($contract->fresh()->cancelled_at)->toBeNull();

    $this->travel(8)->days();
    $this->postJson('/api/contracts/confirm', ['declaration' => $first->id, 'token' => 'first-token'])->assertStatus(410);
    $this->artisan('billing:retry-declarations')->assertSuccessful();
    expect($first->fresh())->outcome->value->toBe('needs_review')->verification_token_hash->toBeNull()
        ->and($contract->fresh())->cancelled_at->toBeNull()->processing_declaration_id->toBeNull();

    sendDeclaration('cancel', $contract)->assertCreated()->assertJsonPath('outcome', 'processed');
    $second = BillingContractDeclaration::query()->latest('id')->first();
    $this->postJson('/api/contracts/confirm', ['declaration' => $second->id, 'token' => 'confirm-token'])->assertStatus(410);
    expect($second->fresh()->authorized_by)->toBe('email_link');
});

test('support carries out a checked declaration with the approve command, naming the contract when the form matched none', function () {
    $contract = concludedTopUp($this->team);
    $this->postJson('/api/contracts/withdraw', ['name' => 'Bea Buyer', 'contract_number' => 'CD-TYPO', 'email' => 'b.buyer@gmail.test'])->assertCreated();
    $declaration = BillingContractDeclaration::query()->sole();
    expect($declaration->outcome->value)->toBe('unmatched');

    $this->artisan('billing:approve-declaration', ['declaration' => $declaration->id])->assertFailed();
    $this->artisan('billing:approve-declaration', ['declaration' => $declaration->id, '--by' => 'paul'])->assertFailed();
    $this->artisan('billing:approve-declaration', ['declaration' => $declaration->id, '--by' => 'paul', '--contract' => strtolower($contract->number)])
        ->expectsOutput("Declaration {$declaration->id}: processed.")
        ->assertSuccessful();

    expect($declaration->fresh())->authorized_by->toBe('support:paul')->refunded_cents->toBe(2500)->contract_number->toBe($contract->number)
        ->and($contract->fresh()->withdrawn_at)->not->toBeNull();
    Mail::assertSent(ContractDeclarationReceiptMail::class, fn (ContractDeclarationReceiptMail $mail): bool => $mail->hasTo('buyer@acme.test'));
    $this->artisan('billing:approve-declaration', ['declaration' => $declaration->id, '--by' => 'paul'])->assertFailed();
});

test('the withdrawal period lasts until the end of its last day in Germany, or of the next Monday after a weekend', function (string $concludedAt, string $endsAt) {
    $contract = concludedTopUp($this->team, $concludedAt);
    expect($contract->withdrawalPeriodEndsAt()?->toDateTimeString())->toBe($endsAt);

    Carbon::setTestNow($endsAt);
    sendDeclaration('withdraw', $contract)->assertCreated()->assertJsonPath('outcome', 'processed');
})->with([
    'weekday' => ['2026-12-08 10:00:00', '2026-12-22 22:59:59'],
    'Sunday' => ['2026-12-27 10:00:00', '2027-01-11 22:59:59'],
    'already the next day in Germany' => ['2026-12-08 23:30:00', '2026-12-23 22:59:59'],
    'summer time' => ['2026-07-01 10:00:00', '2026-07-15 21:59:59'],
]);
