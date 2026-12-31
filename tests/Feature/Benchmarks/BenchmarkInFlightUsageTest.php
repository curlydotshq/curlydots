<?php

use App\Modules\Benchmarks\Enums\BenchmarkResultStatus;
use App\Modules\Benchmarks\Enums\BenchmarkRunStatus;
use App\Modules\Benchmarks\Models\BenchmarkCase;
use App\Modules\Benchmarks\Models\BenchmarkDataset;
use App\Modules\Benchmarks\Models\BenchmarkPipeline;
use App\Modules\Benchmarks\Models\BenchmarkResult;
use App\Modules\Benchmarks\Models\BenchmarkRun;
use App\Modules\Benchmarks\Services\BenchmarkCaseExecutor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Tests\Feature\Benchmarks\BenchmarkFixtures;
use Tests\Feature\Benchmarks\FakeBenchmarkModelClient;

uses(RefreshDatabase::class);

beforeEach(function () {
    BenchmarkFixtures::configureProviders();
});

/**
 * Raw database rows of a result and its run, i.e. exactly what a killed worker leaves behind.
 *
 * @return array{result: array<string, mixed>, run: array<string, mixed>}
 */
function captureWorkerState(int $resultId): array
{
    $result = BenchmarkResult::query()->findOrFail($resultId);

    return [
        'result' => $result->getAttributes(),
        'run' => BenchmarkRun::query()->findOrFail($result->benchmark_run_id)->getAttributes(),
    ];
}

/**
 * @param  array{result: array<string, mixed>, run: array<string, mixed>}  $state
 */
function restoreWorkerState(array $state): void
{
    BenchmarkResult::query()->whereKey($state['result']['id'])->toBase()->update(Arr::except($state['result'], ['id']));
    BenchmarkRun::query()->whereKey($state['run']['id'])->toBase()->update(Arr::except($state['run'], ['id']));
}

/**
 * Two priced stages (1/2 and 3/15 per 1M) and a priced judge (2/8 per 1M).
 *
 * @return array{0: App\Models\User, 1: App\Models\Team, 2: BenchmarkRun, 3: int}
 */
function pricedDraftReviewRun(): array
{
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    $dataset = BenchmarkDataset::factory()->forTeam($team)->create();
    BenchmarkCase::factory()->forDataset($dataset)->create();
    $pipeline = BenchmarkPipeline::factory()->forTeam($team)->draftAndReview()->create();
    $run = BenchmarkFixtures::createRun($team, $user, $dataset, $pipeline, [
        'judge_input_price_per_million' => 2.0,
        'judge_output_price_per_million' => 8.0,
    ]);

    return [$user, $team, $run, (int) $run->results()->value('id')];
}

test('stage and judge calls are persisted as in-flight before the provider responds', function () {
    [, , $run, $resultId] = pricedDraftReviewRun();
    $observed = [];

    BenchmarkFixtures::fakeClient()->push(
        FakeBenchmarkModelClient::translation('Entwurf', 100, 20),
        function () use (&$observed, $resultId) {
            $observed['stage2'] = BenchmarkResult::query()->findOrFail($resultId);

            return FakeBenchmarkModelClient::translation('Final', 100, 20);
        },
        function () use (&$observed, $resultId) {
            $observed['judge'] = BenchmarkResult::query()->findOrFail($resultId);

            return FakeBenchmarkModelClient::judgment('acceptable', [], 300, 60);
        },
    );

    BenchmarkFixtures::runJobs($run);

    $duringStage2 = $observed['stage2'];
    expect($duringStage2->stage_outputs)->toHaveCount(2);
    expect($duringStage2->stage_outputs[0]['in_flight'])->toBeFalse();
    expect($duringStage2->stage_outputs[0]['cost'])->toEqual(0.00014);
    expect($duringStage2->stage_outputs[1])->toMatchArray([
        'in_flight' => true,
        'prompt_tokens' => null,
        'completion_tokens' => null,
        'cost' => null,
        'latency_ms' => 0,
        'cost_unknown_reason' => BenchmarkCaseExecutor::IN_FLIGHT_REASON,
    ]);
    expect($duringStage2->pipeline_prompt_tokens)->toBe(100);
    expect($duringStage2->pipeline_latency_ms)->not->toBeNull();
    expect($duringStage2->pipeline_cost)->toBeNull();

    $duringJudge = $observed['judge'];
    expect($duringJudge->final_translation)->toBe('Final');
    expect((float) $duringJudge->pipeline_cost)->toEqual(0.00074);
    expect($duringJudge->judge_latency_ms)->toBe(0);
    expect($duringJudge->judge_cost)->toBeNull();
    expect($duringJudge->judge_output)->toMatchArray([
        'in_flight' => true,
        'usage' => null,
        'cost_unknown_reason' => BenchmarkCaseExecutor::IN_FLIGHT_REASON,
    ]);

    $finished = BenchmarkResult::query()->findOrFail($resultId);
    expect($finished->status)->toBe(BenchmarkResultStatus::Completed);
    expect(array_column($finished->stage_outputs, 'in_flight'))->toBe([false, false]);
    expect((float) $finished->pipeline_cost)->toEqual(0.00074);
    expect((float) $finished->judge_cost)->toEqual(0.00108);
    expect($finished->judge_output['in_flight'])->toBeFalse();
    expect($finished->judge_output['cost_unknown_reason'])->toBeNull();
});

test('a worker killed during a later stage leaves pipeline cost unknown after reaping', function () {
    [$user, $team, $run, $resultId] = pricedDraftReviewRun();
    $crashState = null;

    BenchmarkFixtures::fakeClient()->push(
        FakeBenchmarkModelClient::translation('Entwurf', 100, 20),
        function () use (&$crashState, $resultId) {
            $crashState = captureWorkerState($resultId);

            return FakeBenchmarkModelClient::translation('Final', 100, 20);
        },
        FakeBenchmarkModelClient::judgment('acceptable'),
    );

    BenchmarkFixtures::runJobs($run);
    restoreWorkerState($crashState);
    $this->travel((int) config('benchmarks.job_timeout_seconds') + 120)->seconds();

    $summary = $this->actingAs($user, 'sanctum')
        ->getJson("/api/teams/{$team->slug}/benchmarks/runs/{$run->public_id}")
        ->assertOk()
        ->assertJsonPath('data.run.status', 'completed')
        ->assertJsonPath('data.run.summary.execution_failures', 1)
        ->json('data.run.summary.usage');

    expect($summary['pipeline_cost'])->toBeNull();
    expect($summary['pipeline_prompt_tokens'])->toBe(100);

    $reaped = BenchmarkResult::query()->findOrFail($resultId);
    expect($reaped->status)->toBe(BenchmarkResultStatus::Failed);
    expect($reaped->failure_stage)->toBe('execution');
    expect($reaped->stage_outputs[0]['cost'])->toEqual(0.00014);
    expect($reaped->stage_outputs[1]['in_flight'])->toBeTrue();
    expect($reaped->stage_outputs[1]['cost_unknown_reason'])->toBe(BenchmarkCaseExecutor::IN_FLIGHT_REASON);
    expect($reaped->pipeline_cost)->toBeNull();
});

test('a worker killed during the judge call leaves judge cost unknown but keeps known pipeline cost', function () {
    [$user, $team, $run, $resultId] = pricedDraftReviewRun();
    $crashState = null;

    BenchmarkFixtures::fakeClient()->push(
        FakeBenchmarkModelClient::translation('Entwurf', 100, 20),
        FakeBenchmarkModelClient::translation('Final', 100, 20),
        function () use (&$crashState, $resultId) {
            $crashState = captureWorkerState($resultId);

            return FakeBenchmarkModelClient::judgment('acceptable');
        },
    );

    BenchmarkFixtures::runJobs($run);
    restoreWorkerState($crashState);
    $this->travel((int) config('benchmarks.job_timeout_seconds') + 120)->seconds();

    $usage = $this->actingAs($user, 'sanctum')
        ->getJson("/api/teams/{$team->slug}/benchmarks/runs")
        ->assertOk()
        ->json('data.0.summary.usage');

    expect($usage['pipeline_cost'])->toEqual(0.00074);
    expect($usage['judge_cost'])->toBeNull();
    expect($usage['judge_prompt_tokens'])->toBe(0);

    $reaped = BenchmarkResult::query()->findOrFail($resultId);
    expect($reaped->status)->toBe(BenchmarkResultStatus::Failed);
    expect($reaped->failure_stage)->toBe('judge');
    expect($reaped->final_translation)->toBe('Final');
    expect($reaped->judge_latency_ms)->toBe(0);
    expect($reaped->judge_output['in_flight'])->toBeTrue();
    expect($reaped->auto_verdict)->toBeNull();
    expect($run->fresh()->status)->toBe(BenchmarkRunStatus::Completed);
});
