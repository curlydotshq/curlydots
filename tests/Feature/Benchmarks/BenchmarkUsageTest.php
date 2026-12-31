<?php

use App\Models\Team;
use App\Models\User;
use App\Modules\Benchmarks\Enums\BenchmarkResultStatus;
use App\Modules\Benchmarks\Models\BenchmarkCase;
use App\Modules\Benchmarks\Models\BenchmarkDataset;
use App\Modules\Benchmarks\Models\BenchmarkPipeline;
use App\Modules\Benchmarks\Models\BenchmarkResult;
use App\Modules\Benchmarks\Models\BenchmarkRun;
use App\Modules\Benchmarks\Services\BenchmarkModelClient;
use App\Modules\Benchmarks\Services\BenchmarkPromptBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\StructuredResponseFake;
use Prism\Prism\ValueObjects\Usage;
use Tests\Feature\Benchmarks\BenchmarkFixtures;

uses(RefreshDatabase::class);

beforeEach(function () {
    BenchmarkFixtures::configureProviders();
});

/**
 * @param  array<string, mixed>  $structured
 */
function prismStructuredResponse(array $structured, Usage $usage): StructuredResponseFake
{
    return StructuredResponseFake::make()->withStructured($structured)->withUsage($usage);
}

function prismTranslation(Usage $usage): StructuredResponseFake
{
    return prismStructuredResponse(['translation' => 'Speichere deine Änderungen.', 'notes' => ''], $usage);
}

function prismJudgment(Usage $usage): StructuredResponseFake
{
    return prismStructuredResponse(['verdict' => 'acceptable', 'rationale' => 'Faithful.', 'errors' => []], $usage);
}

/**
 * Creates a single-case run with explicit base rates for the translator (1/4 per 1M)
 * and the judge (2/8 per 1M), executed through the real Prism adapter.
 *
 * @return array{0: User, 1: Team, 2: BenchmarkRun}
 */
function runPricedBenchmarkThroughPrism(StructuredResponseFake $stageResponse, StructuredResponseFake $judgeResponse): array
{
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    $dataset = BenchmarkDataset::factory()->forTeam($team)->create();
    BenchmarkCase::factory()->forDataset($dataset)->create();
    $pipeline = BenchmarkPipeline::factory()->forTeam($team)->withKnownRates(1.0, 4.0)->create();
    $run = BenchmarkFixtures::createRun($team, $user, $dataset, $pipeline, [
        'judge_input_price_per_million' => 2.0,
        'judge_output_price_per_million' => 8.0,
    ]);

    $prism = Prism::fake([$stageResponse, $judgeResponse]);
    BenchmarkFixtures::runJobs($run);
    $prism->assertCallCount(2);

    return [$user, $team, $run];
}

test('the prism adapter preserves cached-input and reasoning token categories', function () {
    $prism = Prism::fake([
        prismTranslation(new Usage(promptTokens: 100, completionTokens: 20, cacheWriteInputTokens: 0, cacheReadInputTokens: 1024, thoughtTokens: 64)),
        prismTranslation(new Usage(100, 20)),
    ]);

    $client = app(BenchmarkModelClient::class);
    $schema = app(BenchmarkPromptBuilder::class)->stageSchema();

    $cached = $client->generate('openai', 'gpt-test', 'system', 'prompt', $schema);
    $plain = $client->generate('openai', 'gpt-test', 'system', 'prompt', $schema);

    expect($cached->usage())->toBe([
        'prompt_tokens' => 100,
        'completion_tokens' => 20,
        'cache_read_input_tokens' => 1024,
        'cache_write_input_tokens' => 0,
        'thought_tokens' => 64,
    ]);
    expect($cached->hasExtraBilledTokens())->toBeTrue();

    expect($plain->usage())->toBe([
        'prompt_tokens' => 100,
        'completion_tokens' => 20,
        'cache_read_input_tokens' => null,
        'cache_write_input_tokens' => null,
        'thought_tokens' => null,
    ]);
    expect($plain->hasExtraBilledTokens())->toBeFalse();
    $prism->assertCallCount(2);
});

test('cached stage input makes pipeline cost unknown while a plain judge call stays priced', function () {
    [$user, $team, $run] = runPricedBenchmarkThroughPrism(
        prismTranslation(new Usage(promptTokens: 100, completionTokens: 20, cacheReadInputTokens: 1024)),
        prismJudgment(new Usage(promptTokens: 2000, completionTokens: 100, cacheReadInputTokens: 0, thoughtTokens: 0)),
    );

    $result = BenchmarkResult::query()->where('benchmark_run_id', $run->id)->firstOrFail();
    $stage = $result->stage_outputs[0];

    expect($result->status)->toBe(BenchmarkResultStatus::Completed);
    expect($stage['prompt_tokens'])->toBe(100);
    expect($stage['cache_read_input_tokens'])->toBe(1024);
    expect($stage['thought_tokens'])->toBeNull();
    expect($stage['cost'])->toBeNull();
    expect($stage['cost_unknown_reason'])->toContain('cached-input or reasoning');
    expect($result->pipeline_prompt_tokens)->toBe(100);
    expect($result->pipeline_cost)->toBeNull();

    expect((float) $result->judge_cost)->toEqual(0.0048);
    expect($result->judge_output['usage'])->toBe([
        'prompt_tokens' => 2000,
        'completion_tokens' => 100,
        'cache_read_input_tokens' => 0,
        'cache_write_input_tokens' => null,
        'thought_tokens' => 0,
    ]);
    expect($result->judge_output['cost_unknown_reason'])->toBeNull();

    $summary = $this->actingAs($user, 'sanctum')
        ->getJson("/api/teams/{$team->slug}/benchmarks/runs/{$run->public_id}")
        ->assertOk()
        ->json('data.run.summary.usage');

    expect($summary['pipeline_cost'])->toBeNull();
    expect($summary['judge_cost'])->toEqual(0.0048);
});

test('judge reasoning tokens make judge cost unknown and are exported with the result', function () {
    [$user, $team, $run] = runPricedBenchmarkThroughPrism(
        prismTranslation(new Usage(promptTokens: 1000, completionTokens: 500)),
        prismJudgment(new Usage(promptTokens: 2000, completionTokens: 100, thoughtTokens: 640)),
    );

    $result = BenchmarkResult::query()->where('benchmark_run_id', $run->id)->firstOrFail();

    expect((float) $result->pipeline_cost)->toEqual(0.003);
    expect($result->judge_cost)->toBeNull();
    expect($result->judge_prompt_tokens)->toBe(2000);

    $export = $this->actingAs($user, 'sanctum')
        ->getJson("/api/teams/{$team->slug}/benchmarks/runs/{$run->public_id}/export")
        ->assertOk();

    $export->assertJsonPath('data.results.0.judge.usage.thought_tokens', 640)
        ->assertJsonPath('data.results.0.judge.usage.prompt_tokens', 2000)
        ->assertJsonPath('data.results.0.judge.cost_unknown_reason', 'The call used cached-input or reasoning tokens, which have no configured rate.')
        ->assertJsonPath('data.results.0.usage.judge_cost', null)
        ->assertJsonPath('data.results.0.stages.0.cache_read_input_tokens', null)
        ->assertJsonPath('data.run.summary.usage.judge_cost', null);
    expect($export->json('data.run.summary.usage.pipeline_cost'))->toEqual(0.003);
});

test('plain base-priced calls with zero extra categories keep known costs and zero counts', function () {
    [, , $run] = runPricedBenchmarkThroughPrism(
        prismTranslation(new Usage(promptTokens: 1000, completionTokens: 500, cacheWriteInputTokens: 0, cacheReadInputTokens: 0, thoughtTokens: 0)),
        prismJudgment(new Usage(promptTokens: 2000, completionTokens: 100)),
    );

    $result = BenchmarkResult::query()->where('benchmark_run_id', $run->id)->firstOrFail();
    $stage = $result->stage_outputs[0];

    expect($stage['cache_read_input_tokens'])->toBe(0);
    expect($stage['cache_write_input_tokens'])->toBe(0);
    expect($stage['thought_tokens'])->toBe(0);
    expect($stage['cost'])->toEqual(0.003);
    expect($stage['cost_unknown_reason'])->toBeNull();
    expect((float) $result->pipeline_cost)->toEqual(0.003);
    expect((float) $result->judge_cost)->toEqual(0.0048);
});

test('missing base rates still report unknown cost with a reason', function () {
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    $dataset = BenchmarkDataset::factory()->forTeam($team)->create();
    BenchmarkCase::factory()->forDataset($dataset)->create();
    $pipeline = BenchmarkPipeline::factory()->forTeam($team)->create();
    $run = BenchmarkFixtures::createRun($team, $user, $dataset, $pipeline);

    Prism::fake([
        prismTranslation(new Usage(100, 20)),
        prismJudgment(new Usage(300, 60)),
    ]);
    BenchmarkFixtures::runJobs($run);

    $result = BenchmarkResult::query()->where('benchmark_run_id', $run->id)->firstOrFail();

    expect($result->stage_outputs[0]['cost'])->toBeNull();
    expect($result->stage_outputs[0]['cost_unknown_reason'])->toBe('No explicit input and output rates are configured.');
    expect($result->judge_output['cost_unknown_reason'])->toBe('No explicit input and output rates are configured.');
});
