<?php

namespace App\Modules\Translations\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\ProjectSetting;
use App\Modules\Projects\Enums\AutomaticPrCreationMode;
use App\Modules\Projects\Enums\ProjectMode;
use App\Modules\Projects\Enums\ProjectSettingKey;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Enums\GithubWebhookCliSyncStatus;
use App\Modules\Translations\Enums\GithubWebhookReceiptStatus;
use App\Modules\Translations\Jobs\RunProjectTranslationSyncCliJob;
use App\Modules\Translations\Models\GithubWebhookDelivery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

class ApiGithubWebhookController extends Controller
{
    public function store(Request $request, ProjectSettingsService $projectSettingsService): JsonResponse
    {
        $event = Str::limit(trim((string) $request->header('X-GitHub-Event', '')), 64, '');
        if ($event === '') {
            return response()->json(['message' => 'Webhook ignored.'], 202);
        }

        $rawPayload = $request->getContent();
        $payload = $this->payloadFromRequest($request, $rawPayload);
        if (! is_array($payload)) {
            return response()->json(['message' => 'Invalid webhook payload.'], 400);
        }

        $repository = data_get($payload, 'repository.full_name');
        if (! is_string($repository) || trim($repository) === '') {
            return response()->json(['message' => 'Webhook ignored.'], 202);
        }

        $normalizedRepository = Str::limit(trim($repository), 191, '');
        $matchingProjects = $this->projectsForRepository($normalizedRepository);
        if ($matchingProjects === []) {
            return response()->json(['message' => 'Webhook ignored.'], 202);
        }

        $rawRef = data_get($payload, 'ref');
        $ref = is_string($rawRef) && trim($rawRef) !== '' ? Str::limit(trim($rawRef), 255, '') : null;
        $branch = $ref !== null && Str::startsWith($ref, 'refs/heads/')
            ? Str::limit(Str::after($ref, 'refs/heads/'), 191, '')
            : null;
        $rawCommitSha = data_get($payload, 'after');
        $commitSha = is_string($rawCommitSha) && preg_match('/^[0-9a-f]{7,64}$/i', trim($rawCommitSha)) === 1
            ? strtolower(trim($rawCommitSha))
            : null;

        $signature = $request->header('X-Hub-Signature-256');
        $rawDeliveryId = $request->header('X-GitHub-Delivery');
        $deliveryId = is_string($rawDeliveryId) && trim($rawDeliveryId) !== ''
            ? Str::limit(trim($rawDeliveryId), 191, '')
            : null;

        $accepted = 0;
        $rejected = 0;

        foreach ($matchingProjects as $project) {
            $secret = $projectSettingsService->getGithubWebhookSecretForProject($project);
            if ($secret === null) {
                $this->recordDelivery(
                    project: $project,
                    deliveryId: $deliveryId,
                    event: $event,
                    repository: $normalizedRepository,
                    ref: null,
                    branch: null,
                    commitSha: null,
                    receiptStatus: GithubWebhookReceiptStatus::Ignored,
                    cliSyncStatus: null,
                    reasonCode: 'missing_secret',
                    message: 'Project has no GitHub webhook secret configured.',
                    httpStatus: 202,
                );

                continue;
            }

            if (! $this->hasValidSignature($rawPayload, $signature, $secret)) {
                $this->recordDelivery(
                    project: $project,
                    deliveryId: $deliveryId,
                    event: $event,
                    repository: $normalizedRepository,
                    ref: null,
                    branch: $branch,
                    commitSha: null,
                    receiptStatus: GithubWebhookReceiptStatus::Rejected,
                    cliSyncStatus: null,
                    reasonCode: 'invalid_signature',
                    message: 'Invalid webhook signature. Check that the GitHub webhook secret matches this project.',
                    httpStatus: 401,
                );
                $rejected++;

                continue;
            }

            if ($event === 'ping') {
                $this->recordDelivery(
                    project: $project,
                    deliveryId: $deliveryId,
                    event: $event,
                    repository: $normalizedRepository,
                    ref: null,
                    branch: null,
                    commitSha: null,
                    receiptStatus: GithubWebhookReceiptStatus::Accepted,
                    cliSyncStatus: null,
                    reasonCode: 'ping_verified',
                    message: 'GitHub ping webhook received and signature verified.',
                    httpStatus: 202,
                );
                $accepted++;

                continue;
            }

            if ($event !== 'push') {
                $this->recordDelivery(
                    project: $project,
                    deliveryId: $deliveryId,
                    event: $event,
                    repository: $normalizedRepository,
                    ref: $ref,
                    branch: $branch,
                    commitSha: $commitSha,
                    receiptStatus: GithubWebhookReceiptStatus::Ignored,
                    cliSyncStatus: null,
                    reasonCode: 'wrong_event',
                    message: sprintf("Ignored '%s' webhook event; only push events trigger translation sync.", $event),
                    httpStatus: 202,
                );

                continue;
            }

            if ($branch === null) {
                $this->recordDelivery(
                    project: $project,
                    deliveryId: $deliveryId,
                    event: $event,
                    repository: $normalizedRepository,
                    ref: $ref,
                    branch: null,
                    commitSha: $commitSha,
                    receiptStatus: GithubWebhookReceiptStatus::Ignored,
                    cliSyncStatus: null,
                    reasonCode: 'non_branch_ref',
                    message: 'Ignored push event because ref is not a branch.',
                    httpStatus: 202,
                );

                continue;
            }

            try {
                $settings = $projectSettingsService->getForProject($project);
            } catch (Throwable) {
                $this->recordDelivery(
                    project: $project,
                    deliveryId: $deliveryId,
                    event: $event,
                    repository: $normalizedRepository,
                    ref: $ref,
                    branch: $branch,
                    commitSha: $commitSha,
                    receiptStatus: GithubWebhookReceiptStatus::Ignored,
                    cliSyncStatus: null,
                    reasonCode: 'incomplete_settings',
                    message: 'Project settings are incomplete.',
                    httpStatus: 202,
                );

                continue;
            }

            if ($settings->mode !== ProjectMode::PullRequest->value) {
                $this->recordDelivery(
                    project: $project,
                    deliveryId: $deliveryId,
                    event: $event,
                    repository: $normalizedRepository,
                    ref: $ref,
                    branch: $branch,
                    commitSha: $commitSha,
                    receiptStatus: GithubWebhookReceiptStatus::Ignored,
                    cliSyncStatus: null,
                    reasonCode: 'project_not_pull_request_mode',
                    message: 'Project is not configured in Pull Request mode.',
                    httpStatus: 202,
                );

                continue;
            }

            if ($settings->automatic_pr_creation !== AutomaticPrCreationMode::MergeMainBranch->value) {
                $this->recordDelivery(
                    project: $project,
                    deliveryId: $deliveryId,
                    event: $event,
                    repository: $normalizedRepository,
                    ref: $ref,
                    branch: $branch,
                    commitSha: $commitSha,
                    receiptStatus: GithubWebhookReceiptStatus::Ignored,
                    cliSyncStatus: null,
                    reasonCode: 'automatic_pr_disabled',
                    message: 'Automatic PR creation on branch push is disabled for this project.',
                    httpStatus: 202,
                );

                continue;
            }

            if (trim($settings->github_base_branch) !== $branch) {
                $this->recordDelivery(
                    project: $project,
                    deliveryId: $deliveryId,
                    event: $event,
                    repository: $normalizedRepository,
                    ref: $ref,
                    branch: $branch,
                    commitSha: $commitSha,
                    receiptStatus: GithubWebhookReceiptStatus::Ignored,
                    cliSyncStatus: null,
                    reasonCode: 'branch_mismatch',
                    message: sprintf(
                        "Ignored push to branch '%s' (configured base branch is '%s').",
                        $branch,
                        trim($settings->github_base_branch),
                    ),
                    httpStatus: 202,
                );

                continue;
            }

            $delivery = $this->recordDelivery(
                project: $project,
                deliveryId: $deliveryId,
                event: $event,
                repository: $normalizedRepository,
                ref: $ref,
                branch: $branch,
                commitSha: $commitSha,
                receiptStatus: GithubWebhookReceiptStatus::Accepted,
                cliSyncStatus: GithubWebhookCliSyncStatus::Queued,
                reasonCode: null,
                message: null,
                httpStatus: 202,
            );

            RunProjectTranslationSyncCliJob::dispatch($project->id, $deliveryId, $delivery->id);
            $accepted++;
        }

        if ($accepted > 0) {
            return response()->json(['message' => 'Webhook accepted.'], 202);
        }

        if ($rejected > 0) {
            return response()->json(['message' => 'Invalid webhook signature.'], 401);
        }

        return response()->json(['message' => 'Webhook ignored.'], 202);
    }

    /**
     * @return list<Project>
     */
    private function projectsForRepository(string $repository): array
    {
        $repositorySettings = ProjectSetting::query()
            ->with('project.team')
            ->where('setting_key', ProjectSettingKey::GithubRepository->value)
            ->whereRaw('LOWER(setting_value) = ?', [strtolower(trim($repository))])
            ->get();

        $projects = [];
        foreach ($repositorySettings as $repositorySetting) {
            if (strcasecmp(trim((string) $repositorySetting->setting_value), trim($repository)) !== 0) {
                continue;
            }

            $projects[] = $repositorySetting->project;
        }

        return $projects;
    }

    private function recordDelivery(
        Project $project,
        ?string $deliveryId,
        string $event,
        string $repository,
        ?string $ref,
        ?string $branch,
        ?string $commitSha,
        GithubWebhookReceiptStatus $receiptStatus,
        ?GithubWebhookCliSyncStatus $cliSyncStatus,
        ?string $reasonCode,
        ?string $message,
        int $httpStatus,
    ): GithubWebhookDelivery {
        return GithubWebhookDelivery::query()->create([
            'project_id' => $project->id,
            'delivery_id' => $deliveryId,
            'event' => $event,
            'repository' => $repository,
            'ref' => $ref,
            'branch' => $branch,
            'commit_sha' => $commitSha,
            'receipt_status' => $receiptStatus->value,
            'cli_sync_status' => $cliSyncStatus?->value,
            'reason_code' => $reasonCode,
            'message' => $message,
            'http_status' => $httpStatus,
            'received_at' => now(),
        ]);
    }

    private function hasValidSignature(string $payload, ?string $signature, string $secret): bool
    {
        if ($signature === null || trim($secret) === '') {
            return false;
        }

        $expectedSignature = 'sha256='.hash_hmac('sha256', $payload, $secret);

        return hash_equals($expectedSignature, trim($signature));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function payloadFromRequest(Request $request, string $rawPayload): ?array
    {
        $payload = json_decode($rawPayload, true);
        if (is_array($payload)) {
            return $payload;
        }

        $formPayload = $request->input('payload');
        if (! is_string($formPayload)) {
            parse_str($rawPayload, $formFields);
            $formPayload = $formFields['payload'] ?? null;
        }

        if (! is_string($formPayload)) {
            return null;
        }

        $payload = json_decode($formPayload, true);

        return is_array($payload) ? $payload : null;
    }
}
