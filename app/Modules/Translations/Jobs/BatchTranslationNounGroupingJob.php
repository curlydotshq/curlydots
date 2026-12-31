<?php

namespace App\Modules\Translations\Jobs;

use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Services\TranslationBatchingService;
use App\Modules\Translations\Services\TranslationDispatchLockService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use InvalidArgumentException;

/**
 * Groups translation keys by shared nouns in the default language and dispatches batch translation jobs.
 */
class BatchTranslationNounGroupingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * @param  list<int>  $translationKeyIds
     */
    public function __construct(
        public array $translationKeyIds,
        public string $targetLanguage,
        public string $defaultLanguage,
    ) {}

    public function handle(
        TranslationBatchingService $translationBatchingService,
        ?TranslationDispatchLockService $translationDispatchLockService = null,
    ): void {
        if (trim($this->targetLanguage) === '') {
            throw new InvalidArgumentException('Target language is required for noun grouping.');
        }

        if (trim($this->defaultLanguage) === '') {
            throw new InvalidArgumentException('Default language is required for noun grouping.');
        }

        $translationKeyIds = array_values(array_unique($this->translationKeyIds));

        if ($translationKeyIds === []) {
            return;
        }

        $translationKeys = TranslationKey::query()
            ->whereIn('id', $translationKeyIds)
            ->get()
            ->keyBy('id');

        $existingKeys = collect();
        foreach ($translationKeyIds as $translationKeyId) {
            $translationKey = $translationKeys->get($translationKeyId);

            if ($translationKey === null) {
                continue;
            }

            $existingKeys->push($translationKey);
        }

        if ($existingKeys->isEmpty()) {
            return;
        }

        $groupingResult = $translationBatchingService->groupTranslationKeys(
            $existingKeys,
            $this->defaultLanguage,
        );

        if ($groupingResult['batches'] === []) {
            return;
        }

        foreach ($groupingResult['batches'] as $batch) {
            if ($batch === []) {
                continue;
            }

            if ($translationDispatchLockService !== null) {
                $batch = $translationDispatchLockService->reserveMany($batch, $this->targetLanguage);
                if ($batch === []) {
                    continue;
                }
            }

            $job = new BatchTranslateTranslationKeysJob(
                $batch,
                $this->targetLanguage,
                $this->defaultLanguage,
            );
            $job->dispatchTracked(BatchTranslateTranslationKeysJob::projectIdsFor($translationKeys->only($batch)));
        }
    }
}
