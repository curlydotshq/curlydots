<?php

namespace App\Modules\Translations\Jobs;

use App\Modules\AiCredentials\Services\KeyDeployment;
use App\Modules\Translations\Services\Qa\TranslationRepairService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

/**
 * Works through the waiting corrections, one request each. At most
 * ai_translation.repair.max_concurrent of these jobs work at a time; another one ends at
 * once, because a working job looks for new corrections after it gave up its slot. Each
 * one queues a later one, for corrections whose worker died; the schedule starts one too.
 */
class RepairTranslationsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Leaves room for a request that starts just before the limit. */
    private const MAX_DURATION_SECONDS = 120;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct()
    {
        $this->onQueue(KeyDeployment::workerQueue());
    }

    public function handle(TranslationRepairService $repairs): void
    {
        $slot = $this->acquireSlot();

        if ($slot === null) {
            return;
        }

        if ($repairs->hasAny()) {
            self::dispatch()->delay(self::MAX_DURATION_SECONDS + TranslationRepairService::LOST_AFTER_SECONDS + 30);
        }

        $startedAt = hrtime(true);

        try {
            do {
                $hasProcessed = $repairs->processNext();
            } while ($hasProcessed && (hrtime(true) - $startedAt) / 1_000_000_000 < self::MAX_DURATION_SECONDS);
        } finally {
            $slot->release();
        }

        if ($repairs->hasWaiting()) {
            self::dispatch();
        }
    }

    private function acquireSlot(): ?Lock
    {
        for ($number = 1; $number <= TranslationRepairService::maxConcurrent(); $number++) {
            $slot = Cache::lock("translation-repair-slot:{$number}", TranslationRepairService::LOST_AFTER_SECONDS);

            if ($slot->get()) {
                return $slot;
            }
        }

        return null;
    }
}
