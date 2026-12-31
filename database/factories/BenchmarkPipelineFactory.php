<?php

namespace Database\Factories;

use App\Models\Team;
use App\Modules\Benchmarks\Models\BenchmarkPipeline;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BenchmarkPipeline>
 */
class BenchmarkPipelineFactory extends Factory
{
    /**
     * @var class-string<BenchmarkPipeline>
     */
    protected $model = BenchmarkPipeline::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'name' => rtrim(fake()->unique()->sentence(2), '.').' pipeline',
            'description' => null,
            'version' => 1,
            'stages' => [
                self::stage('translate', 'openai', 'gpt-test-translator'),
            ],
        ];
    }

    /**
     * @return array{role: string, provider: string, model: string, instructions: string|null, input_price_per_million: float|null, output_price_per_million: float|null}
     */
    public static function stage(
        string $role,
        string $provider,
        string $model,
        ?string $instructions = null,
        ?float $inputPrice = null,
        ?float $outputPrice = null,
    ): array {
        return [
            'role' => $role,
            'provider' => $provider,
            'model' => $model,
            'instructions' => $instructions,
            'input_price_per_million' => $inputPrice,
            'output_price_per_million' => $outputPrice,
        ];
    }

    public function forTeam(Team $team): static
    {
        return $this->state(fn (array $attributes): array => [
            'team_id' => $team->id,
        ]);
    }

    public function draftAndReview(): static
    {
        return $this->state(fn (array $attributes): array => [
            'stages' => [
                self::stage('translate', 'openai', 'gpt-test-translator', 'Draft carefully.', 1.0, 2.0),
                self::stage('review', 'anthropic', 'claude-test-reviewer', 'Fix meaning errors only.', 3.0, 15.0),
            ],
        ]);
    }

    public function withKnownRates(float $inputPrice, float $outputPrice): static
    {
        return $this->state(fn (array $attributes): array => [
            'stages' => array_map(
                static fn (array $stage): array => [
                    ...$stage,
                    'input_price_per_million' => $inputPrice,
                    'output_price_per_million' => $outputPrice,
                ],
                $attributes['stages'],
            ),
        ]);
    }
}
