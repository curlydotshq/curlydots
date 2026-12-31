<?php

namespace Database\Factories;

use App\Models\Project;
use App\Modules\Translations\Enums\GithubWebhookCliSyncStatus;
use App\Modules\Translations\Enums\GithubWebhookReceiptStatus;
use App\Modules\Translations\Models\GithubWebhookDelivery;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<GithubWebhookDelivery>
 */
class GithubWebhookDeliveryFactory extends Factory
{
    protected $model = GithubWebhookDelivery::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'translation_sync_run_id' => null,
            'delivery_id' => (string) Str::uuid(),
            'event' => 'push',
            'repository' => 'octo/example',
            'ref' => 'refs/heads/main',
            'branch' => 'main',
            'commit_sha' => null,
            'receipt_status' => GithubWebhookReceiptStatus::Accepted->value,
            'cli_sync_status' => GithubWebhookCliSyncStatus::Completed->value,
            'reason_code' => null,
            'message' => null,
            'http_status' => 202,
            'received_at' => now(),
            'completed_at' => now(),
        ];
    }
}
