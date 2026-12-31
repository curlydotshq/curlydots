<?php

namespace App\Modules\Translations\Jobs;

use App\Modules\Translations\Services\Qa\TranslationQaDigest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Queues one job for everybody who may be due a digest of new translation errors.
 */
class SendTranslationQaDigestsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(TranslationQaDigest $digest): void
    {
        foreach ($digest->recipientIds() as $userId) {
            SendTranslationQaDigestJob::dispatch($userId);
        }
    }
}
