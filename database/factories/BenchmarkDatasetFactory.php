<?php

namespace Database\Factories;

use App\Models\Team;
use App\Modules\Benchmarks\Models\BenchmarkDataset;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BenchmarkDataset>
 */
class BenchmarkDatasetFactory extends Factory
{
    /**
     * @var class-string<BenchmarkDataset>
     */
    protected $model = BenchmarkDataset::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'name' => rtrim(fake()->unique()->sentence(3), '.'),
            'description' => fake()->optional()->sentence(),
            'version' => 1,
            'source_url' => null,
            'license' => null,
            'provenance' => 'Created in tests.',
            'starter_key' => null,
            'changelog' => [[
                'version' => 1,
                'change' => 'created',
                'summary' => 'Dataset created.',
                'user_id' => null,
                'user_name' => null,
                'at' => now()->toIso8601String(),
            ]],
        ];
    }

    public function forTeam(Team $team): static
    {
        return $this->state(fn (array $attributes): array => [
            'team_id' => $team->id,
        ]);
    }

    public function withPublicSource(string $sourceUrl, string $license): static
    {
        return $this->state(fn (array $attributes): array => [
            'source_url' => $sourceUrl,
            'license' => $license,
        ]);
    }
}
