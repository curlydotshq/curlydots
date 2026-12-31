<?php

use App\Modules\Benchmarks\Enums\BenchmarkResultStatus;
use App\Modules\Benchmarks\Enums\BenchmarkRunStatus;
use App\Modules\Benchmarks\Jobs\RunBenchmarkCaseJob;
use App\Modules\Benchmarks\Models\BenchmarkCase;
use App\Modules\Benchmarks\Models\BenchmarkDataset;
use App\Modules\Benchmarks\Models\BenchmarkPipeline;
use App\Modules\Benchmarks\Services\BenchmarkRunService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\MaxAttemptsExceededException;
use Tests\Feature\Benchmarks\BenchmarkFixtures;
use Tests\Feature\Benchmarks\FakeBenchmarkModelClient;

uses(RefreshDatabase::class);

beforeEach(function () {
    BenchmarkFixtures::configureProviders();
});

test('stale in-flight cases of a cancelled run are reaped while the run stays cancelled', function (string $endpoint) {
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    $dataset = BenchmarkDataset::factory()->forTeam($team)->create();
    BenchmarkCase::factory()->forDataset($dataset)->count(3)->create();
    $pipeline = BenchmarkPipeline::factory()->forTeam($team)->withKnownRates(1.0, 4.0)->create();
    $run = BenchmarkFixtures::createRun($team, $user, $dataset, $pipeline);

    $fake = BenchmarkFixtures::fakeClient()->push(
        FakeBenchmarkModelClient::translation('Eins', 1000, 500),
        FakeBenchmarkModelClient::judgment('acceptable'),
    );

    $finishedId = (int) $run->results()->where('position', 1)->value('id');
    $inFlightId = (int) $run->results()->where('position', 2)->value('id');
    $queuedId = (int) $run->results()->where('position', 3)->value('id');

    app()->call([new RunBenchmarkCaseJob($finishedId), 'handle']);
    expect(app(BenchmarkRunService::class)->claim($inFlightId))->not->toBeNull();

    $base = "/api/teams/{$team->slug}/benchmarks/runs";
    $this->actingAs($user, 'sanctum')->postJson("{$base}/{$run->public_id}/cancel")
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.summary.status_counts.processing', 1);

    (new RunBenchmarkCaseJob($inFlightId))->failed(new MaxAttemptsExceededException('Redelivered job exceeded attempts.'));
    expect($run->results()->whereKey($inFlightId)->value('status'))->toBe(BenchmarkResultStatus::Processing);

    $this->travel((int) config('benchmarks.job_timeout_seconds') + 120)->seconds();

    if ($endpoint === 'index') {
        $response = $this->getJson($base)->assertOk();
        $runPayload = collect($response->json('data'))->firstWhere('id', $run->public_id);
    } else {
        $runPayload = $this->getJson("{$base}/{$run->public_id}")->assertOk()->json('data.run');
    }

    expect($runPayload['status'])->toBe('cancelled');
    expect($runPayload['summary']['status_counts'])->toMatchArray(['processing' => 0, 'completed' => 1, 'failed' => 1, 'cancelled' => 1]);
    expect($runPayload['summary']['execution_failures'])->toBe(1);
    expect($runPayload['summary']['usage']['pipeline_prompt_tokens'])->toBe(1000);

    $inFlight = $run->results()->whereKey($inFlightId)->firstOrFail();
    expect($inFlight->status)->toBe(BenchmarkResultStatus::Failed);
    expect($inFlight->failure_stage)->toBe('execution');
    expect($inFlight->error_message)->toContain('Worker failed');

    $finished = $run->results()->whereKey($finishedId)->firstOrFail();
    expect($finished->status)->toBe(BenchmarkResultStatus::Completed);
    expect($finished->auto_verdict)->toBe('acceptable');
    expect((float) $finished->pipeline_cost)->toEqual(0.003);

    expect($run->results()->whereKey($queuedId)->value('status'))->toBe(BenchmarkResultStatus::Cancelled);
    expect($run->fresh()->status)->toBe(BenchmarkRunStatus::Cancelled);
    expect($fake->calls)->toHaveCount(2);
})->with(['index', 'show']);

test('in-flight cases of a cancelled run are not reaped before the timeout', function () {
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    $dataset = BenchmarkDataset::factory()->forTeam($team)->create();
    BenchmarkCase::factory()->forDataset($dataset)->create();
    $pipeline = BenchmarkPipeline::factory()->forTeam($team)->create();
    $run = BenchmarkFixtures::createRun($team, $user, $dataset, $pipeline);
    $resultId = (int) $run->results()->value('id');

    app(BenchmarkRunService::class)->claim($resultId);
    app(BenchmarkRunService::class)->cancel($run->fresh());

    $this->actingAs($user, 'sanctum')
        ->getJson("/api/teams/{$team->slug}/benchmarks/runs/{$run->public_id}")
        ->assertOk()
        ->assertJsonPath('data.run.status', 'cancelled')
        ->assertJsonPath('data.run.summary.status_counts.processing', 1);

    expect($run->results()->whereKey($resultId)->value('status'))->toBe(BenchmarkResultStatus::Processing);
});
