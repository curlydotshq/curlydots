<?php

namespace App\Modules\Translations\Jobs;

use App\Modules\Translations\Enums\AiTranslationBatchStatus;
use App\Modules\Translations\Models\AiTranslationBatch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Restarts polling for batches that nobody polled for a while, for example after a
 * poll job failed for good or a worker died while sending a batch. Every poll
 * touches its batch. A batch without a provider ID is polled too: the poll looks
 * up one that may have been created (unconfirmed) and gives up one that was never
 * sent, so its holds do not stay open.
 */
class ResumeStalledAiTranslationBatchesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(): void
    {
        $stalledBefore = now()->subSeconds(max(300, 5 * (int) config('ai_translation.batch.poll_interval_seconds', 60)));

        AiTranslationBatch::query()
            ->where(fn ($query) => $query
                ->whereIn('status', [AiTranslationBatchStatus::Submitted, AiTranslationBatchStatus::Unconfirmed, AiTranslationBatchStatus::AwaitingLateResults])
                ->orWhere('fallback_pending', true))
            ->where('updated_at', '<', $stalledBefore)
            ->pluck('id')
            ->each(static fn (int $batchId) => PollAiTranslationBatchJob::dispatch($batchId));
    }
}
