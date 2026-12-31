<?php

namespace App\Modules\Translations\Services;

use App\Models\Project;
use App\Modules\Projects\Enums\AutomaticPrCreationMode;
use App\Modules\Projects\Enums\ProjectMode;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Enums\TranslationSyncPullRequestStatus;
use App\Modules\Translations\Enums\TranslationSyncRunSource;
use App\Modules\Translations\Enums\TranslationSyncRunStatus;
use App\Modules\Translations\Jobs\CreateAutomaticTranslationPullRequestJob;
use App\Modules\Translations\Models\GithubWebhookDelivery;
use App\Modules\Translations\Models\TranslationSyncRun;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class TranslationSyncRunService
{
    public function __construct(
        private ProjectSettingsService $projectSettingsService,
    ) {}

    public function findOrCreateCliRun(
        Project $project,
        int $importedKeysCount,
        ?string $idempotencyKey,
        string $requestHash,
    ): TranslationSyncRun {
        $settings = $this->projectSettingsService->getForProject($project);
        $automaticPrCreation = $settings->mode === ProjectMode::PullRequest->value
            ? $settings->automatic_pr_creation
            : AutomaticPrCreationMode::Never->value;

        $attributes = [
            'source' => TranslationSyncRunSource::Cli->value,
            'status' => TranslationSyncRunStatus::Processing->value,
            'pending_batch_jobs' => 0,
            'imported_keys_count' => $importedKeysCount,
            'changed_keys_count' => 0,
            'queued_batches_count' => 0,
            'automatic_pr_creation' => $automaticPrCreation,
            'github_repository' => $settings->github_repository,
            'github_base_branch' => $settings->github_base_branch,
            'pr_output_transformer' => $settings->pr_output_transformer,
            'pull_request_status' => TranslationSyncPullRequestStatus::NotApplicable->value,
        ];

        if ($idempotencyKey === null) {
            return TranslationSyncRun::query()->create([
                'project_id' => $project->id,
                'idempotency_key' => null,
                'request_hash' => null,
                ...$attributes,
            ]);
        }

        $run = TranslationSyncRun::query()->firstOrCreate(
            [
                'project_id' => $project->id,
                'idempotency_key' => $idempotencyKey,
            ],
            [
                'request_hash' => $requestHash,
                ...$attributes,
            ],
        );

        if (! is_string($run->request_hash) || ! hash_equals($run->request_hash, $requestHash)) {
            throw new ConflictHttpException(
                'Idempotency key has already been used with a different request payload.',
            );
        }

        GithubWebhookDelivery::query()
            ->where('project_id', $project->id)
            ->where('delivery_id', $idempotencyKey)
            ->whereNull('translation_sync_run_id')
            ->update(['translation_sync_run_id' => $run->id]);

        return $run;
    }

    public function updateQueuedWork(TranslationSyncRun $run, int $changedKeysCount, int $queuedBatchesCount): TranslationSyncRun
    {
        $run->forceFill([
            'changed_keys_count' => $changedKeysCount,
            'queued_batches_count' => $queuedBatchesCount,
            'pending_batch_jobs' => $queuedBatchesCount,
        ])->save();

        return $run->refresh();
    }

    public function completeWithoutBatches(TranslationSyncRun $run): TranslationSyncRun
    {
        $shouldDispatchAutomaticPr = false;

        DB::transaction(function () use ($run, &$shouldDispatchAutomaticPr): void {
            /** @var TranslationSyncRun|null $lockedRun */
            $lockedRun = TranslationSyncRun::query()
                ->whereKey($run->id)
                ->lockForUpdate()
                ->first();

            if ($lockedRun === null || $lockedRun->status !== TranslationSyncRunStatus::Processing->value) {
                return;
            }

            $shouldDispatchAutomaticPr = $this->shouldDispatchAutomaticPr($lockedRun);

            $lockedRun->forceFill([
                'status' => TranslationSyncRunStatus::Completed->value,
                'pending_batch_jobs' => 0,
                'completed_at' => now(),
                'failure_reason' => null,
                'pull_request_status' => $shouldDispatchAutomaticPr
                    ? TranslationSyncPullRequestStatus::Pending->value
                    : TranslationSyncPullRequestStatus::NotApplicable->value,
            ])->save();
        });

        if ($shouldDispatchAutomaticPr) {
            CreateAutomaticTranslationPullRequestJob::dispatch($run->id);
        }

        return $run->refresh();
    }

    public function incrementPendingBatchJobs(int $runId, int $delta = 1): void
    {
        if ($delta <= 0) {
            return;
        }

        TranslationSyncRun::query()
            ->whereKey($runId)
            ->where('status', TranslationSyncRunStatus::Processing->value)
            ->increment('pending_batch_jobs', $delta);
    }

    public function markBatchCompleted(int $runId): void
    {
        $shouldDispatchAutomaticPr = false;

        DB::transaction(function () use ($runId, &$shouldDispatchAutomaticPr): void {
            /** @var TranslationSyncRun|null $run */
            $run = TranslationSyncRun::query()
                ->whereKey($runId)
                ->lockForUpdate()
                ->first();

            if ($run === null || $run->status !== TranslationSyncRunStatus::Processing->value) {
                return;
            }

            $pendingBatchJobs = max(0, $run->pending_batch_jobs - 1);
            $run->pending_batch_jobs = $pendingBatchJobs;

            if ($pendingBatchJobs === 0) {
                $run->status = TranslationSyncRunStatus::Completed->value;
                $run->completed_at = now();
                $run->failure_reason = null;
                $shouldDispatchAutomaticPr = $this->shouldDispatchAutomaticPr($run);
                $run->pull_request_status = $shouldDispatchAutomaticPr
                    ? TranslationSyncPullRequestStatus::Pending->value
                    : TranslationSyncPullRequestStatus::NotApplicable->value;
            }

            $run->save();
        });

        if ($shouldDispatchAutomaticPr) {
            CreateAutomaticTranslationPullRequestJob::dispatch($runId);
        }
    }

    public function markRunFailed(
        int $runId,
        string $failureReason,
        TranslationSyncRunStatus $expectedStatus,
        ?TranslationSyncPullRequestStatus $pullRequestStatus = null,
    ): void {
        $updates = [
            'status' => TranslationSyncRunStatus::Failed->value,
            'pending_batch_jobs' => 0,
            'failure_reason' => $failureReason,
            'failed_at' => now(),
            'completed_at' => null,
        ];

        if ($pullRequestStatus !== null) {
            $updates['pull_request_status'] = $pullRequestStatus->value;
        }

        TranslationSyncRun::query()
            ->whereKey($runId)
            ->where('status', $expectedStatus->value)
            ->update($updates);
    }

    public function recordPullRequestUrl(int $runId, ?string $pullRequestUrl): void
    {
        $this->recordPullRequestOutcome(
            $runId,
            $pullRequestUrl !== null
                ? TranslationSyncPullRequestStatus::Created
                : TranslationSyncPullRequestStatus::Noop,
            $pullRequestUrl,
        );
    }

    public function recordPullRequestOutcome(
        int $runId,
        TranslationSyncPullRequestStatus $status,
        ?string $pullRequestUrl = null,
    ): void {
        TranslationSyncRun::query()
            ->whereKey($runId)
            ->update([
                'pull_request_status' => $status->value,
                'pull_request_url' => $pullRequestUrl,
                'failure_reason' => null,
            ]);
    }

    private function shouldDispatchAutomaticPr(TranslationSyncRun $run): bool
    {
        return $run->changed_keys_count > 0
            && $run->automatic_pr_creation === AutomaticPrCreationMode::MergeMainBranch->value
            && trim($run->github_repository) !== ''
            && trim($run->github_base_branch) !== ''
            && trim((string) $run->pr_output_transformer) !== '';
    }
}
