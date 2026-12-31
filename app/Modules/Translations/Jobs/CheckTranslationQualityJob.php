<?php

namespace App\Modules\Translations\Jobs;

use App\Models\Project;
use App\Modules\AiCredentials\Services\KeyDeployment;
use App\Modules\Translations\Exceptions\RateLimitException;
use App\Modules\Translations\Exceptions\TranslationCheckPausedException;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Services\Qa\AiTranslationQaService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

/**
 * Runs the AI checks on some imported translations, or on AI translations that were just
 * stored. Holds few keys, because the judges need several seconds for each suspicion.
 */
class CheckTranslationQualityJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $maxExceptions = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public int $timeout = 300;

    /**
     * @param  list<int>  $translationKeyIds
     */
    public function __construct(
        public int $projectId,
        public string $sourceLanguage,
        public string $targetLanguage,
        public array $translationKeyIds,
        public bool $aiTranslations,
    ) {
        $this->onQueue(KeyDeployment::workerQueue());
    }

    /**
     * @param  iterable<TranslationKey>  $translationKeys
     */
    public static function dispatchFor(iterable $translationKeys, string $sourceLanguage, string $targetLanguage, bool $aiTranslations): void
    {
        foreach (collect($translationKeys)->groupBy('project_id') as $projectId => $projectKeys) {
            foreach ($projectKeys->pluck('id')->unique()->sort()->chunk(max(1, (int) config('ai_translation.qa.batch_size', 50))) as $keyIds) {
                self::dispatch((int) $projectId, $sourceLanguage, $targetLanguage, array_values($keyIds->all()), $aiTranslations)->afterCommit();
            }
        }
    }

    public function retryUntil(): Carbon
    {
        // Counts from dispatch: a large import waits for the workers, and a paused check for credit.
        return now()->addDay();
    }

    public function handle(AiTranslationQaService $aiQaService): void
    {
        $project = Project::query()->find($this->projectId);

        if ($project === null) {
            return;
        }

        try {
            $aiQaService->check($project, $this->sourceLanguage, $this->targetLanguage, $this->translationKeyIds, $this->aiTranslations, $this->job?->uuid());
        } catch (TranslationCheckPausedException $exception) {
            $this->release($exception->delaySeconds);
        } catch (RateLimitException $exception) {
            $this->release(max(60, (int) ($exception->retryAfterSeconds() ?? 60)));
        }
    }
}
