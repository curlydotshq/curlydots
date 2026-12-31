<?php

namespace Database\Factories;

use App\Models\Team;
use App\Modules\Benchmarks\Enums\BenchmarkRunStatus;
use App\Modules\Benchmarks\Models\BenchmarkRun;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<BenchmarkRun>
 */
class BenchmarkRunFactory extends Factory
{
    /**
     * @var class-string<BenchmarkRun>
     */
    protected $model = BenchmarkRun::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'benchmark_dataset_id' => null,
            'benchmark_pipeline_id' => null,
            'created_by_user_id' => null,
            'status' => BenchmarkRunStatus::Pending,
            'split' => 'test',
            'direction' => 'all',
            'max_cases' => 20,
            'case_count' => 0,
            'dataset_version' => 1,
            'case_fingerprint' => hash('sha256', Str::random(16)),
            'judge_fingerprint' => hash('sha256', 'judge'),
            'dataset_snapshot' => ['id' => (string) Str::uuid(), 'name' => 'Factory dataset', 'version' => 1],
            'pipeline_snapshot' => [
                'id' => (string) Str::uuid(),
                'name' => 'Factory pipeline',
                'version' => 1,
                'stages' => [BenchmarkPipelineFactory::stage('translate', 'openai', 'gpt-test-translator')],
            ],
            'judge_snapshot' => [
                'provider' => 'openai',
                'model' => 'gpt-test-judge',
                'input_price_per_million' => null,
                'output_price_per_million' => null,
                'rubric_version' => 'v1',
                'rubric_hash' => hash('sha256', 'rubric'),
            ],
            'started_at' => null,
            'finished_at' => null,
        ];
    }

    public function forTeam(Team $team): static
    {
        return $this->state(fn (array $attributes): array => [
            'team_id' => $team->id,
        ]);
    }

    public function completed(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => BenchmarkRunStatus::Completed,
            'started_at' => now()->subMinutes(5),
            'finished_at' => now(),
        ]);
    }
}
