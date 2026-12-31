<?php

use App\Modules\Benchmarks\Jobs\RunBenchmarkCaseJob;
use App\Modules\Benchmarks\Models\BenchmarkCase;
use App\Modules\Benchmarks\Models\BenchmarkDataset;
use App\Modules\Benchmarks\Models\BenchmarkPipeline;
use App\Modules\Benchmarks\Models\BenchmarkResult;
use App\Modules\Benchmarks\Models\BenchmarkRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Benchmarks\BenchmarkFixtures;

uses(RefreshDatabase::class);

beforeEach(function () {
    BenchmarkFixtures::configureProviders();
});

/**
 * @return array<string, mixed>
 */
function queueReadinessRunPayload(BenchmarkDataset $dataset, BenchmarkPipeline $pipeline): array
{
    return [
        'dataset_id' => $dataset->public_id,
        'pipeline_id' => $pipeline->public_id,
        'judge_provider' => 'openai',
        'judge_model' => 'gpt-test-judge',
        'split' => 'test',
        'direction' => 'all',
    ];
}

test('runs are rejected before anything is created when the benchmark queue is not asynchronous', function (string $driver) {
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    $dataset = BenchmarkDataset::factory()->forTeam($team)->create();
    BenchmarkCase::factory()->forDataset($dataset)->count(2)->create();
    $pipeline = BenchmarkPipeline::factory()->forTeam($team)->create();
    $fake = BenchmarkFixtures::fakeClient();

    config(['queue.connections.benchmarks' => ['driver' => $driver]]);

    $setup = $this->actingAs($user, 'sanctum')->getJson("/api/teams/{$team->slug}/benchmarks/setup")->assertOk();
    $setup->assertJsonPath('data.queue.driver', $driver)->assertJsonPath('data.queue.supports_async', false);
    expect($setup->json('data.queue.unsupported_reason'))->toContain("\"{$driver}\" driver");

    $this->postJson("/api/teams/{$team->slug}/benchmarks/runs", queueReadinessRunPayload($dataset, $pipeline))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['queue' => 'persistent asynchronous queue']);

    expect(BenchmarkRun::query()->count())->toBe(0);
    expect(BenchmarkResult::query()->count())->toBe(0);
    expect($fake->calls)->toBe([]);
})->with(['sync', 'null']);

test('the run service refuses synchronous queues even when called directly', function () {
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    $dataset = BenchmarkDataset::factory()->forTeam($team)->create();
    BenchmarkCase::factory()->forDataset($dataset)->create();
    $pipeline = BenchmarkPipeline::factory()->forTeam($team)->create();
    $fake = BenchmarkFixtures::fakeClient();
    Queue::fake();

    config(['queue.connections.benchmarks' => ['driver' => 'sync']]);

    expect(fn () => app(App\Modules\Benchmarks\Services\BenchmarkRunService::class)->create($team, $user, $dataset, $pipeline, [
        'split' => 'test',
        'direction' => 'all',
        'max_cases' => 5,
        'judge_provider' => 'openai',
        'judge_model' => 'gpt-test-judge',
    ]))->toThrow(ValidationException::class);

    expect(BenchmarkRun::query()->count())->toBe(0);
    Queue::assertNothingPushed();
    expect($fake->calls)->toBe([]);
});

test('runs on a persistent queue are accepted and queued without calling providers in the request', function () {
    Queue::fake();
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    $dataset = BenchmarkDataset::factory()->forTeam($team)->create();
    BenchmarkCase::factory()->forDataset($dataset)->count(2)->create();
    $pipeline = BenchmarkPipeline::factory()->forTeam($team)->create();
    $fake = BenchmarkFixtures::fakeClient();

    $this->actingAs($user, 'sanctum')
        ->getJson("/api/teams/{$team->slug}/benchmarks/setup")
        ->assertJsonPath('data.queue.driver', 'database')
        ->assertJsonPath('data.queue.supports_async', true)
        ->assertJsonPath('data.queue.unsupported_reason', null);

    $this->postJson("/api/teams/{$team->slug}/benchmarks/runs", queueReadinessRunPayload($dataset, $pipeline))
        ->assertCreated()
        ->assertJsonPath('data.case_count', 2);

    Queue::assertPushedOn('benchmarks', RunBenchmarkCaseJob::class);
    Queue::assertPushed(RunBenchmarkCaseJob::class, 2);
    expect($fake->calls)->toBe([]);
});
