<?php

use App\Models\Team;
use App\Models\User;
use App\Modules\Benchmarks\Enums\BenchmarkResultStatus;
use App\Modules\Benchmarks\Enums\BenchmarkRunStatus;
use App\Modules\Benchmarks\Jobs\RunBenchmarkCaseJob;
use App\Modules\Benchmarks\Models\BenchmarkCase;
use App\Modules\Benchmarks\Models\BenchmarkDataset;
use App\Modules\Benchmarks\Models\BenchmarkPipeline;
use App\Modules\Benchmarks\Models\BenchmarkResult;
use App\Modules\Benchmarks\Models\BenchmarkRun;
use App\Modules\Benchmarks\Services\BenchmarkRunService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Benchmarks\BenchmarkFixtures;
use Tests\Feature\Benchmarks\FakeBenchmarkModelClient;

uses(RefreshDatabase::class);

beforeEach(function () {
    BenchmarkFixtures::configureProviders();
});

/**
 * Runs the first case to completion, then puts the parent back to "running" as if the
 * worker stopped after saving the result and before updating the run.
 *
 * @return array{0: User, 1: Team, 2: BenchmarkRun, 3: FakeBenchmarkModelClient, 4: int}
 */
function runWithCompletedFirstCase(int $caseCount): array
{
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    $dataset = BenchmarkDataset::factory()->forTeam($team)->create();
    BenchmarkCase::factory()->forDataset($dataset)->count($caseCount)->create();
    $pipeline = BenchmarkPipeline::factory()->forTeam($team)->withKnownRates(1.0, 4.0)->create();
    $run = BenchmarkFixtures::createRun($team, $user, $dataset, $pipeline);

    $fake = BenchmarkFixtures::fakeClient()->push(
        FakeBenchmarkModelClient::translation('Eins', 1000, 500),
        FakeBenchmarkModelClient::judgment('acceptable'),
    );

    $completedId = (int) $run->results()->where('position', 1)->value('id');
    app()->call([new RunBenchmarkCaseJob($completedId), 'handle']);

    BenchmarkRun::query()->whereKey($run->id)->update(['status' => BenchmarkRunStatus::Running->value, 'finished_at' => null]);

    return [$user, $team, $run, $fake, $completedId];
}

/**
 * @return array<string, mixed>
 */
function recoverThrough(string $path, User $user, Team $team, BenchmarkRun $run, int $resultId): array
{
    $base = "/api/teams/{$team->slug}/benchmarks/runs";

    return match ($path) {
        'callback' => (function () use ($run, $resultId): array {
            (new RunBenchmarkCaseJob($resultId))->failed(new TimeoutExceededException('Late timeout for a finished case.'));

            return ['status' => $run->fresh()->status->value];
        })(),
        'index' => collect(test()->actingAs($user, 'sanctum')->getJson($base)->assertOk()->json('data'))->firstWhere('id', $run->public_id),
        'show' => test()->actingAs($user, 'sanctum')->getJson("{$base}/{$run->public_id}")->assertOk()->json('data.run'),
    };
}

test('a running parent whose results are all terminal is completed without touching the finished result', function (string $path) {
    [$user, $team, $run, $fake, $completedId] = runWithCompletedFirstCase(1);
    $before = BenchmarkResult::query()->findOrFail($completedId)->getAttributes();

    $payload = recoverThrough($path, $user, $team, $run, $completedId);

    expect($payload['status'])->toBe('completed');
    expect($run->fresh()->status)->toBe(BenchmarkRunStatus::Completed);
    expect($run->fresh()->finished_at)->not->toBeNull();

    $after = BenchmarkResult::query()->findOrFail($completedId);
    expect($after->status)->toBe(BenchmarkResultStatus::Completed);
    expect($after->auto_verdict)->toBe('acceptable');
    expect((float) $after->pipeline_cost)->toEqual(0.003);
    expect($after->getAttributes())->toBe($before);
    expect($fake->calls)->toHaveCount(2);
})->with(['callback', 'index', 'show']);

test('a running parent with another open result stays running', function (string $path) {
    [$user, $team, $run, $fake, $completedId] = runWithCompletedFirstCase(2);

    $payload = recoverThrough($path, $user, $team, $run, $completedId);

    expect($payload['status'])->toBe('running');
    expect($run->fresh()->status)->toBe(BenchmarkRunStatus::Running);
    expect($run->results()->where('position', 2)->value('status'))->toBe(BenchmarkResultStatus::Pending);
    expect($fake->calls)->toHaveCount(2);
})->with(['callback', 'index', 'show']);

test('a cancelled parent keeps its status during recovery', function (string $path) {
    [$user, $team, $run, $fake, $completedId] = runWithCompletedFirstCase(2);
    app(BenchmarkRunService::class)->cancel($run->fresh());

    $payload = recoverThrough($path, $user, $team, $run, $completedId);

    expect($payload['status'])->toBe('cancelled');
    expect($run->fresh()->status)->toBe(BenchmarkRunStatus::Cancelled);
    expect($run->results()->where('position', 2)->value('status'))->toBe(BenchmarkResultStatus::Cancelled);
    expect($fake->calls)->toHaveCount(2);
})->with(['callback', 'index', 'show']);

/**
 * @return list<string>
 */
function benchmarkListQueries(User $user, Team $team): array
{
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    test()->actingAs($user, 'sanctum')->getJson("/api/teams/{$team->slug}/benchmarks/runs")->assertOk();

    return $queries;
}

function activeRunWithProcessingCase(Team $team, User $user, BenchmarkDataset $dataset, BenchmarkPipeline $pipeline): BenchmarkRun
{
    $run = BenchmarkFixtures::createRun($team, $user, $dataset, $pipeline);
    app(BenchmarkRunService::class)->claim((int) $run->results()->value('id'));

    return $run;
}

test('polling the run list uses constrained summary columns and a constant number of queries', function () {
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    $dataset = BenchmarkDataset::factory()->forTeam($team)->create();
    BenchmarkCase::factory()->forDataset($dataset)->create();
    $pipeline = BenchmarkPipeline::factory()->forTeam($team)->create();

    activeRunWithProcessingCase($team, $user, $dataset, $pipeline);
    activeRunWithProcessingCase($team, $user, $dataset, $pipeline);
    $stale = activeRunWithProcessingCase($team, $user, $dataset, $pipeline);
    BenchmarkResult::query()->where('benchmark_run_id', $stale->id)->update(['claimed_at' => now()->subDay()]);

    $recoveryQueries = benchmarkListQueries($user, $team);

    expect($stale->fresh()->status)->toBe(BenchmarkRunStatus::Completed);
    expect($stale->results()->value('status'))->toBe(BenchmarkResultStatus::Failed);

    $fewRunsQueries = benchmarkListQueries($user, $team);

    foreach (range(1, 4) as $unused) {
        activeRunWithProcessingCase($team, $user, $dataset, $pipeline);
    }

    $manyRunsQueries = benchmarkListQueries($user, $team);

    expect(count($manyRunsQueries))->toBe(count($fewRunsQueries));
    expect(count($recoveryQueries))->toBeLessThanOrEqual(count($fewRunsQueries) + 1);

    $resultQueries = array_values(array_filter(
        [...$recoveryQueries, ...$fewRunsQueries, ...$manyRunsQueries],
        static fn (string $sql): bool => str_contains($sql, 'benchmark_results'),
    ));

    expect($resultQueries)->not->toBeEmpty();

    foreach ($resultQueries as $sql) {
        expect($sql)->not->toMatch('/select\s+\*\s+from\s+["`]?benchmark_results/i');
        expect($sql)->not->toContain('stage_outputs');
        expect($sql)->not->toContain('case_snapshot');
        expect($sql)->not->toContain('human_reviews');
    }

    $payload = test()->actingAs($user, 'sanctum')->getJson("/api/teams/{$team->slug}/benchmarks/runs")->json('data');
    expect(collect($payload)->where('status', 'running'))->toHaveCount(6);
});
