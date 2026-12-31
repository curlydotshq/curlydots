<?php

use App\Models\Team;
use App\Modules\AiUsage\Contracts\AiCredentialResolver;
use App\Modules\AiUsage\Contracts\AiSpendGate;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\AiUsage\Services\UnrestrictedAiSpendGate;
use App\Modules\Billing\Enums\CreditHoldStatus;
use App\Modules\Billing\Enums\CreditTransactionType;
use App\Modules\Billing\Models\CreditHold;
use App\Modules\Billing\Models\CreditTransaction;
use App\Modules\Billing\Services\CreditBalanceSpendGate;
use App\Modules\Billing\Services\CreditLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('billing.enabled', true);
});

afterEach(fn () => Carbon::setTestNow());

test('a verified owner gets the starter credit once, valid for the configured days', function () {
    Carbon::setTestNow('2026-12-21 10:00:00');
    $team = Team::factory()->withVerifiedOwner()->create();

    expect($team->creditTransactions()->sole())
        ->type->toBe(CreditTransactionType::StarterGrant)
        ->amount_usd_micros->toBe(5_000_000)
        ->expires_at->toDateTimeString()->toBe('2027-03-21 10:00:00');
});

test('teams created while billing is disabled get no credit', function () {
    config()->set('billing.enabled', false);

    expect(Team::factory()->withVerifiedOwner()->create()->creditTransactions()->count())->toBe(0);
});

test('the starter credit command backfills teams from before billing, once', function () {
    config()->set('billing.enabled', false);
    $existing = Team::factory()->withVerifiedOwner()->create();
    config()->set('billing.enabled', true);
    $new = Team::factory()->withVerifiedOwner()->create();

    $this->artisan('billing:grant-starter-credit')->expectsOutput('Granted the starter credit to 1 teams.')->assertSuccessful();
    $this->artisan('billing:grant-starter-credit')->expectsOutput('Granted the starter credit to 0 teams.')->assertSuccessful();

    expect($existing->creditTransactions()->count())->toBe(1)
        ->and($new->creditTransactions()->count())->toBe(1);
});

test('the hosted version gates ai on the credit ledger and leaves the credential resolver alone', function () {
    $resolver = get_class(app(AiCredentialResolver::class));
    expect(app(AiSpendGate::class))->toBeInstanceOf(CreditBalanceSpendGate::class)
        ->and($resolver)->not->toStartWith('App\\Modules\\Billing\\');

    config()->set('billing.enabled', false);
    expect(app(AiSpendGate::class))->toBeInstanceOf(UnrestrictedAiSpendGate::class)
        ->and(get_class(app(AiCredentialResolver::class)))->toBe($resolver);
});

test('ai may spend while the balance is positive and stops when it is used up', function () {
    $team = Team::factory()->withVerifiedOwner()->create();
    $gate = app(AiSpendGate::class);
    AiUsageRecord::factory()->create(['team_id' => $team->id, 'billed_usd_micros' => 4_999_999]);

    expect($gate->canSpend($team))->toBeTrue();

    AiUsageRecord::factory()->create(['team_id' => $team->id, 'billed_usd_micros' => 1]);
    expect($gate->canSpend($team))->toBeFalse();

    CreditTransaction::factory()->purchase()->create(['team_id' => $team->id]);
    expect($gate->canSpend($team))->toBeTrue();
});

test('usage of other teams and requests on the team key do not lower the balance', function () {
    $team = Team::factory()->withVerifiedOwner()->create();
    AiUsageRecord::factory()->create(['billed_usd_micros' => 9_000_000]);
    AiUsageRecord::factory()->withTeamKey()->create(['team_id' => $team->id]);

    expect(app(AiSpendGate::class)->canSpend($team))->toBeTrue();
});

test('usage is charged at its billed dollar amount, or at what its hold settled for', function () {
    $team = Team::factory()->withVerifiedOwner()->create();
    CreditTransaction::factory()->purchase()->create(['team_id' => $team->id, 'amount_usd_micros' => 10_000_000]);
    AiUsageRecord::factory()->create(['team_id' => $team->id, 'billed_usd_micros' => 1_250_000]);
    $settled = AiUsageRecord::factory()->create(['team_id' => $team->id, 'list_price_usd_micros' => 2_000_000, 'billed_usd_micros' => 2_200_000]);
    CreditHold::query()->create([
        'team_id' => $team->id, 'key' => 'standard:capped', 'amount_usd_micros' => 1_760_000, 'status' => CreditHoldStatus::Settled,
        'expires_at' => now(), 'ai_usage_record_id' => $settled->id, 'charged_usd_micros' => 1_760_000,
    ]);

    expect(app(CreditLedger::class)->chargedUsdMicros($team))->toBe(1_250_000 + 1_760_000)
        ->and(app(CreditLedger::class)->balanceUsdMicros($team))->toBe(5_000_000 + 10_000_000 - 3_010_000);
});

test('usage draws on free credit first and keeps purchased credit for later', function () {
    $team = Team::factory()->withVerifiedOwner()->create();
    CreditTransaction::factory()->purchase()->create(['team_id' => $team->id, 'amount_usd_micros' => 10_000_000]);
    AiUsageRecord::factory()->create(['team_id' => $team->id, 'billed_usd_micros' => 3_000_000]);

    $balance = app(CreditLedger::class)->balance($team);
    expect($balance->freeUsdMicros)->toBe(2_000_000)
        ->and($balance->purchasedUsdMicros)->toBe(10_000_000)
        ->and($balance->totalUsdMicros())->toBe(12_000_000);

    AiUsageRecord::factory()->create(['team_id' => $team->id, 'billed_usd_micros' => 4_000_000]);
    $balance = app(CreditLedger::class)->balance($team);
    expect($balance->freeUsdMicros)->toBe(0)
        ->and($balance->purchasedUsdMicros)->toBe(8_000_000);
});

test('unused free credit lapses at its expiry but purchased credit does not', function () {
    Carbon::setTestNow('2026-01-01 00:00:00');
    $team = Team::factory()->withVerifiedOwner()->create();
    CreditTransaction::factory()->purchase()->create(['team_id' => $team->id, 'amount_usd_micros' => 10_000_000]);
    AiUsageRecord::factory()->create(['team_id' => $team->id, 'billed_usd_micros' => 1_000_000, 'created_at' => '2026-02-01 00:00:00']);

    Carbon::setTestNow('2026-04-02 00:00:00');
    AiUsageRecord::factory()->create(['team_id' => $team->id, 'billed_usd_micros' => 2_000_000]);

    $balance = app(CreditLedger::class)->balance($team);
    expect($balance->freeUsdMicros)->toBe(0)
        ->and($balance->purchasedUsdMicros)->toBe(8_000_000)
        ->and($balance->freeExpiresAt?->toDateString())->toBe('2026-04-01');
});

test('a refund received before purchase prevents spending the refunded share even after reordered events', function () {
    $team = Team::factory()->create();
    $ledger = app(CreditLedger::class);
    $ledger->recordRefund('pi_early', 1190, 952);
    $ledger->recordRefund('pi_early', 1190, 595);
    $ledger->recordPurchase($team, 'cs_late', 'pi_early', 1190, 'eur', 10_000_000);
    expect($ledger->balanceUsdMicros($team))->toBe(2_000_000);
    $ledger->recordRefund('pi_early', 1190, 1190);
    $ledger->recordPurchase($team, 'cs_late', 'pi_early', 1190, 'eur', 10_000_000);
    expect($ledger->balanceUsdMicros($team))->toBe(0);
});

test('a refund removes the refunded share of a top-up once, however often stripe reports it', function () {
    $team = Team::factory()->create();
    $purchase = CreditTransaction::factory()->purchase()->create([
        'team_id' => $team->id, 'amount_usd_micros' => 27_500_000, 'paid_cents' => 2500, 'stripe_payment_intent_id' => 'pi_old',
    ]);
    $ledger = app(CreditLedger::class);

    $ledger->recordRefund('pi_old', 2975, 1190);
    $ledger->recordRefund('pi_old', 2975, 1190);
    expect($ledger->balance($team)->purchasedUsdMicros)->toBe(16_500_000);

    $ledger->recordRefund('pi_old', 2975, 2975);
    $ledger->recordRefund('pi_unknown', 1000, 1000);
    expect($ledger->balance($team)->purchasedUsdMicros)->toBe(0)
        ->and($team->creditTransactions()->where('type', CreditTransactionType::Refund)->sum('amount_usd_micros'))->toBe(-27_500_000)
        ->and($purchase->fresh()->amount_usd_micros)->toBe(27_500_000);
});
