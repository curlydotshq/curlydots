<?php

namespace App\Modules\Translations\Jobs;

use App\Models\Project;
use App\Modules\Projects\Services\LanguageTokenService;
use App\Modules\Translations\Services\Exports\TranslationExportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Exports a project's latest translations for a single language to the CDN bucket.
 *
 * Always runs on the `default` queue (never the isolated AI credentials worker queue),
 * because only the main application workers hold R2 bucket credentials. Coalesces
 * bursts per (project_id, language_code) with a fixed delay window and serializes
 * concurrent exports via WithoutOverlapping so an older run cannot overwrite a newer one.
 */
class ExportProjectLanguageToCdnJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 0;

    public int $maxExceptions = 3;

    public int $timeout = 120;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public int $uniqueFor = 300;

    public string $languageCode;

    public function __construct(
        public int $projectId,
        string $languageCode,
    ) {
        $this->languageCode = app(LanguageTokenService::class)->normalizeTokenOrLanguage($languageCode);
        $this->onQueue('default');
    }

    public static function schedule(int $projectId, string $languageCode): void
    {
        $debounceSeconds = max(0, (int) config('ai_translation.cdn_export.debounce_seconds', 10));

        // Defer the entire dispatch until commit so the unique lock is never acquired
        // inside an uncommitted transaction (avoiding lost exports on rollback or stale reads).
        DB::afterCommit(static function () use ($projectId, $languageCode, $debounceSeconds): void {
            $dispatch = self::dispatch($projectId, $languageCode);

            if ($debounceSeconds > 0) {
                $dispatch->delay(now()->addSeconds($debounceSeconds));
            }
        });
    }

    public function uniqueId(): string
    {
        return sprintf('%d:%s', $this->projectId, $this->languageCode);
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping(sprintf('cdn-export:%d:%s', $this->projectId, $this->languageCode)))
                ->releaseAfter(15)
                ->expireAfter($this->timeout + 30),
        ];
    }

    public function handle(TranslationExportService $exportService): void
    {
        $project = Project::query()->find($this->projectId);

        if ($project === null) {
            return;
        }

        try {
            $exportService->export($project, $this->languageCode);
        } catch (UnprocessableEntityHttpException) {
            // Project settings are incomplete or the language is no longer configured for export.
        }
    }
}
