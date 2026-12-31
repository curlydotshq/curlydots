<?php

namespace Database\Factories;

use App\Modules\Benchmarks\Models\BenchmarkCase;
use App\Modules\Benchmarks\Models\BenchmarkDataset;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<BenchmarkCase>
 */
class BenchmarkCaseFactory extends Factory
{
    /**
     * @var class-string<BenchmarkCase>
     */
    protected $model = BenchmarkCase::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'benchmark_dataset_id' => BenchmarkDataset::factory(),
            'external_id' => 'case-'.fake()->unique()->numerify('#####'),
            'source_language' => 'en',
            'target_language' => 'de',
            'formality' => null,
            'domain' => 'ui',
            'split' => 'test',
            'source_text' => 'Save your changes before leaving.',
            'instructions' => null,
            'context' => null,
            'code_context' => null,
            'references' => [self::reference('Speichere deine Änderungen, bevor du die Seite verlässt.')],
            'metadata' => null,
            'added_in_version' => 1,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function reference(string $text, string $status = BenchmarkCase::REFERENCE_STATUS_UNVERIFIED, string $origin = 'import'): array
    {
        return [
            'id' => (string) Str::uuid(),
            'text' => $text,
            'status' => $status,
            'origin' => $origin,
            'provenance' => 'Factory reference.',
            'added_in_version' => 1,
            'approved_by_user_id' => null,
            'approved_by_name' => null,
            'approved_at' => null,
            'source_result_id' => null,
        ];
    }

    public function forDataset(BenchmarkDataset $dataset): static
    {
        return $this->state(fn (array $attributes): array => [
            'benchmark_dataset_id' => $dataset->id,
            'added_in_version' => $dataset->version,
        ]);
    }

    public function germanToEnglish(): static
    {
        return $this->state(fn (array $attributes): array => [
            'source_language' => 'de',
            'target_language' => 'en',
            'source_text' => 'Die Datei konnte nicht gespeichert werden.',
            'references' => [self::reference('The file could not be saved.')],
        ]);
    }

    public function dev(): static
    {
        return $this->state(fn (array $attributes): array => [
            'split' => 'dev',
        ]);
    }

    /**
     * @param  list<string>  $references
     */
    public function withText(string $sourceText, array $references): static
    {
        return $this->state(fn (array $attributes): array => [
            'source_text' => $sourceText,
            'references' => array_map(static fn (string $reference): array => self::reference($reference), $references),
        ]);
    }
}
