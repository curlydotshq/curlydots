<?php

use App\Models\Team;
use App\Models\User;
use App\Modules\Benchmarks\Jobs\RunBenchmarkCaseJob;
use App\Modules\Benchmarks\Models\BenchmarkCase;
use App\Modules\Benchmarks\Models\BenchmarkDataset;
use App\Modules\Benchmarks\Models\BenchmarkPipeline;
use App\Modules\Benchmarks\Models\BenchmarkResult;
use App\Modules\Benchmarks\Models\BenchmarkRun;
use Database\Factories\BenchmarkCaseFactory;
use Database\Factories\BenchmarkPipelineFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Benchmarks\BenchmarkFixtures;

uses(RefreshDatabase::class);

beforeEach(function () {
    BenchmarkFixtures::configureProviders();
});

/**
 * @return array{dataset: BenchmarkDataset, case: BenchmarkCase, pipeline: BenchmarkPipeline, run: BenchmarkRun, result: BenchmarkResult}
 */
function benchmarkResourcesFor(Team $team): array
{
    $dataset = BenchmarkDataset::factory()->forTeam($team)->create();
    $case = BenchmarkCase::factory()->forDataset($dataset)->create();
    $pipeline = BenchmarkPipeline::factory()->forTeam($team)->create();
    $run = BenchmarkRun::factory()->forTeam($team)->create([
        'benchmark_dataset_id' => $dataset->id,
        'benchmark_pipeline_id' => $pipeline->id,
    ]);
    $result = BenchmarkResult::factory()->judged('acceptable')->create([
        'benchmark_run_id' => $run->id,
        'benchmark_case_id' => $case->id,
    ]);

    return compact('dataset', 'case', 'pipeline', 'run', 'result');
}

test('benchmark endpoints require authentication', function () {
    $team = Team::factory()->create();

    $this->getJson("/api/teams/{$team->slug}/benchmarks/setup")->assertUnauthorized();
    $this->getJson("/api/teams/{$team->slug}/benchmarks/datasets")->assertUnauthorized();
    $this->postJson("/api/teams/{$team->slug}/benchmarks/runs", [])->assertUnauthorized();
});

test('non members cannot read or mutate a team benchmark', function () {
    [, $team] = BenchmarkFixtures::memberWithTeam();
    $outsider = User::factory()->superadmin()->create();
    $resources = benchmarkResourcesFor($team);
    $base = "/api/teams/{$team->slug}/benchmarks";

    $requests = [
        ['getJson', "{$base}/setup"],
        ['getJson', "{$base}/datasets"],
        ['postJson', "{$base}/datasets"],
        ['getJson', "{$base}/datasets/{$resources['dataset']->public_id}"],
        ['postJson', "{$base}/datasets/{$resources['dataset']->public_id}/cases"],
        ['getJson', "{$base}/pipelines"],
        ['putJson', "{$base}/pipelines/{$resources['pipeline']->public_id}"],
        ['deleteJson', "{$base}/pipelines/{$resources['pipeline']->public_id}"],
        ['getJson', "{$base}/runs"],
        ['getJson', "{$base}/runs/{$resources['run']->public_id}"],
        ['getJson', "{$base}/runs/{$resources['run']->public_id}/export"],
        ['postJson', "{$base}/runs/{$resources['run']->public_id}/cancel"],
        ['postJson', "{$base}/runs/{$resources['run']->public_id}/results/{$resources['result']->public_id}/reviews"],
    ];

    foreach ($requests as [$method, $url]) {
        $this->actingAs($outsider, 'sanctum')->{$method}($url)->assertForbidden();
    }

    expect(BenchmarkDataset::query()->count())->toBe(1);
    expect(BenchmarkPipeline::query()->whereKey($resources['pipeline']->id)->exists())->toBeTrue();
});

test('nested benchmark resources of another team are never reachable through my team', function () {
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    [, $otherTeam] = BenchmarkFixtures::memberWithTeam();
    $foreign = benchmarkResourcesFor($otherTeam);
    $base = "/api/teams/{$team->slug}/benchmarks";

    $this->actingAs($user, 'sanctum');

    $this->getJson("{$base}/datasets/{$foreign['dataset']->public_id}")->assertNotFound();
    $this->postJson("{$base}/datasets/{$foreign['dataset']->public_id}/import", ['format' => 'json', 'content' => '[]'])->assertNotFound();
    $this->postJson("{$base}/datasets/{$foreign['dataset']->public_id}/cases", [
        'id' => 'x-1', 'source_language' => 'en', 'target_language' => 'de', 'source' => 'Hi', 'references' => ['Hallo'],
    ])->assertNotFound();
    $this->postJson(
        "{$base}/datasets/{$foreign['dataset']->public_id}/cases/{$foreign['case']->public_id}/references/{$foreign['case']->references[0]['id']}/verify",
        ['expected_text' => $foreign['case']->references[0]['text']],
    )->assertNotFound();
    $this->putJson("{$base}/pipelines/{$foreign['pipeline']->public_id}", [
        'name' => 'Hijack', 'stages' => [BenchmarkPipelineFactory::stage('translate', 'openai', 'gpt-x')],
    ])->assertNotFound();
    $this->deleteJson("{$base}/pipelines/{$foreign['pipeline']->public_id}")->assertNotFound();
    $this->getJson("{$base}/runs/{$foreign['run']->public_id}")->assertNotFound();
    $this->getJson("{$base}/runs/{$foreign['run']->public_id}/export")->assertNotFound();
    $this->postJson("{$base}/runs/{$foreign['run']->public_id}/cancel")->assertNotFound();
    $this->postJson("{$base}/runs/{$foreign['run']->public_id}/results/{$foreign['result']->public_id}/reviews", ['decision' => 'acceptable'])->assertNotFound();

    $mine = benchmarkResourcesFor($team);
    $this->postJson("{$base}/runs/{$mine['run']->public_id}/results/{$foreign['result']->public_id}/reviews", ['decision' => 'acceptable'])->assertNotFound();
    $this->postJson(
        "{$base}/datasets/{$mine['dataset']->public_id}/cases/{$foreign['case']->public_id}/references/{$foreign['case']->references[0]['id']}/verify",
        ['expected_text' => $foreign['case']->references[0]['text']],
    )->assertNotFound();
    $this->getJson("{$base}/runs/compare?runs[]={$mine['run']->public_id}&runs[]={$foreign['run']->public_id}")->assertNotFound();

    $this->postJson("{$base}/runs", [
        'dataset_id' => $foreign['dataset']->public_id,
        'pipeline_id' => $foreign['pipeline']->public_id,
        'judge_provider' => 'openai',
        'judge_model' => 'gpt-test-judge',
        'split' => 'test',
        'direction' => 'all',
    ])->assertUnprocessable()->assertJsonValidationErrors(['dataset_id', 'pipeline_id']);

    expect($foreign['result']->fresh()->human_reviews)->toBe([]);
    expect($foreign['pipeline']->fresh())->not->toBeNull();
    expect(BenchmarkRun::query()->where('team_id', $team->id)->count())->toBe(1);
});

test('setup exposes provider readiness booleans but never credentials', function () {
    [$user, $team] = BenchmarkFixtures::memberWithTeam();

    $response = $this->actingAs($user, 'sanctum')->getJson("/api/teams/{$team->slug}/benchmarks/setup");

    $response->assertOk();
    $providers = collect($response->json('data.providers'))->keyBy('key');
    expect($providers['openai']['configured'])->toBeTrue();
    expect($providers['gemini']['configured'])->toBeFalse();
    expect(array_keys($providers['openai']))->toBe(['key', 'configured']);
    expect($response->getContent())->not->toContain('sk-test-openai-secret');
    expect($response->getContent())->not->toContain('sk-test-anthropic-secret');
    $response->assertJsonPath('data.default_provider', 'openai');
    $response->assertJsonPath('data.default_model', 'gpt-6.1-sol');
    $response->assertJsonPath('data.limits.max_cases_per_run', 500);
    expect(collect($response->json('data.presets'))->pluck('key')->all())->toBe([
        'terra_6_1',
        'sol_6_1',
        'luna_6',
        'terra_6_1_terra_review',
        'sol_6_1_terra_review',
        'luna_6_terra_review',
    ]);

    $response->assertJsonPath('data.queue.connection', 'benchmarks');
    $response->assertJsonPath('data.queue.queue', 'benchmarks');
    expect($response->json('data.queue.retry_after_seconds'))->toBeGreaterThan($response->json('data.queue.job_timeout_seconds'));
    expect($response->json('data.queue.worker_command'))
        ->toContain('queue:work benchmarks --queue=benchmarks')
        ->toContain('--timeout='.$response->json('data.queue.job_timeout_seconds'));
});

test('pipelines validate names, providers, model ids, stage count and stage order', function () {
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    $url = "/api/teams/{$team->slug}/benchmarks/pipelines";
    $this->actingAs($user, 'sanctum');

    $this->postJson($url, [
        'name' => str_repeat('n', 121),
        'stages' => [
            BenchmarkPipelineFactory::stage('review', 'not-a-provider', 'bad model id!'),
        ],
    ])->assertUnprocessable()->assertJsonValidationErrors(['name', 'stages.0.provider', 'stages.0.model', 'stages.0.role']);

    $this->postJson($url, [
        'name' => 'Too many stages',
        'stages' => [
            BenchmarkPipelineFactory::stage('translate', 'openai', 'gpt-a'),
            BenchmarkPipelineFactory::stage('review', 'openai', 'gpt-b'),
            BenchmarkPipelineFactory::stage('review', 'openai', 'gpt-c'),
            BenchmarkPipelineFactory::stage('review', 'openai', 'gpt-d'),
        ],
    ])->assertUnprocessable()->assertJsonValidationErrors(['stages']);

    $this->postJson($url, [
        'name' => 'Keyed stages',
        'stages' => ['reviewer' => ['role' => 'review', 'provider' => 'openai', 'model' => 'gpt-5.1']],
    ])->assertUnprocessable()->assertJsonValidationErrors(['stages']);

    $this->postJson($url, [
        'name' => 'Keyed translator stage',
        'stages' => ['first' => BenchmarkPipelineFactory::stage('translate', 'openai', 'gpt-5.1')],
    ])->assertUnprocessable()->assertJsonValidationErrors(['stages']);

    expect(BenchmarkPipeline::query()->count())->toBe(0);

    $this->postJson($url, [
        'name' => 'Negative price',
        'stages' => [BenchmarkPipelineFactory::stage('translate', 'openai', 'gpt-a', null, -1.0, null)],
    ])->assertUnprocessable()->assertJsonValidationErrors(['stages.0.input_price_per_million']);

    $created = $this->postJson($url, [
        'name' => 'Draft and review',
        'stages' => [
            BenchmarkPipelineFactory::stage('translate', 'openai', 'gpt-5.1', 'Be faithful.'),
            BenchmarkPipelineFactory::stage('review', 'openrouter', 'anthropic/claude-sonnet-4.5', null, 3.0, 15.0),
        ],
    ]);

    $created->assertCreated();
    $created->assertJsonPath('data.version', 1);
    $created->assertJsonPath('data.stages.0.input_price_per_million', null);
    $created->assertJsonPath('data.stages.1.model', 'anthropic/claude-sonnet-4.5');

    $updated = $this->putJson("{$url}/{$created->json('data.id')}", [
        'name' => 'Draft and review v2',
        'stages' => [BenchmarkPipelineFactory::stage('translate', 'anthropic', 'claude-x')],
    ]);

    $updated->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.stages.0.provider', 'anthropic');
});

test('run creation snapshots configuration, applies filters and dispatches after commit', function () {
    Queue::fake();
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    $dataset = BenchmarkDataset::factory()->forTeam($team)->create();
    BenchmarkCase::factory()->forDataset($dataset)->count(3)->create();
    BenchmarkCase::factory()->forDataset($dataset)->germanToEnglish()->count(2)->create();
    BenchmarkCase::factory()->forDataset($dataset)->dev()->count(2)->create();
    $pipeline = BenchmarkPipeline::factory()->forTeam($team)->draftAndReview()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson("/api/teams/{$team->slug}/benchmarks/runs", [
        'dataset_id' => $dataset->public_id,
        'pipeline_id' => $pipeline->public_id,
        'judge_provider' => 'anthropic',
        'judge_model' => 'claude-test-judge',
        'split' => 'test',
        'direction' => 'en-de',
        'max_cases' => 2,
    ]);

    $response->assertCreated();
    $response->assertJsonPath('data.case_count', 2);
    $response->assertJsonPath('data.status', 'pending');
    $response->assertJsonPath('data.pipeline.stages.1.model', 'claude-test-reviewer');
    $response->assertJsonPath('data.judge.model', 'claude-test-judge');
    $response->assertJsonPath('data.summary.effective.counts.unjudged', 2);
    expect($response->json('data.summary.effective.acceptable_rate'))->toEqual(0);

    $run = BenchmarkRun::query()->firstOrFail();
    expect($run->results()->pluck('direction')->unique()->all())->toBe(['en-de']);
    expect($run->results()->get()->every(fn (BenchmarkResult $result): bool => $result->case_snapshot['split'] === 'test'))->toBeTrue();

    Queue::assertPushed(RunBenchmarkCaseJob::class, 2);
    Queue::assertPushed(RunBenchmarkCaseJob::class, fn (RunBenchmarkCaseJob $job): bool => $job->afterCommit === true
        && $job->tries === 1
        && $job->failOnTimeout === true
        && $job->connection === 'benchmarks'
        && $job->queue === 'benchmarks'
        && $job->timeout === config('benchmarks.job_timeout_seconds'));

    expect($run->judge_snapshot['system_prompt'])->toContain('Accept valid paraphrases');
    expect($run->judge_snapshot['schema_name'])->toBe('benchmark_judgment');
    expect($run->judge_snapshot['schema']['properties']['verdict']['enum'])->toContain('needs_context');
    expect($run->pipeline_snapshot['system_prompts'])->toHaveKeys(['translate', 'review']);

    $default = $this->actingAs($user, 'sanctum')->postJson("/api/teams/{$team->slug}/benchmarks/runs", [
        'dataset_id' => $dataset->public_id,
        'pipeline_id' => $pipeline->public_id,
        'judge_provider' => 'openai',
        'judge_model' => 'gpt-test-judge',
        'split' => 'dev',
        'direction' => 'all',
    ]);

    $default->assertCreated()->assertJsonPath('data.case_count', 2)->assertJsonPath('data.max_cases', 20);
});

test('case fingerprints cover every effective case input', function () {
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    $dataset = BenchmarkDataset::factory()->forTeam($team)->create();
    $case = BenchmarkCase::factory()->forDataset($dataset)->create();
    $pipeline = BenchmarkPipeline::factory()->forTeam($team)->create();

    $baseline = BenchmarkFixtures::createRun($team, $user, $dataset, $pipeline);
    $fingerprints = [$baseline->case_fingerprint];

    foreach ([
        ['instructions' => 'Keep it short.'],
        ['context' => 'Shown in a dialog.'],
        ['code_context' => 'button.label'],
        ['domain' => 'legal'],
        ['references' => [BenchmarkCaseFactory::reference('Bitte speichern.')]],
    ] as $change) {
        $case->update($change);
        $fingerprints[] = BenchmarkFixtures::createRun($team, $user, $dataset, $pipeline)->case_fingerprint;
    }

    expect(array_unique($fingerprints))->toHaveCount(6);
});

test('dataset snapshots keep source, license and provenance for exports', function () {
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    $dataset = BenchmarkDataset::factory()->forTeam($team)->withPublicSource('https://example.org/corpus', 'CC-BY-4.0')->create();
    BenchmarkCase::factory()->forDataset($dataset)->create();
    $pipeline = BenchmarkPipeline::factory()->forTeam($team)->create();
    $run = BenchmarkFixtures::createRun($team, $user, $dataset, $pipeline);

    $dataset->update(['license' => 'Changed later', 'source_url' => null]);

    $export = $this->actingAs($user, 'sanctum')->getJson("/api/teams/{$team->slug}/benchmarks/runs/{$run->public_id}/export");

    $export->assertOk()
        ->assertJsonPath('data.run.dataset.license', 'CC-BY-4.0')
        ->assertJsonPath('data.run.dataset.source_url', 'https://example.org/corpus')
        ->assertJsonPath('data.frozen_inputs.dataset.provenance', 'Created in tests.')
        ->assertJsonPath('data.frozen_inputs.judge.schema_name', 'benchmark_judgment')
        ->assertJsonPath('data.results.0.case.references.0.provenance', 'Factory reference.');
    expect($export->json('data.frozen_inputs.judge.system_prompt'))->toContain('Accept valid paraphrases');
});

test('run creation rejects unsafe limits, unconfigured providers and empty selections', function () {
    Queue::fake();
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    $dataset = BenchmarkDataset::factory()->forTeam($team)->create();
    BenchmarkCase::factory()->forDataset($dataset)->create();
    $pipeline = BenchmarkPipeline::factory()->forTeam($team)->create();
    $geminiPipeline = BenchmarkPipeline::factory()->forTeam($team)->create([
        'stages' => [BenchmarkPipelineFactory::stage('translate', 'gemini', 'gemini-test')],
    ]);
    $url = "/api/teams/{$team->slug}/benchmarks/runs";
    $payload = [
        'dataset_id' => $dataset->public_id,
        'pipeline_id' => $pipeline->public_id,
        'judge_provider' => 'openai',
        'judge_model' => 'gpt-test-judge',
        'split' => 'test',
        'direction' => 'all',
    ];

    $this->actingAs($user, 'sanctum');

    $this->postJson($url, [...$payload, 'max_cases' => 501])->assertUnprocessable()->assertJsonValidationErrors(['max_cases']);
    $this->postJson($url, [...$payload, 'direction' => 'en-fr'])->assertUnprocessable()->assertJsonValidationErrors(['direction']);
    $this->postJson($url, [...$payload, 'judge_provider' => 'gemini'])->assertUnprocessable()->assertJsonValidationErrors(['judge_provider']);
    $this->postJson($url, [...$payload, 'pipeline_id' => $geminiPipeline->public_id])->assertUnprocessable()->assertJsonValidationErrors(['pipeline_id']);
    $this->postJson($url, [...$payload, 'split' => 'dev'])->assertUnprocessable()->assertJsonValidationErrors(['dataset_id']);

    expect(BenchmarkRun::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

test('compare marks runs with different judges or case sets as incompatible', function () {
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    $dataset = BenchmarkDataset::factory()->forTeam($team)->create();
    BenchmarkCase::factory()->forDataset($dataset)->count(2)->create();
    $pipeline = BenchmarkPipeline::factory()->forTeam($team)->create();

    $first = BenchmarkFixtures::createRun($team, $user, $dataset, $pipeline);
    $sameSet = BenchmarkFixtures::createRun($team, $user, $dataset, $pipeline);
    $otherJudge = BenchmarkFixtures::createRun($team, $user, $dataset, $pipeline, ['judge_model' => 'gpt-other-judge']);
    $smallerSet = BenchmarkFixtures::createRun($team, $user, $dataset, $pipeline, ['max_cases' => 1]);

    $url = "/api/teams/{$team->slug}/benchmarks/runs/compare";
    $this->actingAs($user, 'sanctum');

    $this->getJson("{$url}?runs[]={$first->public_id}&runs[]={$sameSet->public_id}")
        ->assertOk()
        ->assertJsonPath('data.compatibility.compatible', true);

    $incompatible = $this->getJson("{$url}?runs[]={$first->public_id}&runs[]={$otherJudge->public_id}&runs[]={$smallerSet->public_id}");
    $incompatible->assertOk()->assertJsonPath('data.compatibility.compatible', false);
    expect($incompatible->json('data.compatibility.reasons'))->toHaveCount(2);
});
