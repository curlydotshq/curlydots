<?php

namespace Database\Factories;

use App\Modules\Benchmarks\Enums\BenchmarkResultStatus;
use App\Modules\Benchmarks\Models\BenchmarkResult;
use App\Modules\Benchmarks\Models\BenchmarkRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BenchmarkResult>
 */
class BenchmarkResultFactory extends Factory
{
    /**
     * @var class-string<BenchmarkResult>
     */
    protected $model = BenchmarkResult::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'benchmark_run_id' => BenchmarkRun::factory(),
            'benchmark_case_id' => null,
            'position' => fake()->unique()->numberBetween(1, 1_000_000),
            'direction' => 'en-de',
            'case_snapshot' => [
                'case_id' => null,
                'external_id' => 'factory-case',
                'source_language' => 'en',
                'target_language' => 'de',
                'formality' => null,
                'domain' => 'ui',
                'split' => 'test',
                'source_text' => 'Save your changes.',
                'instructions' => null,
                'context' => null,
                'code_context' => null,
                'references' => [BenchmarkCaseFactory::reference('Speichere deine Änderungen.')],
                'metadata' => null,
            ],
            'status' => BenchmarkResultStatus::Pending,
            'stage_outputs' => [],
            'human_reviews' => [],
        ];
    }

    public function judged(string $verdict, string $translation = 'Speichern Sie Ihre Änderungen.'): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => BenchmarkResultStatus::Completed,
            'final_translation' => $translation,
            'auto_verdict' => $verdict,
            'auto_errors' => [],
            'judge_output' => ['verdict' => $verdict, 'rationale' => 'Factory judgment.', 'errors' => []],
        ]);
    }

    public function failedAt(string $stage): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => BenchmarkResultStatus::Failed,
            'failure_stage' => $stage,
            'error_message' => 'Factory failure.',
        ]);
    }
}
