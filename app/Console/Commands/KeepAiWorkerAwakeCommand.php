<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\AiCredentials\Services\AiWorkerWake;
use App\Modules\AiCredentials\Services\KeyDeployment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class KeepAiWorkerAwakeCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'ai-worker:keep-awake
        {--interval= : Seconds between checks (defaults to AI_WORKER_KEEP_AWAKE_INTERVAL_SECONDS)}
        {--retry= : Seconds before retrying after a failed check or ping (defaults to AI_WORKER_KEEP_AWAKE_RETRY_SECONDS)}
        {--lookahead= : Seconds ahead to treat delayed jobs as due (defaults to AI_WORKER_KEEP_AWAKE_LOOKAHEAD_SECONDS)}
        {--once : Run a single check and exit}';

    /**
     * @var string
     */
    protected $description = 'Keep a hibernating ai-worker environment awake while jobs are active or due on its queue';

    private bool $shouldStop = false;

    public function handle(AiWorkerWake $wake): int
    {
        $queue = KeyDeployment::workerQueue();
        if ($queue === null) {
            $this->error('AI_CREDENTIALS_WORKER_QUEUE is not configured.');

            return self::FAILURE;
        }

        if (! $wake->isConfigured()) {
            $this->error('AI_WORKER_WAKE_URL and AI_WORKER_WAKE_SECRET (32+ chars) must be configured.');

            return self::FAILURE;
        }

        $interval = $this->option('interval') !== null
            ? max(1, (int) $this->option('interval'))
            : max(1, (int) config('ai_credentials.worker.keep_awake_interval_seconds', 90));

        $retry = $this->option('retry') !== null
            ? max(1, (int) $this->option('retry'))
            : max(1, (int) config('ai_credentials.worker.keep_awake_retry_seconds', 15));

        $lookahead = $this->option('lookahead') !== null
            ? max(0, (int) $this->option('lookahead'))
            : max(0, (int) config('ai_credentials.worker.keep_awake_lookahead_seconds', 90));

        if ((bool) $this->option('once')) {
            return $this->checkAndPing($wake, $lookahead) ? self::SUCCESS : self::FAILURE;
        }

        $this->registerSignalHandlers();

        while (! $this->shouldStop) {
            $ok = $this->checkAndPing($wake, $lookahead);

            $this->sleepInterruptibly($ok ? $interval : min($interval, $retry));
        }

        return self::SUCCESS;
    }

    private function checkAndPing(AiWorkerWake $wake, int $lookahead): bool
    {
        try {
            if (! $wake->hasActiveOrDueWork($lookahead)) {
                return true;
            }

            return $wake->wake(force: true);
        } catch (Throwable $exception) {
            Log::warning('KeepAiWorkerAwakeCommand: queue check failed.', [
                'error' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    private function registerSignalHandlers(): void
    {
        if (! function_exists('pcntl_async_signals') || ! function_exists('pcntl_signal')) {
            return;
        }

        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, fn () => $this->shouldStop = true);
        pcntl_signal(SIGINT, fn () => $this->shouldStop = true);
    }

    private function sleepInterruptibly(int $seconds): void
    {
        for ($i = 0; $i < $seconds && ! $this->shouldStop; $i++) {
            sleep(1);
        }
    }
}
