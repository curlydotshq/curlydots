<?php

namespace App\Modules\Benchmarks\Jobs;

use App\Modules\Benchmarks\Enums\BenchmarkResultStatus;
use App\Modules\Benchmarks\Models\BenchmarkResult;
use App\Modules\Benchmarks\Services\BenchmarkCaseExecutor;
use App\Modules\Benchmarks\Services\BenchmarkQueueConfiguration;
use App\Modules\Benchmarks\Services\BenchmarkRunService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\TimeoutExceededException;
use Throwable;

/**
 * Runs the pipeline and judge for a single benchmark result. A single attempt is
 * allowed so provider calls are never silently repeated; failures are terminal.
 */
class RunBenchmarkCaseJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout;

    public bool $failOnTimeout = true;

    public function __construct(public int $benchmarkResultId)
    {
        $queueConfiguration = app(BenchmarkQueueConfiguration::class);

        $this->timeout = $queueConfiguration->jobTimeoutSeconds();
        $this->onConnection($queueConfiguration->connectionName());
        $this->onQueue($queueConfiguration->queueName());
    }

    public function handle(BenchmarkRunService $runService, BenchmarkCaseExecutor $executor): void
    {
        $result = $runService->claim($this->benchmarkResultId);

        if ($result === null) {
            return;
        }

        try {
            $executor->execute($result);
        } finally {
            $runService->refreshStatus($result->benchmark_run_id);
        }
    }

    /**
     * A redelivered copy (MaxAttemptsExceeded) of a result that is still processing may
     * belong to a worker that is still running; those are left to failStaleResults().
     */
    public function failed(?Throwable $exception): void
    {
        $isStillProcessing = BenchmarkResult::query()
            ->whereKey($this->benchmarkResultId)
            ->where('status', BenchmarkResultStatus::Processing->value)
            ->exists();

        $isRedelivery = $exception instanceof MaxAttemptsExceededException
            && ! $exception instanceof TimeoutExceededException;

        if ($isRedelivery && $isStillProcessing) {
            return;
        }

        app(BenchmarkRunService::class)->markCrashed(
            $this->benchmarkResultId,
            $exception?->getMessage() ?? 'unknown error',
        );
    }
}
