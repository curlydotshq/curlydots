<?php

use App\Models\Team;
use App\Models\User;
use App\Modules\Benchmarks\Models\BenchmarkPipeline;
use App\Modules\Benchmarks\Services\BenchmarkPipelineService;
use Database\Seeders\BenchmarkSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * @return list<array{0: string, 1: string, 2: list<array{0: string, 1: string}>}>
 */
function expectedBenchmarkPresets(): array
{
    return [
        ['terra_6_1', 'Terra 6.1', [['translate', 'gpt-6.1-terra']]],
        ['sol_6_1', 'Sol 6.1', [['translate', 'gpt-6.1-sol']]],
        ['luna_6', 'Luna 6', [['translate', 'gpt-6-luna']]],
        ['terra_6_1_terra_review', 'Terra 6.1 → Terra 6.1', [['translate', 'gpt-6.1-terra'], ['review', 'gpt-6.1-terra']]],
        ['sol_6_1_terra_review', 'Sol 6.1 → Terra 6.1', [['translate', 'gpt-6.1-sol'], ['review', 'gpt-6.1-terra']]],
        ['luna_6_terra_review', 'Luna 6 → Terra 6.1', [['translate', 'gpt-6-luna'], ['review', 'gpt-6.1-terra']]],
    ];
}

test('presets are exactly the six requested openai pipelines with terra as the review stage', function () {
    $presets = app(BenchmarkPipelineService::class)->presets();

    expect($presets)->toHaveCount(6);

    foreach (expectedBenchmarkPresets() as $position => [$key, $name, $stages]) {
        $preset = $presets[$position];

        expect($preset['key'])->toBe($key);
        expect($preset['name'])->toBe($name);
        expect(array_map(static fn (array $stage): array => [$stage['role'], $stage['model']], $preset['stages']))->toBe($stages);

        foreach ($preset['stages'] as $stage) {
            expect($stage['provider'])->toBe('openai');
            expect($stage['input_price_per_million'])->toBeNull();
            expect($stage['output_price_per_million'])->toBeNull();
            expect($stage['instructions'])->toBe($stage['role'] === 'review' ? BenchmarkPipelineService::REVIEW_INSTRUCTIONS : null);
        }
    }
});

test('presets and judge defaults ignore the production translation config', function () {
    config(['ai_translation.provider' => 'anthropic', 'ai_translation.model' => 'claude-production-model']);
    $service = app(BenchmarkPipelineService::class);

    $models = collect($service->presets())->flatMap(static fn (array $preset): array => $preset['stages']);

    expect($models->pluck('provider')->unique()->all())->toBe(['openai']);
    expect($models->pluck('model')->contains('claude-production-model'))->toBeFalse();
    expect($service->defaultProvider())->toBe('openai');
    expect($service->defaultModel())->toBe('gpt-6.1-sol');
});

test('the scoring judge defaults to openai gpt-6.1-sol', function () {
    $service = app(BenchmarkPipelineService::class);

    expect(config('benchmarks.judge_provider'))->toBe('openai');
    expect(config('benchmarks.judge_model'))->toBe('gpt-6.1-sol');
    expect($service->defaultProvider())->toBe('openai');
    expect($service->defaultModel())->toBe('gpt-6.1-sol');
});

test('benchmark judge config overrides the defaults without changing the six terra review presets', function () {
    $service = app(BenchmarkPipelineService::class);
    $presets = $service->presets();

    config(['benchmarks.judge_provider' => 'anthropic', 'benchmarks.judge_model' => ' claude-test-judge ']);

    expect($service->defaultProvider())->toBe('anthropic');
    expect($service->defaultModel())->toBe('claude-test-judge');
    expect($service->presets())->toBe($presets);

    config(['benchmarks.judge_provider' => 'unknown-provider', 'benchmarks.judge_model' => '  ']);

    expect($service->defaultProvider())->toBe('openai');
    expect($service->defaultModel())->toBe('gpt-6.1-sol');
    expect($service->presets())->toBe($presets);

    foreach (expectedBenchmarkPresets() as $position => [$key, $name, $stages]) {
        expect($presets[$position]['key'])->toBe($key);
        expect($presets[$position]['name'])->toBe($name);
        expect(array_map(static fn (array $stage): array => [$stage['role'], $stage['model']], $presets[$position]['stages']))->toBe($stages);
    }
});

test('the seeder creates the six preset pipelines for a fresh local team', function () {
    $user = User::factory()->create(['email' => 'local@curlydots.com']);
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'owner']);

    $this->seed(BenchmarkSeeder::class);
    $this->seed(BenchmarkSeeder::class);

    $pipelines = BenchmarkPipeline::query()->where('team_id', $team->id)->orderBy('id')->get();

    expect($pipelines->pluck('name')->all())->toBe(array_column(expectedBenchmarkPresets(), 1));
    expect($pipelines->firstWhere('name', 'Luna 6 → Terra 6.1')?->stages[0]['model'])->toBe('gpt-6-luna');
    expect($pipelines->firstWhere('name', 'Luna 6 → Terra 6.1')?->stages[1]['model'])->toBe('gpt-6.1-terra');
});
