<?php

namespace App\Modules\Translations\Jobs;

use App\Models\Project;
use App\Modules\AiCredentials\Services\KeyDeployment;
use App\Modules\Translations\Exceptions\QuillBusyException;
use App\Modules\Translations\Services\TranslationGlossaryService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

/**
 * Runs after an initial catalog import: first generates a project glossary from the
 * imported source/target pairs, dispatches missing-key auto-translation so it benefits
 * from that glossary, and queues the AI quality checks of the imported translations.
 */
class RunInitialImportAnalysisJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Mostly tries that found Quill busy. The jobs table counts no further than 255. */
    public int $tries = 200;

    public int $maxExceptions = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 300];

    public int $timeout = 300;

    public int $uniqueFor = 3600;

    /**
     * @param  list<int>|null  $translationKeyIds
     */
    public function __construct(
        public int $projectId,
        public string $sourceLanguage,
        public string $targetLanguage,
        public ?array $translationKeyIds = null,
        public bool $triggerAutotranslate = false,
    ) {
        $this->onQueue(KeyDeployment::workerQueue());
    }

    public function retryUntil(): Carbon
    {
        return now()->addDay();
    }

    public function uniqueId(): string
    {
        $keysHash = $this->translationKeyIds === null ? 'all' : sha1(implode(',', $this->translationKeyIds));

        return "{$this->projectId}:{$this->sourceLanguage}:{$this->targetLanguage}:{$keysHash}";
    }

    public function handle(
        TranslationGlossaryService $glossaryService,
    ): void {
        $project = Project::query()->find($this->projectId);

        if ($project === null) {
            return;
        }

        $more = false;
        $retryDelay = 1;
        try {
            $glossaryService->prepareFromExisting($project, $this->sourceLanguage, $this->targetLanguage, $more);
        } catch (QuillBusyException) {
            $more = true;
            // At most 60 seconds: ai-worker:keep-awake keeps the server awake for jobs due in 90.
            $retryDelay = min(60, 15 * $this->attempts());
        }
        // The sync connection drops released jobs, and the checks below with them.
        if ($more && $this->attempts() < $this->tries && $this->job?->getConnectionName() !== 'sync') {
            $this->release($retryDelay);

            return;
        }

        if ($this->triggerAutotranslate) {
            AutotranslateProjectJob::dispatch($project->id, includeRecentKeys: true);
        }

        CheckTranslationQualityJob::dispatchFor(
            $project->translationKeys()
                ->when($this->translationKeyIds !== null, fn ($query) => $query->whereIn('id', $this->translationKeyIds))
                ->get(['id', 'project_id']),
            $this->sourceLanguage,
            $this->targetLanguage,
            aiTranslations: false,
        );
    }
}
