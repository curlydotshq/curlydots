<?php

namespace App\Modules\Translations\Jobs;

use App\Models\Project;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Models\TranslationKey;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Scans all projects for translation keys older than 30 minutes
 * that are missing translations for configured languages, and
 * dispatches an AutotranslateProjectJob for each affected project.
 */
class DispatchMissingTranslationsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const KEY_AGE_THRESHOLD_MINUTES = 30;

    public function handle(ProjectSettingsService $projectSettingsService): void
    {
        $projectIds = TranslationKey::query()
            ->where('created_at', '<', now()->subMinutes(self::KEY_AGE_THRESHOLD_MINUTES))
            ->distinct()
            ->pluck('project_id');

        foreach ($projectIds as $projectId) {
            /** @var int $projectId */
            $project = Project::query()->find($projectId);

            if ($project === null) {
                continue;
            }

            try {
                $settings = $projectSettingsService->getForProject($project);
            } catch (UnprocessableEntityHttpException) {
                continue;
            }

            $targetLanguages = array_values(array_filter(
                $settings->translated_languages,
                static fn (string $language): bool => $language !== $settings->default_language,
            ));

            if ($targetLanguages === []) {
                continue;
            }

            dispatch(new AutotranslateProjectJob($projectId));
        }
    }
}
