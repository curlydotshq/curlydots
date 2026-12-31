<?php

use App\Models\Team;
use App\Modules\AiUsage\Contracts\AiSpendGate;
use App\Modules\AiUsage\Data\AiSpendRequest;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Enums\AiSpendReservation;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\Billing\Enums\CreditHoldStatus;
use App\Modules\Billing\Models\CreditHold;
use App\Modules\Billing\Models\CreditTransaction;
use App\Modules\Billing\Services\HostedSpend;
use App\Modules\Translations\Models\AiTranslationBatch;
use App\Modules\Translations\Models\AiTranslationBatchItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['billing.enabled' => true, 'billing.daily_limit_usd.openai' => 2, 'ai_usage.openai_project_id' => null]);
    $this->team = Team::factory()->create();
    CreditTransaction::factory()->purchase()->create(['team_id' => $this->team->id]);
    $this->gate = app(AiSpendGate::class);
    $this->request = fn (Team $team, string $key, AiCredentialSource $source = AiCredentialSource::Platform): AiSpendRequest => new AiSpendRequest($team->id, $key, $source, 'openai', 'gpt-6.1-terra', 500_000, 100_000, now()->addHour());
});

test('daily budgets include pending holds across teams and midnight but release unused exposure', function () {
    $other = Team::factory()->create();
    CreditTransaction::factory()->purchase()->create(['team_id' => $other->id]);
    AiUsageRecord::factory()->create(['provider_cost_usd_micros' => 1_000_000]);
    expect($this->gate->reserve(($this->request)($this->team, 'a')))->toBe(AiSpendReservation::Held)
        ->and($this->gate->reserve(($this->request)($other, 'b')))->toBe(AiSpendReservation::Refused)
        ->and(HostedSpend::remainingUsdMicros('gemini'))->toBe(50_000_000);
    $this->travel(1)->day();
    expect(HostedSpend::remainingUsdMicros('openai'))->toBe(1_000_000)
        ->and($this->gate->reserve(($this->request)($other, 'b')))->toBe(AiSpendReservation::Held);
    $this->gate->release('a');
    expect(HostedSpend::remainingUsdMicros('openai'))->toBe(1_000_000);
});

test('one team cannot tie up the entire provider budget with pending requests', function () {
    $other = Team::factory()->create();
    CreditTransaction::factory()->purchase()->create(['team_id' => $other->id]);
    expect($this->gate->reserve(($this->request)($this->team, 'batch-item:1')))->toBe(AiSpendReservation::Held)
        ->and($this->gate->reserve(($this->request)($this->team, 'batch-item:2')))->toBe(AiSpendReservation::Refused)
        ->and($this->gate->reserve(($this->request)($other, 'standard:3')))->toBe(AiSpendReservation::Held);
    $this->gate->release('batch-item:1');
    expect($this->gate->reserve(($this->request)($this->team, 'batch-item:2')))->toBe(AiSpendReservation::Held);
});

test('a late batch still counts globally but does not block its standard fallback', function () {
    expect($this->gate->reserve(($this->request)($this->team, 'batch-item:1')))->toBe(AiSpendReservation::Held);
    CreditHold::query()->where('key', 'batch-item:1')->update(['status' => CreditHoldStatus::ProviderOnly]);

    expect($this->gate->reserve(($this->request)($this->team, 'standard:other:1')))->toBe(AiSpendReservation::Refused)
        ->and($this->gate->reserve(($this->request)($this->team, 'standard:fallback:42:1')))->toBe(AiSpendReservation::Held)
        ->and(HostedSpend::remainingUsdMicros('openai'))->toBe(0);

    $this->gate->release('standard:fallback:42:1');
    AiUsageRecord::factory()->create(['provider_cost_usd_micros' => 1]);
    expect($this->gate->reserve(($this->request)($this->team, 'standard:fallback:42:1')))->toBe(AiSpendReservation::Refused);
});

test('emergency pause blocks hosted retries but permits settlement and team keys', function () {
    $request = ($this->request)($this->team, 'a');
    expect($this->gate->reserve($request))->toBe(AiSpendReservation::Held);
    $this->artisan('billing:hosted-spend pause')->assertSuccessful();
    expect($this->gate->canSpend($this->team))->toBeFalse()
        ->and($this->gate->reserve($request))->toBe(AiSpendReservation::Refused)
        ->and($this->gate->reserve(($this->request)($this->team, 'b', AiCredentialSource::Team)))->toBe(AiSpendReservation::Held);
    $this->gate->settle('a', AiUsageRecord::factory()->create(['team_id' => $this->team->id]));
    expect($this->gate->reserve($request))->toBe(AiSpendReservation::AlreadySettled);
    $this->artisan('billing:hosted-spend resume')->assertSuccessful();
    expect($this->gate->canSpend($this->team))->toBeTrue();
});

test('hourly budget checks alert at 80 percent without waiting for yesterday’s reconciliation', function () {
    Exceptions::fake();
    config(['ai_usage.openai_project_id' => 'proj_ours']);
    AiUsageRecord::factory()->create(['provider_cost_usd_micros' => 599_999]);
    $this->gate->reserve(($this->request)($this->team, 'a'));
    $this->artisan('billing:check-hosted-usage --current')->assertSuccessful();
    AiUsageRecord::factory()->create(['provider_cost_usd_micros' => 1]);
    $this->artisan('billing:check-hosted-usage --current')->assertFailed();
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === "openai: at least 80% of today's budget used or reserved");
});

test('usage alerts distinguish actual fallback from ordinary standard traffic and exclude team keys', function () {
    Exceptions::fake();
    $day = today('UTC')->subDay();
    $batch = AiTranslationBatch::factory()->create(['finished_at' => $day]);
    $items = AiTranslationBatchItem::factory()->for($batch, 'batch')->state(['translation_key_id' => null]);
    $items->count(7)->create(['status' => 'completed']);
    $items->count(2)->create(['status' => 'fallback']);
    AiUsageRecord::factory()->withTeamKey()->create(['created_at' => $day, 'provider_cost_usd_micros' => 100_000]);
    $this->artisan('billing:check-hosted-usage')->assertSuccessful();
    Exceptions::assertNothingReported();
    $items->create(['status' => 'fallback']);
    config(['ai_usage.openai_project_id' => 'proj_ours']);
    AiUsageRecord::factory()->create(['created_at' => $day, 'provider_cost_usd_micros' => 10_000, 'billed_usd_micros' => 9000]);
    DB::table('open_ai_daily_costs')->insert(['day' => $day->toDateString(), 'project_id' => 'proj_ours', 'cost_usd_micros' => 20_000]);
    $this->artisan('billing:check-hosted-usage')->assertFailed();
    Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), '3 of 10') && str_contains($e->getMessage(), 'negative estimated margin') && str_contains($e->getMessage(), '$0.010000 above estimate'));
});
