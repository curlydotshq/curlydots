<?php

namespace App\Modules\Translations\Jobs;

use App\Models\Project;
use App\Modules\Projects\Services\ProjectLifecycleLock;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Enums\GithubPullRequestStatus;
use App\Modules\Translations\Enums\TranslationSyncPullRequestStatus;
use App\Modules\Translations\Enums\TranslationSyncRunStatus;
use App\Modules\Translations\Models\TranslationSyncRun;
use App\Modules\Translations\Services\TranslationPullRequestService;
use App\Modules\Translations\Services\TranslationSyncRunService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class CreateAutomaticTranslationPullRequestJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 300;

    public function __construct(
        public int $translationSyncRunId,
    ) {}

    public function handle(
        TranslationPullRequestService $translationPullRequestService,
        ProjectSettingsService $projectSettingsService,
        TranslationSyncRunService $translationSyncRunService,
    ): void {
        $run = TranslationSyncRun::query()
            ->with('project.team')
            ->find($this->translationSyncRunId);

        if (
            $run === null
            || $run->status !== TranslationSyncRunStatus::Completed->value
        ) {
            return;
        }

        $project = $run->project;
        $accessToken = $projectSettingsService->getGithubAccessTokenForProject($project);
        if ($accessToken === null) {
            $translationSyncRunService->markRunFailed(
                $run->id,
                'Project settings are missing github_access_token.',
                TranslationSyncRunStatus::Completed,
                TranslationSyncPullRequestStatus::Failed,
            );

            return;
        }

        try {
            $result = app(ProjectLifecycleLock::class)->withLock($project->public_id, function () use ($translationPullRequestService, $project, $run, $accessToken): ?array {
                if (
                    ! Project::query()->whereKey($project->id)->exists()
                    || ! TranslationSyncRun::query()->whereKey($run->id)->exists()
                ) {
                    return null;
                }

                return $translationPullRequestService->createForProject(
                    project: $project,
                    team: $project->team,
                    repository: $run->github_repository,
                    baseBranch: $run->github_base_branch,
                    accessToken: $accessToken,
                    transformerCode: (string) $run->pr_output_transformer,
                );
            });
        } catch (Throwable $exception) {
            $translationSyncRunService->markRunFailed(
                $run->id,
                $exception->getMessage(),
                TranslationSyncRunStatus::Completed,
                TranslationSyncPullRequestStatus::Failed,
            );

            return;
        }

        if ($result === null) {
            return;
        }

        $pullRequestStatus = $result['status'] === GithubPullRequestStatus::Created->value
            ? TranslationSyncPullRequestStatus::Created
            : TranslationSyncPullRequestStatus::Noop;

        $translationSyncRunService->recordPullRequestOutcome(
            $run->id,
            $pullRequestStatus,
            $result['pr_url'],
        );
    }

    public function failed(?Throwable $exception): void
    {
        app(TranslationSyncRunService::class)->markRunFailed(
            $this->translationSyncRunId,
            $exception?->getMessage() ?? 'Automatic pull request creation failed.',
            TranslationSyncRunStatus::Completed,
            TranslationSyncPullRequestStatus::Failed,
        );
    }
}
