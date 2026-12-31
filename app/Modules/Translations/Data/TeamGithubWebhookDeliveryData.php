<?php

namespace App\Modules\Translations\Data;

use App\Modules\Translations\Models\GithubWebhookDelivery;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class TeamGithubWebhookDeliveryData extends Data
{
    public function __construct(
        public string $id,
        public string $project_name,
        public string $project_slug,
        public ?string $delivery_id,
        public string $event,
        public string $repository,
        public ?string $ref,
        public ?string $branch,
        public ?string $commit_sha,
        public string $receipt_status,
        public ?string $cli_sync_status,
        public ?string $reason_code,
        public ?string $message,
        public int $http_status,
        public ?string $sync_run_id,
        public ?string $sync_run_status,
        public ?string $pull_request_status,
        public ?string $pull_request_url,
        public string $received_at,
        public ?string $completed_at,
    ) {}

    public static function fromModel(GithubWebhookDelivery $delivery): self
    {
        return new self(
            id: $delivery->public_id,
            project_name: $delivery->project->name,
            project_slug: $delivery->project->slug,
            delivery_id: $delivery->delivery_id,
            event: $delivery->event,
            repository: $delivery->repository,
            ref: $delivery->ref,
            branch: $delivery->branch,
            commit_sha: $delivery->commit_sha,
            receipt_status: $delivery->receipt_status,
            cli_sync_status: $delivery->cli_sync_status,
            reason_code: $delivery->reason_code,
            message: $delivery->message,
            http_status: (int) $delivery->http_status,
            sync_run_id: $delivery->translationSyncRun?->public_id,
            sync_run_status: $delivery->translationSyncRun?->status,
            pull_request_status: $delivery->translationSyncRun?->pull_request_status,
            pull_request_url: $delivery->translationSyncRun?->pull_request_url,
            received_at: $delivery->received_at->toIso8601String(),
            completed_at: $delivery->completed_at?->toIso8601String(),
        );
    }
}
