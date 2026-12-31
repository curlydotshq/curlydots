<?php

namespace App\Modules\Benchmarks\Services;

use App\Modules\Benchmarks\Enums\BenchmarkResultStatus;
use App\Modules\Benchmarks\Enums\BenchmarkVerdict;
use App\Modules\Benchmarks\Models\BenchmarkResult;
use App\Modules\Benchmarks\Models\BenchmarkRun;
use Illuminate\Support\Collection;

/**
 * Rates always use every case in the run as denominator. Failed, pending and
 * unjudged cases stay in the denominator and never count as accepted.
 *
 * @phpstan-type OutcomeBlock array{
 *     counts: array{acceptable: int, minor: int, major: int, critical: int, needs_context: int, unjudged: int},
 *     acceptable_rate: float|null,
 *     major_or_critical_rate: float|null
 * }
 */
class BenchmarkRunSummarizer
{
    /**
     * Columns needed to summarize a run without loading heavy JSON payloads.
     *
     * @var list<string>
     */
    public const SUMMARY_COLUMNS = [
        'id',
        'benchmark_run_id',
        'direction',
        'status',
        'failure_stage',
        'final_translation',
        'auto_verdict',
        'human_verdict',
        'pipeline_prompt_tokens',
        'pipeline_completion_tokens',
        'pipeline_cost',
        'pipeline_latency_ms',
        'judge_prompt_tokens',
        'judge_completion_tokens',
        'judge_cost',
        'judge_latency_ms',
    ];

    /**
     * @param  Collection<int, BenchmarkResult>  $results
     * @return array<string, mixed>
     */
    public function summarize(Collection $results): array
    {
        $statusCounts = [];
        foreach (BenchmarkResultStatus::cases() as $status) {
            $statusCounts[$status->value] = $results->filter(static fn (BenchmarkResult $result): bool => $result->status === $status)->count();
        }

        $byDirection = [];
        foreach ($results->groupBy('direction') as $direction => $directionResults) {
            $byDirection[(string) $direction] = [
                'total' => $directionResults->count(),
                'effective' => $this->outcomes($directionResults, effective: true),
            ];
        }
        ksort($byDirection);

        $failed = $results->filter(static fn (BenchmarkResult $result): bool => $result->status === BenchmarkResultStatus::Failed);

        return [
            'total' => $results->count(),
            'finished' => $results->filter(static fn (BenchmarkResult $result): bool => $result->status->isTerminal())->count(),
            'status_counts' => $statusCounts,
            'execution_failures' => $failed->where('failure_stage', BenchmarkResult::FAILURE_STAGE_EXECUTION)->count(),
            'judge_failures' => $failed->where('failure_stage', BenchmarkResult::FAILURE_STAGE_JUDGE)->count(),
            'reviewed' => $results->filter(static fn (BenchmarkResult $result): bool => $result->isReviewed())->count(),
            'auto' => $this->outcomes($results, effective: false),
            'effective' => $this->outcomes($results, effective: true),
            'by_direction' => $byDirection,
            'usage' => $this->usage($results),
        ];
    }

    /**
     * Runs are only comparable when they evaluated the same frozen case set with
     * the same judge and rubric. Incompatible runs must not be ranked.
     *
     * @param  Collection<int, BenchmarkRun>  $runs
     * @return array{compatible: bool, reasons: list<string>, warnings: list<string>}
     */
    public function compatibility(Collection $runs): array
    {
        $reasons = [];
        $warnings = [];

        if ($runs->pluck('case_fingerprint')->unique()->count() > 1) {
            $reasons[] = 'Runs evaluated different case sets (dataset, split, direction or case limit differ).';
        }

        if ($runs->pluck('dataset_version')->unique()->count() > 1) {
            $reasons[] = 'Runs used different dataset versions.';
        }

        if ($runs->pluck('judge_fingerprint')->unique()->count() > 1) {
            $reasons[] = 'Runs used a different judge model or rubric.';
        }

        foreach ($runs as $run) {
            if ($run->status->isActive()) {
                $warnings[] = sprintf('Run %s is still in progress; its numbers are provisional.', $run->public_id);
            }
        }

        return [
            'compatible' => $reasons === [],
            'reasons' => $reasons,
            'warnings' => $warnings,
        ];
    }

    /**
     * @param  Collection<int, BenchmarkResult>  $results
     * @return OutcomeBlock
     */
    private function outcomes(Collection $results, bool $effective): array
    {
        $counts = [
            BenchmarkVerdict::Acceptable->value => 0,
            BenchmarkVerdict::Minor->value => 0,
            BenchmarkVerdict::Major->value => 0,
            BenchmarkVerdict::Critical->value => 0,
            BenchmarkVerdict::NeedsContext->value => 0,
            'unjudged' => 0,
        ];

        foreach ($results as $result) {
            $verdict = $effective
                ? $result->effectiveVerdict()
                : ($result->status === BenchmarkResultStatus::Completed ? $result->auto_verdict : null);

            if ($verdict === null || ! array_key_exists($verdict, $counts)) {
                $counts['unjudged']++;

                continue;
            }

            $counts[$verdict]++;
        }

        $total = $results->count();

        return [
            'counts' => $counts,
            'acceptable_rate' => $total === 0 ? null : round($counts['acceptable'] / $total, 4),
            'major_or_critical_rate' => $total === 0 ? null : round(($counts['major'] + $counts['critical']) / $total, 4),
        ];
    }

    /**
     * @param  Collection<int, BenchmarkResult>  $results
     * @return array<string, int|float|null>
     */
    private function usage(Collection $results): array
    {
        $pipelineCalled = $results->filter(static fn (BenchmarkResult $result): bool => $result->pipeline_latency_ms !== null);
        $judgeCalled = $results->filter(static fn (BenchmarkResult $result): bool => $result->judge_latency_ms !== null);

        return [
            'pipeline_prompt_tokens' => (int) $results->sum('pipeline_prompt_tokens'),
            'pipeline_completion_tokens' => (int) $results->sum('pipeline_completion_tokens'),
            'judge_prompt_tokens' => (int) $results->sum('judge_prompt_tokens'),
            'judge_completion_tokens' => (int) $results->sum('judge_completion_tokens'),
            'pipeline_cost' => $this->knownCostSum($pipelineCalled, 'pipeline_cost'),
            'judge_cost' => $this->knownCostSum($judgeCalled, 'judge_cost'),
            'avg_pipeline_latency_ms' => $pipelineCalled->isEmpty() ? null : (int) round((float) $pipelineCalled->avg('pipeline_latency_ms')),
            'avg_judge_latency_ms' => $judgeCalled->isEmpty() ? null : (int) round((float) $judgeCalled->avg('judge_latency_ms')),
        ];
    }

    /**
     * Returns null (unknown) as soon as any billed call lacks a cost, never a misleading partial sum.
     *
     * @param  Collection<int, BenchmarkResult>  $results
     */
    private function knownCostSum(Collection $results, string $column): ?float
    {
        if ($results->isEmpty() || $results->contains(static fn (BenchmarkResult $result): bool => $result->getAttribute($column) === null)) {
            return null;
        }

        return round((float) $results->sum(static fn (BenchmarkResult $result): float => (float) $result->getAttribute($column)), 6);
    }
}
