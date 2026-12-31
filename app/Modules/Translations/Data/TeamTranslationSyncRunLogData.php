<?php

namespace App\Modules\Translations\Data;

use App\Modules\Translations\Models\TranslationSyncRun;
use Illuminate\Support\Str;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class TeamTranslationSyncRunLogData extends Data
{
    public function __construct(
        public string $id,
        public string $project_name,
        public string $project_slug,
        public string $source,
        public string $trigger,
        public ?string $delivery_id,
        public string $status,
        public int $imported_keys_count,
        public int $changed_keys_count,
        public int $queued_batches_count,
        public int $pending_batch_jobs,
        public string $automatic_pr_creation,
        public string $github_repository,
        public string $github_base_branch,
        public string $pull_request_status,
        public ?string $pull_request_url,
        public ?string $failure_reason,
        public string $created_at,
        public ?string $completed_at,
        public ?string $failed_at,
    ) {}

    public static function fromModel(TranslationSyncRun $run): self
    {
        $hasDelivery = ($run->relationLoaded('webhookDeliveries') && $run->webhookDeliveries->isNotEmpty())
            || Str::isUuid($run->idempotency_key);

        return new self(
            id: $run->public_id,
            project_name: $run->project->name,
            project_slug: $run->project->slug,
            source: $run->source,
            trigger: $hasDelivery ? 'webhook' : 'cli',
            delivery_id: $run->idempotency_key,
            status: $run->status,
            imported_keys_count: (int) $run->imported_keys_count,
            changed_keys_count: (int) $run->changed_keys_count,
            queued_batches_count: (int) $run->queued_batches_count,
            pending_batch_jobs: (int) $run->pending_batch_jobs,
            automatic_pr_creation: (string) $run->automatic_pr_creation,
            github_repository: (string) $run->github_repository,
            github_base_branch: (string) $run->github_base_branch,
            pull_request_status: (string) $run->pull_request_status,
            pull_request_url: $run->pull_request_url,
            failure_reason: $run->failure_reason,
            created_at: $run->created_at->toIso8601String(),
            completed_at: $run->completed_at?->toIso8601String(),
            failed_at: $run->failed_at?->toIso8601String(),
        );
    }
}
