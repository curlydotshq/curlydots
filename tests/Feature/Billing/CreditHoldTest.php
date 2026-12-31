<?php

use App\Models\Team;
use App\Modules\AiUsage\Contracts\AiSpendGate;
use App\Modules\AiUsage\Contracts\AiSpendKeyLookup;
use App\Modules\AiUsage\Data\AiSpendRequest;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Enums\AiSpendReservation;
use App\Modules\AiUsage\Enums\AiUsageStatus;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\AiUsage\Services\UnrestrictedAiSpendGate;
use App\Modules\Billing\Enums\CreditHoldStatus;
use App\Modules\Billing\Mail\LowCreditMail;
use App\Modules\Billing\Models\CreditHold;
use App\Modules\Billing\Models\CreditTransaction;
use App\Modules\Billing\Services\CreditLedger;
use App\Modules\Billing\Services\TeamBilling;
use App\Modules\Translations\Enums\AiTranslationBatchItemStatus;
use App\Modules\Translations\Enums\AiTranslationBatchStatus;
use App\Modules\Translations\Models\AiTranslationBatch;
use App\Modules\Translations\Models\AiTranslationBatchItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('billing.enabled', true);
    config()->set('billing.credits.starter_grant_usd_micros', 5_000_000);
    $this->team = Team::factory()->withVerifiedOwner()->create();
    $this->gate = app(AiSpendGate::class);
});

/**
 * A request on gpt-6.1-terra ($1 input, $5 output per 1M tokens) whose ceilings
 * cost $2.10 at list price, so it holds $2.415 with the 15% markup.
 */
function spendRequest(Team $team, string $key, AiCredentialSource $source = AiCredentialSource::Platform, string $model = 'gpt-6.1-terra'): AiSpendRequest
{
    return new AiSpendRequest(
        teamId: $team->id,
        key: $key,
        credentialSource: $source,
        provider: 'openai',
        model: $model,
        maxInputTokens: 100_000,
        estimatedOutputTokens: 400_000,
        expiresAt: now()->addHour(),
    );
}

test('each platform request holds its expected billed amount, and parallel holds never exceed the credit', function () {
    expect($this->gate->reserve(spendRequest($this->team, 'standard:a')))->toBe(AiSpendReservation::Held)
        ->and($this->gate->reserve(spendRequest($this->team, 'batch-item:1')))->toBe(AiSpendReservation::Held)
        ->and($this->gate->reserve(spendRequest($this->team, 'standard:c')))->toBe(AiSpendReservation::Waiting);

    expect(CreditHold::query()->pluck('amount_usd_micros', 'key')->all())->toBe(['standard:a' => 2_415_000, 'batch-item:1' => 2_415_000])
        ->and(app(CreditLedger::class)->availableUsdMicros($this->team))->toBe(5_000_000 - 2 * 2_415_000)
        ->and(app(CreditLedger::class)->balanceUsdMicros($this->team))->toBe(5_000_000)
        ->and($this->gate->canSpend($this->team))->toBeTrue();
});

test('the owner is emailed once when credit runs low, and again only after a top-up runs low', function () {
    Mail::fake();
    $charge = function (string $key, int $usdMicros): void {
        CreditHold::query()->create(['team_id' => $this->team->id, 'key' => $key, 'amount_usd_micros' => $usdMicros, 'status' => CreditHoldStatus::Held, 'expires_at' => now()->addHour()]);
        $this->gate->settle($key, AiUsageRecord::factory()->create(['team_id' => $this->team->id, 'billed_usd_micros' => $usdMicros]));
    };

    $charge('a', 4_000_000);
    Mail::assertNothingSent();

    $charge('b', 580_000);
    $charge('c', 100_000);
    $owner = $this->team->users()->sole()->email;
    Mail::assertSent(LowCreditMail::class, 1);
    Mail::assertSent(LowCreditMail::class, fn (LowCreditMail $mail): bool => $mail->hasTo($owner)
        && $mail->hasSubject("{$this->team->name} has \$0.42 of AI credit left")
        && str_contains($mail->render(), "/t/{$this->team->slug}/billing"));

    $this->travel(1)->minutes();
    CreditTransaction::factory()->purchase()->create(['team_id' => $this->team->id, 'amount_usd_micros' => 10_000_000]);
    $charge('d', 5_000_000);
    Mail::assertSent(LowCreditMail::class, 1);
    $charge('e', 5_320_000);
    Mail::assertSent(LowCreditMail::class, 2);
    Mail::assertSent(LowCreditMail::class, fn (LowCreditMail $mail): bool => $mail->hasSubject("The AI credit of {$this->team->name} is used up"));
});

test('a retry cannot increase its hold, and a request that costs more than its hold is charged exactly', function () {
    Exceptions::fake();
    $this->gate->reserve(spendRequest($this->team, 'retry'));
    $changed = new AiSpendRequest($this->team->id, 'retry', AiCredentialSource::Platform, 'openai', 'gpt-6.1-terra', 500_000, 400_000, now()->addHour());
    expect($this->gate->reserve($changed))->toBe(AiSpendReservation::Refused);
    $this->gate->settle('retry', AiUsageRecord::factory()->create([
        'team_id' => $this->team->id, 'list_price_usd_micros' => 3_000_000, 'billed_usd_micros' => 3_300_000,
    ]));
    expect(app(CreditLedger::class)->chargedUsdMicros($this->team))->toBe(3_300_000);
    Exceptions::assertNothingReported();
});

test('a batch reserved before starter expiry still uses free credit when settled later', function () {
    $expiry = $this->team->creditTransactions()->sole()->expires_at;
    $this->travelTo($expiry->copy()->subMinute());
    expect($this->gate->reserve(spendRequest($this->team, 'batch:pending')))->toBe(AiSpendReservation::Held);
    $this->gate->reserve(spendRequest($this->team, 'released'));
    $this->gate->release('released');

    $this->travelTo($expiry);
    $ledger = app(CreditLedger::class);
    expect($ledger->balanceUsdMicros($this->team))->toBe(0);
    CreditTransaction::factory()->purchase()->create(['team_id' => $this->team->id]);
    expect($this->gate->reserve(spendRequest($this->team, 'released')))->toBe(AiSpendReservation::Held);
    foreach (['batch:pending' => 10_000_000, 'released' => 8_900_000] as $key => $expected) {
        $this->gate->settle($key, AiUsageRecord::factory()->create([
            'team_id' => $this->team->id, 'list_price_usd_micros' => 1_000_000, 'billed_usd_micros' => 1_100_000,
        ]));
        expect($ledger->balance($this->team)->purchasedUsdMicros)->toBe($expected);
    }
});

test('settling hands the hold over to the billed ledger row, and releasing frees it', function () {
    $this->gate->reserve(spendRequest($this->team, 'standard:a'));
    $this->gate->reserve(spendRequest($this->team, 'standard:b'));

    $record = AiUsageRecord::factory()->create(['team_id' => $this->team->id, 'list_price_usd_micros' => 1_000_000, 'billed_usd_micros' => 1_100_000]);
    $this->gate->settle('standard:a', $record);

    expect(CreditHold::query()->where('key', 'standard:a')->sole())
        ->ai_usage_record_id->toBe($record->id)
        ->charged_usd_micros->toBe(1_100_000)
        ->and(app(CreditLedger::class)->availableUsdMicros($this->team))->toBe(5_000_000 - 1_100_000 - 2_415_000)
        ->and($this->gate->reserve(spendRequest($this->team, 'standard:c')))->toBe(AiSpendReservation::Waiting);

    $this->gate->release('standard:b');

    expect($this->gate->reserve(spendRequest($this->team, 'standard:c')))->toBe(AiSpendReservation::Held)
        ->and(app(CreditLedger::class)->availableUsdMicros($this->team))->toBe(5_000_000 - 1_100_000 - 2_415_000);
});

test('retries with the same key hold once, a settled key is already settled, and a released key is held again', function () {
    expect($this->gate->reserve(spendRequest($this->team, 'standard:a')))->toBe(AiSpendReservation::Held)
        ->and($this->gate->reserve(spendRequest($this->team, 'standard:a')))->toBe(AiSpendReservation::Held)
        ->and(CreditHold::query()->count())->toBe(1);

    $record = AiUsageRecord::factory()->create(['team_id' => $this->team->id, 'billed_usd_micros' => 0]);
    $this->gate->settle('standard:a', $record);
    $this->gate->settle('standard:a', $record);
    $this->gate->release('standard:a');
    $this->gate->release('standard:unknown');

    expect($this->gate->reserve(spendRequest($this->team, 'standard:a')))->toBe(AiSpendReservation::AlreadySettled)
        ->and(CreditHold::query()->sole()->status)->toBe(CreditHoldStatus::Settled);

    $this->gate->reserve(spendRequest($this->team, 'standard:b'));
    $this->gate->release('standard:b');
    $this->gate->settle('standard:b', $record);

    expect(CreditHold::query()->where('key', 'standard:b')->sole()->status)->toBe(CreditHoldStatus::Released)
        ->and(app(CreditLedger::class)->availableUsdMicros($this->team))->toBe(5_000_000);

    $this->travel(1)->days();
    expect($this->gate->reserve(spendRequest($this->team, 'standard:b')))->toBe(AiSpendReservation::Held);
    expect(CreditHold::query()->where('key', 'standard:b')->sole())
        ->status->toBe(CreditHoldStatus::Held)
        ->expires_at->toDateTimeString()->toBe(now()->addHour()->toDateTimeString())
        ->and(app(CreditLedger::class)->availableUsdMicros($this->team))->toBe(5_000_000 - 2_415_000);
});

test('a released key is not held again while other requests hold the credit', function () {
    $this->gate->reserve(spendRequest($this->team, 'standard:a'));
    $this->gate->release('standard:a');
    $this->gate->reserve(spendRequest($this->team, 'standard:b'));
    $this->gate->reserve(spendRequest($this->team, 'standard:c'));

    expect($this->gate->reserve(spendRequest($this->team, 'standard:a')))->toBe(AiSpendReservation::Waiting)
        ->and(CreditHold::query()->where('key', 'standard:a')->sole()->status)->toBe(CreditHoldStatus::Released);
});

test('the last credit goes to one standard request at a time and is charged exactly, even below zero', function () {
    Exceptions::fake();
    AiUsageRecord::factory()->create(['team_id' => $this->team->id, 'billed_usd_micros' => 4_970_000]);
    $charge = fn (string $key, int $micros) => $this->gate->settle($key, AiUsageRecord::factory()->create(['team_id' => $this->team->id, 'billed_usd_micros' => $micros]));
    $ledger = app(CreditLedger::class);

    expect($this->gate->reserve(spendRequest($this->team, 'batch-item:1')))->toBe(AiSpendReservation::StandardOnly)
        ->and($this->gate->reserve(spendRequest($this->team, 'glossary:1:a')))->toBe(AiSpendReservation::Refused)
        ->and(CreditHold::query()->count())->toBe(0)
        ->and($this->gate->reserve(spendRequest($this->team, 'standard:a')))->toBe(AiSpendReservation::Held)
        ->and(CreditHold::query()->sole()->amount_usd_micros)->toBe(30_000)
        ->and($this->gate->reserve(spendRequest($this->team, 'standard:b')))->toBe(AiSpendReservation::Waiting)
        ->and($this->gate->reserve(spendRequest($this->team, 'batch-item:2')))->toBe(AiSpendReservation::Waiting)
        ->and($this->gate->canSpend($this->team))->toBeTrue();

    $charge('standard:a', 10_000);
    expect($ledger->balanceUsdMicros($this->team))->toBe(20_000)
        ->and($this->gate->reserve(spendRequest($this->team, 'standard:b')))->toBe(AiSpendReservation::Held);

    $charge('standard:b', 50_000);
    expect($ledger->balanceUsdMicros($this->team))->toBe(-30_000)
        ->and($this->gate->canSpend($this->team))->toBeFalse()
        ->and($this->gate->reserve(spendRequest($this->team, 'standard:c')))->toBe(AiSpendReservation::Refused);
    Exceptions::assertNothingReported();

    CreditTransaction::factory()->purchase()->create(['team_id' => $this->team->id, 'amount_usd_micros' => 10_000_000]);
    expect($ledger->balanceUsdMicros($this->team))->toBe(9_970_000)
        ->and($this->gate->canSpend($this->team))->toBeTrue();
});

test('a key held for one team does not count as a hold for another', function () {
    $other = Team::factory()->withVerifiedOwner()->create();
    $this->gate->reserve(spendRequest($this->team, 'standard:a'));

    expect($this->gate->reserve(spendRequest($other, 'standard:a')))->toBe(AiSpendReservation::Refused)
        ->and(app(CreditLedger::class)->availableUsdMicros($other))->toBe(5_000_000);
});

test('requests on the team\'s own key are never held or refused, even without credit', function () {
    AiUsageRecord::factory()->create(['team_id' => $this->team->id, 'list_price_usd_micros' => 5_850_000, 'billed_usd_micros' => 6_435_000]);

    expect($this->gate->reserve(spendRequest($this->team, 'standard:byok', AiCredentialSource::Team)))->toBe(AiSpendReservation::Held)
        ->and(CreditHold::query()->count())->toBe(0)
        ->and($this->gate->reserve(spendRequest($this->team, 'standard:platform')))->toBe(AiSpendReservation::Refused);
});

test('a model without a price, a failed plan payment or no credit left holds nothing', function () {
    expect($this->gate->reserve(spendRequest($this->team, 'standard:unpriced', model: 'gpt-unknown')))->toBe(AiSpendReservation::Refused);

    $billing = Mockery::mock(TeamBilling::class);
    $billing->shouldReceive('hasFailedPayment')->andReturnTrue();
    app()->instance(TeamBilling::class, $billing);
    app()->forgetInstance(AiSpendGate::class);
    expect(app(AiSpendGate::class)->reserve(spendRequest($this->team, 'standard:failed-payment')))->toBe(AiSpendReservation::Refused);

    expect(CreditHold::query()->count())->toBe(0);
});

test('the sweeper cannot release a retry renewed before or during its scan', function (bool $duringScan) {
    $key = 'standard:retry';
    $this->gate->reserve(spendRequest($this->team, $key));
    $this->travel(61)->minutes();
    $retry = function () use ($key): void {
        expect($this->gate->reserve(spendRequest($this->team, $key)))->toBe(AiSpendReservation::Held);
    };
    if ($duringScan) {
        $lookup = Mockery::mock(AiSpendKeyLookup::class);
        $lookup->shouldReceive('isInFlight')->once()->with($key)->andReturnFalse();
        $lookup->shouldReceive('usageRecord')->once()->with($key)->andReturnUsing($retry);
        app()->instance(AiSpendKeyLookup::class, $lookup);
    } else {
        $retry();
    }

    $this->artisan('billing:report-overdue-holds')->assertSuccessful();
    expect(CreditHold::query()->sole())->status->toBe(CreditHoldStatus::Held)
        ->expires_at->toDateTimeString()->toBe(now()->addHour()->toDateTimeString());
})->with([false, true]);

test('expired holds are settled with their usage row or released, and holds of a batch still running are reported a day later', function () {
    $batch = AiTranslationBatch::factory()->create(['status' => AiTranslationBatchStatus::Submitted]);
    $running = AiTranslationBatchItem::factory()->create(['ai_translation_batch_id' => $batch->id, 'team_id' => $this->team->id, 'status' => AiTranslationBatchItemStatus::Pending]);
    $ledger = app(CreditLedger::class);
    Exceptions::fake();

    $this->gate->reserve(spendRequest($this->team, 'standard:a'));
    expect($this->gate->reserve(spendRequest($this->team, "batch-item:{$running->id}")))->toBe(AiSpendReservation::Held);
    $this->travel(61)->minutes();
    expect($this->gate->reserve(spendRequest($this->team, 'standard:c')))->toBe(AiSpendReservation::Waiting);

    $this->artisan('billing:report-overdue-holds')->expectsOutput('1 expired holds reconciled, 0 overdue holds still in flight.')->assertSuccessful();
    expect(CreditHold::query()->where('key', 'standard:a')->value('status'))->toBe(CreditHoldStatus::Released)
        ->and($ledger->availableUsdMicros($this->team))->toBe(5_000_000 - 2_415_000);

    $done = AiTranslationBatchItem::factory()->create(['ai_translation_batch_id' => $batch->id, 'team_id' => $this->team->id, 'status' => AiTranslationBatchItemStatus::Pending]);
    expect($this->gate->reserve(spendRequest($this->team, "batch-item:{$done->id}")))->toBe(AiSpendReservation::Held);
    $record = AiUsageRecord::factory()->create(['team_id' => $this->team->id, 'status' => AiUsageStatus::Succeeded, 'list_price_usd_micros' => 1_000_000, 'billed_usd_micros' => 1_100_000]);
    $done->update(['status' => AiTranslationBatchItemStatus::Completed, 'ai_usage_record_id' => $record->id]);

    $this->travel(61)->minutes();
    $this->artisan('billing:report-overdue-holds')->expectsOutput('1 expired holds reconciled, 0 overdue holds still in flight.')->assertSuccessful();
    expect(CreditHold::query()->where('key', "batch-item:{$done->id}")->sole())
        ->status->toBe(CreditHoldStatus::Settled)
        ->ai_usage_record_id->toBe($record->id)
        ->and($ledger->availableUsdMicros($this->team))->toBe(5_000_000 - 2_415_000 - 1_100_000);
    Exceptions::assertNothingReported();

    $this->travel(1)->days();
    $this->artisan('billing:report-overdue-holds')->expectsOutput('0 expired holds reconciled, 1 overdue holds still in flight.')->assertSuccessful();
    Exceptions::assertReported(fn (RuntimeException $exception) => str_contains($exception->getMessage(), "batch-item:{$running->id}") && str_contains($exception->getMessage(), 'blocking $2.42'));
    expect(CreditHold::query()->where('key', "batch-item:{$running->id}")->value('status'))->toBe(CreditHoldStatus::Held);
});

test('without billing nothing is held or refused', function () {
    $gate = new UnrestrictedAiSpendGate;
    AiUsageRecord::factory()->create(['team_id' => $this->team->id, 'billed_usd_micros' => 9_000_000]);

    expect($gate->reserve(spendRequest($this->team, 'standard:a')))->toBe(AiSpendReservation::Held);
    $gate->settle('standard:a', AiUsageRecord::query()->sole());
    $gate->release('standard:a');
    expect(CreditHold::query()->count())->toBe(0);
});
