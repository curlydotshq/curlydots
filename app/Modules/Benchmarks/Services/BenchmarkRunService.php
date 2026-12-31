<?php

namespace App\Modules\Benchmarks\Services;

use App\Models\Team;
use App\Models\User;
use App\Modules\Benchmarks\Enums\BenchmarkResultStatus;
use App\Modules\Benchmarks\Enums\BenchmarkRunStatus;
use App\Modules\Benchmarks\Jobs\RunBenchmarkCaseJob;
use App\Modules\Benchmarks\Models\BenchmarkCase;
use App\Modules\Benchmarks\Models\BenchmarkDataset;
use App\Modules\Benchmarks\Models\BenchmarkPipeline;
use App\Modules\Benchmarks\Models\BenchmarkResult;
use App\Modules\Benchmarks\Models\BenchmarkRun;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BenchmarkRunService
{
    public function __construct(
        private readonly BenchmarkPromptBuilder $prompts,
        private readonly BenchmarkQueueConfiguration $queueConfiguration,
    ) {}

    /**
     * @param  array{split: string, direction: string, max_cases: int, judge_provider: string, judge_model: string, judge_input_price_per_million?: float|int|string|null, judge_output_price_per_million?: float|int|string|null}  $options
     */
    public function create(Team $team, User $user, BenchmarkDataset $dataset, BenchmarkPipeline $pipeline, array $options): BenchmarkRun
    {
        $unsupportedQueueReason = $this->queueConfiguration->unsupportedReason();

        if ($unsupportedQueueReason !== null) {
            throw ValidationException::withMessages(['queue' => $unsupportedQueueReason]);
        }

        return DB::transaction(function () use ($team, $user, $dataset, $pipeline, $options): BenchmarkRun {
            $dataset = BenchmarkDataset::query()->whereKey($dataset->id)->lockForUpdate()->firstOrFail();

            $cases = $dataset->cases()
                ->where('split', $options['split'])
                ->when($options['direction'] !== 'all', function ($query) use ($options): void {
                    [$sourceLanguage, $targetLanguage] = explode('-', $options['direction']);
                    $query->where('source_language', $sourceLanguage)->where('target_language', $targetLanguage);
                })
                ->orderBy('id')
                ->limit($options['max_cases'])
                ->get();

            if ($cases->isEmpty()) {
                throw ValidationException::withMessages([
                    'dataset_id' => 'No cases in this dataset match the selected split and direction.',
                ]);
            }

            $judgeSnapshot = [
                'provider' => $options['judge_provider'],
                'model' => $options['judge_model'],
                'input_price_per_million' => $this->nullableFloat($options['judge_input_price_per_million'] ?? null),
                'output_price_per_million' => $this->nullableFloat($options['judge_output_price_per_million'] ?? null),
                ...$this->prompts->judgeRubricSnapshot(),
            ];

            $caseSnapshots = array_values($cases->map(fn (BenchmarkCase $case): array => $this->caseSnapshot($case))->all());

            $run = BenchmarkRun::create([
                'team_id' => $team->id,
                'benchmark_dataset_id' => $dataset->id,
                'benchmark_pipeline_id' => $pipeline->id,
                'created_by_user_id' => $user->id,
                'status' => BenchmarkRunStatus::Pending,
                'split' => $options['split'],
                'direction' => $options['direction'],
                'max_cases' => $options['max_cases'],
                'case_count' => $cases->count(),
                'dataset_version' => $dataset->version,
                'case_fingerprint' => $this->caseFingerprint($dataset, $caseSnapshots),
                'judge_fingerprint' => hash('sha256', json_encode([
                    $judgeSnapshot['provider'],
                    $judgeSnapshot['model'],
                    $judgeSnapshot['rubric_version'],
                    $judgeSnapshot['rubric_hash'],
                ], JSON_THROW_ON_ERROR)),
                'dataset_snapshot' => [
                    'id' => $dataset->public_id,
                    'name' => $dataset->name,
                    'version' => $dataset->version,
                    'source_url' => $dataset->source_url,
                    'license' => $dataset->license,
                    'provenance' => $dataset->provenance,
                ],
                'pipeline_snapshot' => [
                    'id' => $pipeline->public_id,
                    'name' => $pipeline->name,
                    'version' => $pipeline->version,
                    'stages' => $pipeline->stages,
                    'system_prompts' => $this->prompts->stageSystemPrompts(),
                ],
                'judge_snapshot' => $judgeSnapshot,
            ]);

            foreach ($cases->values() as $position => $case) {
                $result = $run->results()->create([
                    'benchmark_case_id' => $case->id,
                    'position' => $position + 1,
                    'direction' => $case->direction(),
                    'case_snapshot' => $caseSnapshots[$position],
                    'status' => BenchmarkResultStatus::Pending,
                    'stage_outputs' => [],
                    'human_reviews' => [],
                ]);

                RunBenchmarkCaseJob::dispatch($result->id)->afterCommit();
            }

            return $run;
        });
    }

    /**
     * Atomically moves a pending result to processing. Returns null when another
     * worker already claimed it or the run is no longer active, which prevents
     * duplicate provider spend on redelivered jobs.
     */
    public function claim(int $resultId): ?BenchmarkResult
    {
        $claimed = BenchmarkResult::query()
            ->whereKey($resultId)
            ->where('status', BenchmarkResultStatus::Pending->value)
            ->whereHas('run', function ($query): void {
                $query->whereIn('status', [BenchmarkRunStatus::Pending->value, BenchmarkRunStatus::Running->value]);
            })
            ->increment('attempts', 1, [
                'status' => BenchmarkResultStatus::Processing->value,
                'claimed_at' => now(),
            ]);

        if ($claimed === 0) {
            return null;
        }

        $result = BenchmarkResult::query()->with('run')->findOrFail($resultId);

        BenchmarkRun::query()
            ->whereKey($result->benchmark_run_id)
            ->where('status', BenchmarkRunStatus::Pending->value)
            ->update(['status' => BenchmarkRunStatus::Running->value, 'started_at' => now()]);

        return $result;
    }

    public function refreshStatus(int $runId): void
    {
        $hasOpenResults = BenchmarkResult::query()
            ->where('benchmark_run_id', $runId)
            ->whereIn('status', [BenchmarkResultStatus::Pending->value, BenchmarkResultStatus::Processing->value])
            ->exists();

        if ($hasOpenResults) {
            return;
        }

        BenchmarkRun::query()
            ->whereKey($runId)
            ->whereIn('status', [BenchmarkRunStatus::Pending->value, BenchmarkRunStatus::Running->value])
            ->update(['status' => BenchmarkRunStatus::Completed->value, 'finished_at' => now()]);
    }

    /**
     * Terminal failure path for crashed or timed-out workers. Completed results are never
     * touched, but the parent run is always reconciled: the worker may have stopped after
     * saving the last result and before updating the run.
     */
    public function markCrashed(int $resultId, string $message): void
    {
        $result = BenchmarkResult::query()->find($resultId);

        if ($result === null) {
            return;
        }

        if (! $result->status->isTerminal()) {
            $result->status = BenchmarkResultStatus::Failed;
            $result->failure_stage = $result->final_translation === null
                ? BenchmarkResult::FAILURE_STAGE_EXECUTION
                : BenchmarkResult::FAILURE_STAGE_JUDGE;
            $result->error_message = Str::limit('Worker failed: '.$message, 1000);
            $result->save();
        }

        $this->refreshStatus($result->benchmark_run_id);
    }

    public function failStaleResults(BenchmarkRun $run): void
    {
        $this->recoverRuns(new Collection([$run]));
    }

    /**
     * Recovers runs without a worker callback, using a constant number of queries for
     * any number of runs: results stuck in processing beyond the job timeout belong to
     * a dead worker and are failed (also for cancelled runs, which keep their status),
     * and active runs without open results are completed. Only the status attributes of
     * the given models are updated; their relations are not reloaded.
     *
     * @param  Collection<int, BenchmarkRun>  $runs
     */
    public function recoverRuns(Collection $runs): void
    {
        if ($runs->isEmpty()) {
            return;
        }

        $timeoutSeconds = (int) config('benchmarks.job_timeout_seconds', 280);
        $message = Str::limit("Worker failed: no result within {$timeoutSeconds} seconds.", 1000);

        foreach ([BenchmarkResult::FAILURE_STAGE_EXECUTION, BenchmarkResult::FAILURE_STAGE_JUDGE] as $failureStage) {
            BenchmarkResult::query()
                ->whereIn('benchmark_run_id', $runs->modelKeys())
                ->where('status', BenchmarkResultStatus::Processing->value)
                ->where('claimed_at', '<', now()->subSeconds($timeoutSeconds + 60))
                ->when(
                    $failureStage === BenchmarkResult::FAILURE_STAGE_EXECUTION,
                    fn ($query) => $query->whereNull('final_translation'),
                    fn ($query) => $query->whereNotNull('final_translation'),
                )
                ->update([
                    'status' => BenchmarkResultStatus::Failed->value,
                    'failure_stage' => $failureStage,
                    'error_message' => $message,
                ]);
        }

        $activeRuns = $runs->filter(static fn (BenchmarkRun $run): bool => $run->status->isActive());

        if ($activeRuns->isEmpty()) {
            return;
        }

        $runIdsWithOpenResults = BenchmarkResult::query()
            ->whereIn('benchmark_run_id', $activeRuns->modelKeys())
            ->whereIn('status', [BenchmarkResultStatus::Pending->value, BenchmarkResultStatus::Processing->value])
            ->distinct()
            ->pluck('benchmark_run_id')
            ->map(static fn (mixed $runId): int => (int) $runId)
            ->all();

        $finishedRuns = $activeRuns->reject(static fn (BenchmarkRun $run): bool => in_array($run->id, $runIdsWithOpenResults, true));

        if ($finishedRuns->isEmpty()) {
            return;
        }

        $finishedAt = now();

        BenchmarkRun::query()
            ->whereKey($finishedRuns->modelKeys())
            ->whereIn('status', [BenchmarkRunStatus::Pending->value, BenchmarkRunStatus::Running->value])
            ->update(['status' => BenchmarkRunStatus::Completed->value, 'finished_at' => $finishedAt]);

        foreach ($finishedRuns as $run) {
            $run->forceFill(['status' => BenchmarkRunStatus::Completed, 'finished_at' => $finishedAt])->syncOriginal();
        }
    }

    public function cancel(BenchmarkRun $run): void
    {
        if (! $run->status->isActive()) {
            return;
        }

        DB::transaction(function () use ($run): void {
            $run->results()
                ->where('status', BenchmarkResultStatus::Pending->value)
                ->update(['status' => BenchmarkResultStatus::Cancelled->value]);

            $run->status = BenchmarkRunStatus::Cancelled;
            $run->finished_at = now();
            $run->save();
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function caseSnapshot(BenchmarkCase $case): array
    {
        return [
            'case_id' => $case->public_id,
            'external_id' => $case->external_id,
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
        ];
    }

    /**
     * Covers every input that reaches a model or the judge, so runs only match when
     * they evaluated exactly the same frozen cases and references.
     *
     * @param  list<array<string, mixed>>  $caseSnapshots
     */
    private function caseFingerprint(BenchmarkDataset $dataset, array $caseSnapshots): string
    {
        $entries = array_map(static fn (array $snapshot): array => [
            'external_id' => $snapshot['external_id'],
            'source_language' => $snapshot['source_language'],
            'target_language' => $snapshot['target_language'],
            'formality' => $snapshot['formality'],
            'domain' => $snapshot['domain'],
            'split' => $snapshot['split'],
            'source_text' => $snapshot['source_text'],
            'instructions' => $snapshot['instructions'],
            'context' => $snapshot['context'],
            'code_context' => $snapshot['code_context'],
            'references' => array_column((array) $snapshot['references'], 'text'),
        ], $caseSnapshots);

        usort($entries, static fn (array $first, array $second): int => strcmp((string) $first['external_id'], (string) $second['external_id']));

        return hash('sha256', json_encode([$dataset->public_id, $dataset->version, $entries], JSON_THROW_ON_ERROR));
    }

    private function nullableFloat(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}
