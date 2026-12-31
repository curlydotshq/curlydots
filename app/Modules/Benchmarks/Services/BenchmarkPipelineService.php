<?php

namespace App\Modules\Benchmarks\Services;

use App\Models\Team;
use App\Modules\Benchmarks\Enums\BenchmarkProvider;
use App\Modules\Benchmarks\Enums\BenchmarkStageRole;
use App\Modules\Benchmarks\Models\BenchmarkPipeline;

/**
 * @phpstan-import-type BenchmarkStage from BenchmarkPipeline
 */
class BenchmarkPipelineService
{
    public const MAX_STAGES = 3;

    public const DEFAULT_JUDGE_MODEL = 'gpt-6.1-sol';

    public function defaultProvider(): string
    {
        $configured = (string) config('benchmarks.judge_provider', BenchmarkProvider::OpenAI->value);

        $provider = BenchmarkProvider::tryFrom($configured);

        if ($provider === null) {
            return BenchmarkProvider::OpenAI->value;
        }

        return $provider->value;
    }

    public function defaultModel(): string
    {
        $configured = trim((string) config('benchmarks.judge_model', self::DEFAULT_JUDGE_MODEL));

        return $configured !== '' ? $configured : self::DEFAULT_JUDGE_MODEL;
    }

    public const REVIEW_INSTRUCTIONS = 'Only change the draft where it is wrong, unclear or violates the requirements.';

    /**
     * Translator models offered as presets. Model ids are kept exactly as requested
     * and are independent of the production translation config.
     */
    private const PRESET_TRANSLATORS = [
        'terra_6_1' => ['name' => 'Terra 6.1', 'model' => 'gpt-6.1-terra'],
        'sol_6_1' => ['name' => 'Sol 6.1', 'model' => 'gpt-6.1-sol'],
        'luna_6' => ['name' => 'Luna 6', 'model' => 'gpt-6-luna'],
    ];

    private const PRESET_REVIEWER = ['name' => 'Terra 6.1', 'model' => 'gpt-6.1-terra'];

    /**
     * Presets only prefill the editor; provider and model stay editable and no prices are assumed.
     * Each translator is offered alone and followed by a Terra 6.1 review stage.
     *
     * @return list<array{key: string, name: string, description: string, stages: list<BenchmarkStage>}>
     */
    public function presets(): array
    {
        $provider = BenchmarkProvider::OpenAI->value;
        $singleModel = [];
        $withReview = [];

        foreach (self::PRESET_TRANSLATORS as $key => $translator) {
            $translateStage = $this->stage(BenchmarkStageRole::Translate->value, $provider, $translator['model'], null);

            $singleModel[] = [
                'key' => $key,
                'name' => $translator['name'],
                'description' => sprintf('One %s translator call per case.', $translator['name']),
                'stages' => [$translateStage],
            ];

            $withReview[] = [
                'key' => $key.'_terra_review',
                'name' => sprintf('%s → %s', $translator['name'], self::PRESET_REVIEWER['name']),
                'description' => sprintf('%s drafts, %s reviews and corrects the draft against the source.', $translator['name'], self::PRESET_REVIEWER['name']),
                'stages' => [
                    $translateStage,
                    $this->stage(BenchmarkStageRole::Review->value, $provider, self::PRESET_REVIEWER['model'], self::REVIEW_INSTRUCTIONS),
                ],
            ];
        }

        return [...$singleModel, ...$withReview];
    }

    /**
     * @param  array{name: string, description?: string|null, stages: list<array<string, mixed>>}  $attributes
     */
    public function create(Team $team, array $attributes): BenchmarkPipeline
    {
        return BenchmarkPipeline::create([
            'team_id' => $team->id,
            'name' => trim($attributes['name']),
            'description' => $this->nullableString($attributes['description'] ?? null),
            'version' => 1,
            'stages' => $this->normalizeStages($attributes['stages']),
        ]);
    }

    /**
     * Updates bump the pipeline version; existing runs keep their own snapshot.
     *
     * @param  array{name: string, description?: string|null, stages: list<array<string, mixed>>}  $attributes
     */
    public function update(BenchmarkPipeline $pipeline, array $attributes): BenchmarkPipeline
    {
        $pipeline->name = trim($attributes['name']);
        $pipeline->description = $this->nullableString($attributes['description'] ?? null);
        $pipeline->stages = $this->normalizeStages($attributes['stages']);
        $pipeline->version++;
        $pipeline->save();

        return $pipeline;
    }

    /**
     * @param  list<array<string, mixed>>  $stages
     * @return list<BenchmarkStage>
     */
    private function normalizeStages(array $stages): array
    {
        return array_map(fn (array $stage): array => $this->stage(
            (string) $stage['role'],
            (string) $stage['provider'],
            trim((string) $stage['model']),
            $this->nullableString($stage['instructions'] ?? null),
            is_numeric($stage['input_price_per_million'] ?? null) ? (float) $stage['input_price_per_million'] : null,
            is_numeric($stage['output_price_per_million'] ?? null) ? (float) $stage['output_price_per_million'] : null,
        ), $stages);
    }

    /**
     * @return BenchmarkStage
     */
    private function stage(string $role, string $provider, string $model, ?string $instructions, ?float $inputPrice = null, ?float $outputPrice = null): array
    {
        return [
            'role' => $role,
            'provider' => $provider,
            'model' => $model,
            'instructions' => $instructions,
            'input_price_per_million' => $inputPrice,
            'output_price_per_million' => $outputPrice,
        ];
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
