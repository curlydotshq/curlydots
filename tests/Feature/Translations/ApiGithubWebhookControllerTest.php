<?php

use App\Models\Project;
use App\Models\Team;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Enums\AutomaticPrCreationMode;
use App\Modules\Projects\Enums\ProjectMode;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Enums\GithubWebhookCliSyncStatus;
use App\Modules\Translations\Enums\GithubWebhookReceiptStatus;
use App\Modules\Translations\Jobs\RunProjectTranslationSyncCliJob;
use App\Modules\Translations\Models\GithubWebhookDelivery;
use App\Modules\Translations\Models\TranslationSyncRun;
use App\Modules\Translations\Services\TranslationSyncCliRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

function seed_github_webhook_project_settings(Project $project, array $overrides = []): void
{
    $settings = array_merge([
        'default_language' => language_token('en'),
        'translated_languages' => [language_token('de')],
        'target_language_rules' => [],
        'translation_rules' => 'Rules',
        'translation_context' => 'Context',
        'cdn_output_transformer' => '',
        'mode' => ProjectMode::PullRequest->value,
        'github_repository' => 'octo/example',
        'github_base_branch' => 'main',
        'automatic_pr_creation' => AutomaticPrCreationMode::MergeMainBranch->value,
        'github_access_token' => 'github_pat_test_123',
        'github_webhook_secret' => 'webhook-secret',
        'cli_translations_dir' => 'translations',
        'cli_parser_file' => '',
        'cli_extensions' => '',
        'pr_output_transformer' => 'function getPullRequestFiles() { return []; }',
    ], $overrides);

    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: $settings['default_language'],
        translated_languages: $settings['translated_languages'],
        target_language_rules: $settings['target_language_rules'],
        translation_rules: $settings['translation_rules'],
        translation_context: $settings['translation_context'],
        cdn_output_transformer: $settings['cdn_output_transformer'],
        mode: $settings['mode'],
        github_repository: $settings['github_repository'],
        github_base_branch: $settings['github_base_branch'],
        automatic_pr_creation: $settings['automatic_pr_creation'],
        github_access_token: $settings['github_access_token'],
        github_webhook_secret: $settings['github_webhook_secret'],
        cli_translations_dir: $settings['cli_translations_dir'],
        cli_parser_file: $settings['cli_parser_file'],
        cli_extensions: $settings['cli_extensions'],
        pr_output_transformer: $settings['pr_output_transformer'],
    ));
}

function post_github_webhook(array $payload, string $secret = 'webhook-secret', array $headers = []): TestResponse
{
    $rawPayload = json_encode($payload, JSON_THROW_ON_ERROR);
    $signature = 'sha256='.hash_hmac('sha256', $rawPayload, $secret);

    return test()->call('POST', '/api/github/webhooks', [], [], [], array_merge([
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_GITHUB_EVENT' => 'push',
        'HTTP_X_GITHUB_DELIVERY' => 'delivery-123',
        'HTTP_X_HUB_SIGNATURE_256' => $signature,
    ], $headers), $rawPayload);
}

function post_form_encoded_github_webhook(array $payload, string $secret = 'webhook-secret'): TestResponse
{
    $rawPayload = http_build_query([
        'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
    ], '', '&', PHP_QUERY_RFC3986);
    $signature = 'sha256='.hash_hmac('sha256', $rawPayload, $secret);

    return test()->call('POST', '/api/github/webhooks', [], [], [], [
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'HTTP_X_GITHUB_EVENT' => 'push',
        'HTTP_X_GITHUB_DELIVERY' => 'delivery-form-123',
        'HTTP_X_HUB_SIGNATURE_256' => $signature,
    ], $rawPayload);
}

test('github push webhook dispatches translation sync cli job for matching project settings', function () {
    Queue::fake();

    $team = Team::factory()->create(['slug' => 'team-a']);
    $project = Project::factory()->create([
        'team_id' => $team->id,
        'slug' => 'demo',
    ]);

    seed_github_webhook_project_settings($project);

    $response = post_github_webhook([
        'ref' => 'refs/heads/main',
        'repository' => [
            'full_name' => 'octo/example',
        ],
    ]);

    $response->assertAccepted();
    Queue::assertPushed(RunProjectTranslationSyncCliJob::class, function (RunProjectTranslationSyncCliJob $job) use ($project): bool {
        return $job->projectId === $project->id
            && $job->githubDeliveryId === 'delivery-123'
            && $job->connection === 'redis-long-running'
            && $job->queue === 'translation-sync'
            && $job->timeout === 660
            && $job->failOnTimeout;
    });

    expect(config('horizon.defaults.supervisor-translation-sync.timeout'))->toBe(690)
        ->and(config('queue.connections.redis-long-running.retry_after'))->toBe(720);
});

test('github push webhook accepts form encoded payloads', function () {
    Queue::fake();

    $team = Team::factory()->create(['slug' => 'team-a']);
    $project = Project::factory()->create([
        'team_id' => $team->id,
        'slug' => 'demo',
    ]);

    seed_github_webhook_project_settings($project);

    $response = post_form_encoded_github_webhook([
        'ref' => 'refs/heads/main',
        'repository' => [
            'full_name' => 'octo/example',
        ],
    ]);

    $response->assertAccepted();
    Queue::assertPushed(RunProjectTranslationSyncCliJob::class, function (RunProjectTranslationSyncCliJob $job) use ($project): bool {
        return $job->projectId === $project->id
            && $job->githubDeliveryId === 'delivery-form-123';
    });
});

test('github push webhook rejects invalid signatures for eligible projects', function () {
    Queue::fake();

    $team = Team::factory()->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    seed_github_webhook_project_settings($project);

    $response = post_github_webhook([
        'ref' => 'refs/heads/main',
        'repository' => [
            'full_name' => 'octo/example',
        ],
    ], 'wrong-secret');

    $response->assertUnauthorized();
    Queue::assertNotPushed(RunProjectTranslationSyncCliJob::class);
});

test('github push webhook ignores non matching branches', function () {
    Queue::fake();

    $team = Team::factory()->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    seed_github_webhook_project_settings($project);

    $response = post_github_webhook([
        'ref' => 'refs/heads/develop',
        'repository' => [
            'full_name' => 'octo/example',
        ],
    ]);

    $response->assertAccepted();
    Queue::assertNotPushed(RunProjectTranslationSyncCliJob::class);
});

test('github push webhook uses database default queue when default queue connection is database', function () {
    Queue::fake();
    config()->set('queue.default', 'database');

    $team = Team::factory()->create(['slug' => 'team-db']);
    $project = Project::factory()->create([
        'team_id' => $team->id,
        'slug' => 'demo-db',
    ]);

    seed_github_webhook_project_settings($project);

    $response = post_github_webhook([
        'ref' => 'refs/heads/main',
        'repository' => [
            'full_name' => 'octo/example',
        ],
    ]);

    $response->assertAccepted();
    Queue::assertPushed(RunProjectTranslationSyncCliJob::class, function (RunProjectTranslationSyncCliJob $job) use ($project): bool {
        return $job->projectId === $project->id
            && $job->connection === 'database'
            && $job->queue === 'default'
            && $job->timeout === 300;
    });
});

test('github webhook records receipts for accepted push, ping verification, invalid signature, and branch mismatch', function () {
    Queue::fake();

    $team = Team::factory()->create(['slug' => 'team-receipts']);
    $project = Project::factory()->create([
        'team_id' => $team->id,
        'slug' => 'demo',
    ]);
    seed_github_webhook_project_settings($project);

    post_github_webhook([
        'repository' => ['full_name' => 'octo/example'],
        'zen' => 'Keep it logically awesome.',
    ], 'webhook-secret', [
        'HTTP_X_GITHUB_EVENT' => 'ping',
        'HTTP_X_GITHUB_DELIVERY' => 'delivery-ping-ok',
    ])->assertAccepted();

    post_github_webhook([
        'repository' => ['full_name' => 'octo/example'],
    ], 'wrong-secret', [
        'HTTP_X_GITHUB_EVENT' => 'ping',
        'HTTP_X_GITHUB_DELIVERY' => 'delivery-ping-bad',
    ])->assertUnauthorized();

    post_github_webhook([
        'ref' => 'refs/heads/develop',
        'repository' => ['full_name' => 'octo/example'],
    ], 'webhook-secret', [
        'HTTP_X_GITHUB_DELIVERY' => 'delivery-branch-mismatch',
    ])->assertAccepted();

    post_github_webhook([
        'ref' => 'refs/heads/main',
        'after' => '0123456789abcdef0123456789abcdef01234567',
        'repository' => ['full_name' => 'octo/example'],
    ], 'webhook-secret', [
        'HTTP_X_GITHUB_DELIVERY' => 'delivery-push-ok',
    ])->assertAccepted();

    Queue::assertPushed(RunProjectTranslationSyncCliJob::class, 1);

    $deliveries = GithubWebhookDelivery::query()->where('project_id', $project->id)->get()->keyBy('delivery_id');

    expect($deliveries->get('delivery-ping-ok'))->toMatchArray([
        'event' => 'ping',
        'receipt_status' => GithubWebhookReceiptStatus::Accepted->value,
        'reason_code' => 'ping_verified',
        'cli_sync_status' => null,
        'http_status' => 202,
    ]);
    expect($deliveries->get('delivery-ping-bad'))->toMatchArray([
        'event' => 'ping',
        'receipt_status' => GithubWebhookReceiptStatus::Rejected->value,
        'reason_code' => 'invalid_signature',
        'http_status' => 401,
    ]);
    expect($deliveries->get('delivery-branch-mismatch'))->toMatchArray([
        'event' => 'push',
        'branch' => 'develop',
        'receipt_status' => GithubWebhookReceiptStatus::Ignored->value,
        'reason_code' => 'branch_mismatch',
        'http_status' => 202,
    ]);
    expect($deliveries->get('delivery-push-ok'))->toMatchArray([
        'event' => 'push',
        'branch' => 'main',
        'commit_sha' => '0123456789abcdef0123456789abcdef01234567',
        'receipt_status' => GithubWebhookReceiptStatus::Accepted->value,
        'cli_sync_status' => GithubWebhookCliSyncStatus::Queued->value,
        'http_status' => 202,
    ]);
});

test('translation sync cli job updates webhook delivery status on completion and failure', function () {
    $team = Team::factory()->create();
    $project = Project::factory()->create(['team_id' => $team->id]);
    $run = TranslationSyncRun::factory()->create([
        'project_id' => $project->id,
        'idempotency_key' => 'delivery-success',
    ]);
    $successDelivery = GithubWebhookDelivery::factory()->create([
        'project_id' => $project->id,
        'delivery_id' => 'delivery-success',
        'cli_sync_status' => GithubWebhookCliSyncStatus::Queued->value,
        'completed_at' => null,
    ]);

    $runner = Mockery::mock(TranslationSyncCliRunner::class);
    $runner->shouldReceive('run')->once()->with(Mockery::type(Project::class), 'delivery-success');

    (new RunProjectTranslationSyncCliJob($project->id, 'delivery-success', $successDelivery->id))->handle($runner);

    $successDelivery->refresh();
    expect($successDelivery->cli_sync_status)->toBe(GithubWebhookCliSyncStatus::Completed->value)
        ->and($successDelivery->translation_sync_run_id)->toBe($run->id)
        ->and($successDelivery->completed_at)->not->toBeNull();

    $failedDelivery = GithubWebhookDelivery::factory()->create([
        'project_id' => $project->id,
        'delivery_id' => 'delivery-fail',
        'cli_sync_status' => GithubWebhookCliSyncStatus::Queued->value,
        'completed_at' => null,
    ]);

    $failingRunner = Mockery::mock(TranslationSyncCliRunner::class);
    $failingRunner->shouldReceive('run')->once()->andThrow(new RuntimeException('Failed to clone repository: authentication failed.'));

    expect(fn () => (new RunProjectTranslationSyncCliJob($project->id, 'delivery-fail', $failedDelivery->id))->handle($failingRunner))
        ->toThrow(RuntimeException::class, 'Failed to clone repository: authentication failed.');

    $failedDelivery->refresh();
    expect($failedDelivery->cli_sync_status)->toBe(GithubWebhookCliSyncStatus::Failed->value)
        ->and($failedDelivery->reason_code)->toBe('cli_sync_failed')
        ->and($failedDelivery->message)->toBe('Failed to clone repository: authentication failed.')
        ->and($failedDelivery->completed_at)->not->toBeNull();
});
