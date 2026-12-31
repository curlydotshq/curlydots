<?php

namespace App\Modules\Translations\Jobs;

use App\Models\Project;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Enums\TranslationQuestionStatus;
use App\Modules\Translations\Models\TranslationQuestion;
use App\Modules\Translations\Models\TranslationQuestionRun;
use App\Modules\Translations\Services\TranslationQuestionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Finds projects with new questions whose translation run is over, so that one
 * request compares all questions of the run. Questions still ungrouped after a week
 * lost their relevance before anyone could see them and are left alone.
 */
class DispatchTranslationQuestionGroupingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const MAX_AGE_DAYS = 7;

    public function handle(ProjectSettingsService $projectSettingsService, TranslationQuestionService $translationQuestionService): void
    {
        $projects = Project::query()->whereIn('id', TranslationQuestion::query()
            ->select('project_id')
            ->where('status', TranslationQuestionStatus::Open)
            ->whereNull('grouped_at')
            ->where('created_at', '>=', now()->subDays(self::MAX_AGE_DAYS))
            ->whereHas('keys', $translationQuestionService->whereUnsure(...)))->lazyById();

        foreach ($projects as $project) {
            try {
                $settings = $projectSettingsService->getForProject($project);
            } catch (UnprocessableEntityHttpException) {
                continue;
            }

            if ($translationQuestionService->readyToGroup($project->id, $settings)) {
                GroupTranslationQuestionsJob::dispatch($project->id);
            }
        }

        // A run whose job got lost still holds credit and hides its questions.
        TranslationQuestionRun::query()->where('updated_at', '<', now()->subHour())->pluck('project_id')
            ->each(static fn (int $projectId) => GroupTranslationQuestionsJob::dispatch($projectId));
    }
}
