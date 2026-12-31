<?php

namespace Database\Factories;

use App\Models\Project;
use App\Modules\Projects\Enums\AutomaticPrCreationMode;
use App\Modules\Translations\Enums\TranslationSyncPullRequestStatus;
use App\Modules\Translations\Enums\TranslationSyncRunSource;
use App\Modules\Translations\Enums\TranslationSyncRunStatus;
use App\Modules\Translations\Models\TranslationSyncRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TranslationSyncRun>
 */
class TranslationSyncRunFactory extends Factory
{
    protected $model = TranslationSyncRun::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'idempotency_key' => null,
            'request_hash' => null,
            'source' => TranslationSyncRunSource::Cli->value,
            'status' => TranslationSyncRunStatus::Processing->value,
            'pending_batch_jobs' => 0,
            'imported_keys_count' => 0,
            'changed_keys_count' => 0,
            'queued_batches_count' => 0,
            'automatic_pr_creation' => AutomaticPrCreationMode::Never->value,
            'github_repository' => '',
            'github_base_branch' => '',
            'pr_output_transformer' => '',
            'pull_request_status' => TranslationSyncPullRequestStatus::NotApplicable->value,
            'pull_request_url' => null,
            'failure_reason' => null,
            'completed_at' => null,
            'failed_at' => null,
        ];
    }
}
