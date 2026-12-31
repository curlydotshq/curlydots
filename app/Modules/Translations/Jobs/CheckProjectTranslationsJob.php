<?php

namespace App\Modules\Translations\Jobs;

use App\Models\Project;
use App\Modules\Translations\Services\Qa\TranslationQaService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Checks the translations of a project that were not compared with the current source text
 * yet, a part per run, so a large catalog does not keep a worker from other work.
 */
class CheckProjectTranslationsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const CHUNK_SIZE = 250;

    private const MAX_CHUNKS = 20;

    public int $uniqueFor = 3600;

    public function __construct(public int $projectId) {}

    public function uniqueId(): string
    {
        return (string) $this->projectId;
    }

    public function handle(TranslationQaService $qa): void
    {
        $project = Project::query()->find($this->projectId);

        if ($project === null) {
            return;
        }

        for ($chunk = 0; $chunk < self::MAX_CHUNKS; $chunk++) {
            if (! $qa->checkOutdated($project, self::CHUNK_SIZE)) {
                return;
            }
        }

        self::dispatch($this->projectId);
    }
}
