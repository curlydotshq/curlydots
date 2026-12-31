<?php

namespace App\Modules\Benchmarks\Services;

use App\Modules\Benchmarks\Enums\BenchmarkErrorCategory;
use App\Modules\Benchmarks\Enums\BenchmarkProvider;
use App\Modules\Benchmarks\Enums\BenchmarkVerdict;
use App\Modules\Benchmarks\Models\BenchmarkCase;
use App\Modules\Benchmarks\Models\BenchmarkDataset;
use App\Modules\Benchmarks\Models\BenchmarkPipeline;
use App\Modules\Benchmarks\Models\BenchmarkResult;
use App\Modules\Benchmarks\Models\BenchmarkRun;

/**
 * Shapes benchmark models for the API. Never includes provider credentials.
 */
class BenchmarkPresenter
{
    public function __construct(
        private readonly BenchmarkPipelineService $pipelines,
        private readonly BenchmarkQueueConfiguration $queueConfiguration,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function setup(): array
    {
        return [
            'providers' => array_map(static fn (BenchmarkProvider $provider): array => [
                'key' => $provider->value,
                'configured' => $provider->isConfigured(),
            ], BenchmarkProvider::cases()),
            'default_provider' => $this->pipelines->defaultProvider(),
            'default_model' => $this->pipelines->defaultModel(),
            'presets' => $this->pipelines->presets(),
            'limits' => [
                'max_cases_per_run' => (int) config('benchmarks.max_cases_per_run'),
                'default_cases_per_run' => (int) config('benchmarks.default_cases_per_run'),
                'max_stages' => BenchmarkPipelineService::MAX_STAGES,
                'import_max_bytes' => (int) config('benchmarks.import_max_bytes'),
                'import_max_cases' => (int) config('benchmarks.import_max_cases'),
            ],
            'directions' => config('benchmarks.supported_directions'),
            'verdicts' => BenchmarkVerdict::values(),
            'error_categories' => BenchmarkErrorCategory::values(),
            'rubric_version' => BenchmarkPromptBuilder::RUBRIC_VERSION,
            'queue' => [
                'connection' => $this->queueConfiguration->connectionName(),
                'queue' => $this->queueConfiguration->queueName(),
                'driver' => $this->queueConfiguration->driver(),
                'is_sync' => $this->queueConfiguration->driver() === 'sync',
                'supports_async' => $this->queueConfiguration->supportsAsyncExecution(),
                'unsupported_reason' => $this->queueConfiguration->unsupportedReason(),
                'job_timeout_seconds' => $this->queueConfiguration->jobTimeoutSeconds(),
                'retry_after_seconds' => $this->queueConfiguration->retryAfterSeconds(),
                'worker_command' => $this->queueConfiguration->workerCommand(),
            ],
        ];
    }

    /**
     * Expects the cases relation to be loaded.
     *
     * @return array<string, mixed>
     */
    public function dataset(BenchmarkDataset $dataset): array
    {
        $cases = $dataset->cases;
        $referenceCounts = [BenchmarkCase::REFERENCE_STATUS_UNVERIFIED => 0, BenchmarkCase::REFERENCE_STATUS_HUMAN_VERIFIED => 0];

        foreach ($cases as $case) {
            foreach ($case->references as $reference) {
                $status = $reference['status'];
                $referenceCounts[$status] = ($referenceCounts[$status] ?? 0) + 1;
            }
        }

        $referenceStatus = match (true) {
            $referenceCounts['unverified'] + $referenceCounts['human_verified'] === 0 => 'none',
            $referenceCounts['unverified'] === 0 => 'human_verified',
            $referenceCounts['human_verified'] === 0 => 'unverified',
            default => 'mixed',
        };

        return [
            'id' => $dataset->public_id,
            'name' => $dataset->name,
            'description' => $dataset->description,
            'version' => $dataset->version,
            'source_url' => $dataset->source_url,
            'license' => $dataset->license,
            'provenance' => $dataset->provenance,
            'case_count' => $cases->count(),
            'directions' => $cases->countBy(static fn (BenchmarkCase $case): string => $case->direction())->all(),
            'splits' => $cases->countBy('split')->all(),
            'domains' => $cases->pluck('domain')->unique()->sort()->values()->all(),
            'reference_status' => $referenceStatus,
            'reference_counts' => $referenceCounts,
            'changelog' => array_reverse($dataset->changelog),
            'created_at' => $dataset->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function case(BenchmarkCase $case): array
    {
        return [
            'id' => $case->public_id,
            'external_id' => $case->external_id,
            'direction' => $case->direction(),
            'source_language' => $case->source_language,
            'target_language' => $case->target_language,
            'formality' => $case->formality,
            'domain' => $case->domain,
            'split' => $case->split,
            'source_text' => $case->source_text,
            'instructions' => $case->instructions,
            'context' => $case->context,
            'code_context' => $case->code_context,
            'references' => $case->references,
            'metadata' => $case->metadata,
            'added_in_version' => $case->added_in_version,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function pipeline(BenchmarkPipeline $pipeline): array
    {
        return [
            'id' => $pipeline->public_id,
            'name' => $pipeline->name,
            'description' => $pipeline->description,
            'version' => $pipeline->version,
            'stages' => $pipeline->stages,
            'updated_at' => $pipeline->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    public function run(BenchmarkRun $run, array $summary): array
    {
        $judge = $run->judge_snapshot;

        return [
            'id' => $run->public_id,
            'status' => $run->status->value,
            'split' => $run->split,
            'direction' => $run->direction,
            'max_cases' => $run->max_cases,
            'case_count' => $run->case_count,
            'dataset' => [
                ...$run->dataset_snapshot,
                'still_exists' => $run->benchmark_dataset_id !== null,
            ],
            'pipeline' => $run->pipeline_snapshot,
            'judge' => [
                'provider' => $judge['provider'],
                'model' => $judge['model'],
                'input_price_per_million' => $judge['input_price_per_million'],
                'output_price_per_million' => $judge['output_price_per_million'],
                'rubric_version' => $judge['rubric_version'],
                'rubric_hash' => $judge['rubric_hash'],
            ],
            'dataset_version' => $run->dataset_version,
            'case_fingerprint' => $run->case_fingerprint,
            'judge_fingerprint' => $run->judge_fingerprint,
            'created_by' => $run->creator?->name,
            'created_at' => $run->created_at->toIso8601String(),
            'started_at' => $run->started_at?->toIso8601String(),
            'finished_at' => $run->finished_at?->toIso8601String(),
            'summary' => $summary,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function result(BenchmarkResult $result): array
    {
        $judgeOutput = $result->judge_output ?? [];

        return [
            'id' => $result->public_id,
            'position' => $result->position,
            'direction' => $result->direction,
            'status' => $result->status->value,
            'failure_stage' => $result->failure_stage,
            'error_message' => $result->error_message,
            'case' => $result->case_snapshot,
            'case_still_exists' => $result->benchmark_case_id !== null,
            'final_translation' => $result->final_translation,
            'stages' => $result->stage_outputs,
            'judge' => [
                'verdict' => $result->auto_verdict,
                'rationale' => $judgeOutput['rationale'] ?? null,
                'errors' => $result->auto_errors ?? [],
                'error' => $judgeOutput['error'] ?? null,
                'raw' => $judgeOutput['raw'] ?? null,
                'usage' => $judgeOutput['usage'] ?? null,
                'cost_unknown_reason' => $judgeOutput['cost_unknown_reason'] ?? null,
            ],
            'usage' => [
                'pipeline_prompt_tokens' => $result->pipeline_prompt_tokens,
                'pipeline_completion_tokens' => $result->pipeline_completion_tokens,
                'pipeline_cost' => $result->pipeline_cost === null ? null : (float) $result->pipeline_cost,
                'pipeline_latency_ms' => $result->pipeline_latency_ms,
                'judge_prompt_tokens' => $result->judge_prompt_tokens,
                'judge_completion_tokens' => $result->judge_completion_tokens,
                'judge_cost' => $result->judge_cost === null ? null : (float) $result->judge_cost,
                'judge_latency_ms' => $result->judge_latency_ms,
            ],
            'human_verdict' => $result->human_verdict,
            'human_reviews' => $result->human_reviews,
            'reviewed_at' => $result->reviewed_at?->toIso8601String(),
            'is_reviewed' => $result->isReviewed(),
            'effective_verdict' => $result->effectiveVerdict(),
        ];
    }
}
