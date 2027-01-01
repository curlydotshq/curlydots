<?php

namespace App\Modules\Translations\Jobs;

use App\Models\Project;
use App\Modules\AiCredentials\Services\KeyDeployment;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use App\Modules\Translations\Services\TermExtractionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Finish a cold catalog without holding up translation or requesting paid terms. */
final class WarmQuillTermsJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 20;

    public int $timeout = 90;

    public int $uniqueFor = 3600;

    public function __construct(public int $projectId, public string $language)
    {
        $this->onQueue(KeyDeployment::workerQueue());
    }

    public function uniqueId(): string
    {
        return $this->projectId.':'.$this->language;
    }

    public function handle(TranslationValueRepository $values, TermExtractionService $terms): void
    {
        $project = Project::query()->find($this->projectId);
        if ($project === null) {
            return;
        }

        $texts = $values->getLatestTranslationsForProjectLanguage($project, $this->language)
            ->map(static fn (object $value): string => (string) $value->translation_value)->all();
        $more = false;
        $terms->extractMeaningful($project, $texts, $this->language, more: $more);
        if ($more && $this->attempts() < $this->tries) {
            $this->release(30);
        }
    }
}
