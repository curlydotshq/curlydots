<?php

namespace App\Modules\Translations\Jobs;

use App\Models\Project;
use App\Modules\Translations\Enums\GithubWebhookCliSyncStatus;
use App\Modules\Translations\Models\GithubWebhookDelivery;
use App\Modules\Translations\Models\TranslationSyncRun;
use App\Modules\Translations\Services\TranslationSyncCliRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class RunProjectTranslationSyncCliJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 660;

    public bool $failOnTimeout = true;

    public int $tries = 1;

    public function __construct(
        public int $projectId,
        public ?string $githubDeliveryId = null,
        public ?int $webhookDeliveryId = null,
    ) {
        if (config('queue.default') === 'database') {
            $this->timeout = 300;
            $this->onConnection('database')->onQueue('default');
        } else {
            $this->onConnection('redis-long-running')->onQueue('translation-sync');
        }
    }

    public function handle(TranslationSyncCliRunner $translationSyncCliRunner): void
    {
        $project = Project::query()
            ->with('team')
            ->find($this->projectId);

        if ($project === null) {
            return;
        }

        $this->markDeliveryRunning();

        try {
            $translationSyncCliRunner->run($project, $this->githubDeliveryId);
        } catch (Throwable $exception) {
            $this->markDeliveryFailed($exception->getMessage());

            throw $exception;
        }

        $this->markDeliveryCompleted();
    }

    public function failed(?Throwable $exception): void
    {
        $this->markDeliveryFailed($exception?->getMessage() ?? 'Translation sync job failed.');
    }

    private function markDeliveryRunning(): void
    {
        if ($this->webhookDeliveryId === null) {
            return;
        }

        GithubWebhookDelivery::query()
            ->whereKey($this->webhookDeliveryId)
            ->update([
                'cli_sync_status' => GithubWebhookCliSyncStatus::Running->value,
                'message' => null,
            ]);
    }

    private function markDeliveryCompleted(): void
    {
        if ($this->webhookDeliveryId === null) {
            return;
        }

        $updates = [
            'cli_sync_status' => GithubWebhookCliSyncStatus::Completed->value,
            'completed_at' => now(),
        ];

        if ($this->githubDeliveryId !== null && trim($this->githubDeliveryId) !== '') {
            $runId = TranslationSyncRun::query()
                ->where('project_id', $this->projectId)
                ->where('idempotency_key', trim($this->githubDeliveryId))
                ->value('id');
            if ($runId !== null) {
                $updates['translation_sync_run_id'] = (int) $runId;
            }
        }

        GithubWebhookDelivery::query()
            ->whereKey($this->webhookDeliveryId)
            ->update($updates);
    }

    private function markDeliveryFailed(string $message): void
    {
        if ($this->webhookDeliveryId === null) {
            return;
        }

        GithubWebhookDelivery::query()
            ->whereKey($this->webhookDeliveryId)
            ->where(function ($query): void {
                $query->whereNull('cli_sync_status')
                    ->orWhere('cli_sync_status', '!=', GithubWebhookCliSyncStatus::Failed->value);
            })
            ->update([
                'cli_sync_status' => GithubWebhookCliSyncStatus::Failed->value,
                'reason_code' => 'cli_sync_failed',
                'message' => $message,
                'completed_at' => now(),
            ]);
    }
}
