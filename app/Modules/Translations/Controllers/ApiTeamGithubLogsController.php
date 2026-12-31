<?php

namespace App\Modules\Translations\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Modules\Translations\Data\TeamGithubWebhookDeliveryData;
use App\Modules\Translations\Data\TeamGithubWebhookLogsResponseData;
use App\Modules\Translations\Data\TeamTranslationSyncRunLogData;
use App\Modules\Translations\Data\TeamTranslationSyncRunsResponseData;
use App\Modules\Translations\Enums\GithubWebhookCliSyncStatus;
use App\Modules\Translations\Enums\GithubWebhookReceiptStatus;
use App\Modules\Translations\Enums\TranslationSyncPullRequestStatus;
use App\Modules\Translations\Enums\TranslationSyncRunStatus;
use App\Modules\Translations\Models\GithubWebhookDelivery;
use App\Modules\Translations\Models\TranslationSyncRun;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ApiTeamGithubLogsController extends Controller
{
    private const PER_PAGE = 25;

    public function webhooks(Request $request, Team $team): TeamGithubWebhookLogsResponseData
    {
        $validated = $request->validate([
            'project' => ['sometimes', Rule::exists('projects', 'slug')->where('team_id', $team->id)],
            'receipt_status' => ['sometimes', Rule::enum(GithubWebhookReceiptStatus::class)],
            'cli_sync_status' => ['sometimes', Rule::enum(GithubWebhookCliSyncStatus::class)],
            'event' => ['sometimes', 'string', 'max:64'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $projectSlug = $validated['project'] ?? null;
        $receiptStatus = $validated['receipt_status'] ?? null;
        $cliSyncStatus = $validated['cli_sync_status'] ?? null;
        $event = isset($validated['event']) ? trim((string) $validated['event']) : null;

        $deliveries = GithubWebhookDelivery::query()
            ->whereIn('project_id', $team->projects()->select('id'))
            ->when($projectSlug !== null, fn (Builder $query) => $query->whereIn(
                'project_id',
                $team->projects()->where('slug', $projectSlug)->select('id'),
            ))
            ->when($receiptStatus !== null, fn (Builder $query) => $query->where('receipt_status', $receiptStatus))
            ->when($cliSyncStatus !== null, fn (Builder $query) => $query->where('cli_sync_status', $cliSyncStatus))
            ->when($event !== null && $event !== '', fn (Builder $query) => $query->where('event', $event))
            ->with([
                'project:id,name,slug',
                'translationSyncRun:id,public_id,status,pull_request_status,pull_request_url',
            ])
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, page: (int) ($validated['page'] ?? 1));

        return new TeamGithubWebhookLogsResponseData(
            records: array_map(
                static fn (GithubWebhookDelivery $delivery): TeamGithubWebhookDeliveryData => TeamGithubWebhookDeliveryData::fromModel($delivery),
                $deliveries->items(),
            ),
            page: $deliveries->currentPage(),
            last_page: $deliveries->lastPage(),
            total: $deliveries->total(),
        );
    }

    public function syncRuns(Request $request, Team $team): TeamTranslationSyncRunsResponseData
    {
        $validated = $request->validate([
            'project' => ['sometimes', Rule::exists('projects', 'slug')->where('team_id', $team->id)],
            'status' => ['sometimes', Rule::enum(TranslationSyncRunStatus::class)],
            'pull_request_status' => ['sometimes', Rule::enum(TranslationSyncPullRequestStatus::class)],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $projectSlug = $validated['project'] ?? null;
        $status = $validated['status'] ?? null;
        $pullRequestStatus = $validated['pull_request_status'] ?? null;

        $runs = TranslationSyncRun::query()
            ->whereIn('project_id', $team->projects()->select('id'))
            ->when($projectSlug !== null, fn (Builder $query) => $query->whereIn(
                'project_id',
                $team->projects()->where('slug', $projectSlug)->select('id'),
            ))
            ->when($status !== null, fn (Builder $query) => $query->where('status', $status))
            ->when($pullRequestStatus !== null, fn (Builder $query) => $query->where('pull_request_status', $pullRequestStatus))
            ->with([
                'project:id,name,slug',
                'webhookDeliveries:id,translation_sync_run_id',
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, page: (int) ($validated['page'] ?? 1));

        return new TeamTranslationSyncRunsResponseData(
            records: array_map(
                static fn (TranslationSyncRun $run): TeamTranslationSyncRunLogData => TeamTranslationSyncRunLogData::fromModel($run),
                $runs->items(),
            ),
            page: $runs->currentPage(),
            last_page: $runs->lastPage(),
            total: $runs->total(),
        );
    }
}
