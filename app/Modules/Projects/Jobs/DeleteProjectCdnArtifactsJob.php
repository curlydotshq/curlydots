<?php

namespace App\Modules\Projects\Jobs;

use App\Models\Project;
use App\Modules\Projects\Services\ProjectLifecycleLock;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Deletes all published CDN artifacts for a deleted project.
 *
 * Always runs on the `default` queue (never the isolated AI credentials worker queue),
 * because only the main application workers hold R2 bucket credentials.
 */
class DeleteProjectCdnArtifactsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public int $timeout = 120;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    public function __construct(
        public string $projectPublicId,
    ) {
        $this->onQueue('default');
    }

    public function handle(ProjectLifecycleLock $lifecycleLock): void
    {
        $lifecycleLock->withLock($this->projectPublicId, function (): void {
            if (Project::query()->where('public_id', $this->projectPublicId)->exists()) {
                return;
            }

            $directory = sprintf('projects/%s', $this->projectPublicId);
            if (! Storage::deleteDirectory($directory)) {
                throw new RuntimeException(sprintf('Failed to delete CDN artifact directory "%s".', $directory));
            }
        });
    }
}
