<?php

use App\Models\Team;
use App\Modules\AiUsage\Contracts\AiSpendGate;
use App\Modules\AiUsage\Enums\AiProcessingMode;
use App\Modules\AiUsage\Enums\AiUsageStatus;
use App\Modules\AiUsage\Models\AiUsageRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('keeps usage records when their team is deleted', function () {
    $team = Team::factory()->create();
    $record = AiUsageRecord::factory()->batch()->create(['team_id' => $team->id]);

    $team->delete();
    $record->refresh();

    expect($record->team_id)->toBeNull()
        ->and($record->processing_mode)->toBe(AiProcessingMode::Batch)
        ->and($record->status)->toBe(AiUsageStatus::Succeeded)
        ->and($record->list_price_usd_micros)->toBe(3200)
        ->and($record->provider_cost_usd_micros)->toBe(1600)
        ->and($record->billed_usd_micros)->toBe(3520);
});

it('lets every team spend when no billing is bound', function () {
    expect(app(AiSpendGate::class)->canSpend(Team::factory()->create()))->toBeTrue();
});
