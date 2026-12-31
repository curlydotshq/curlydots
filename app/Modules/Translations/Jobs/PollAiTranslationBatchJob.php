<?php

namespace App\Modules\Translations\Jobs;

use App\Modules\AiCredentials\Services\KeyDeployment;
use App\Modules\Translations\Models\AiTranslationBatch;
use App\Modules\Translations\Services\AiBatch\AiTranslationBatchService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Checks one provider batch and dispatches itself again until the batch is finished.
 * ResumeStalledAiTranslationBatchesJob restarts the chain if a worker loses it.
 */
class PollAiTranslationBatchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 300;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(public int $batchId)
    {
        $this->onQueue(KeyDeployment::workerQueue());
    }

    public function handle(AiTranslationBatchService $aiTranslationBatchService): void
    {
        $batch = AiTranslationBatch::query()->find($this->batchId);

        if ($batch === null) {
            return;
        }

        $nextPollSeconds = $aiTranslationBatchService->poll($batch);

        if ($nextPollSeconds !== null) {
            self::dispatch($this->batchId)->delay(now()->addSeconds($nextPollSeconds));
        }
    }
}
