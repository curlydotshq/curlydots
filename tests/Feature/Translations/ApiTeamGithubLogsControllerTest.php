<?php

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\Translations\Enums\GithubWebhookCliSyncStatus;
use App\Modules\Translations\Enums\GithubWebhookReceiptStatus;
use App\Modules\Translations\Enums\TranslationSyncPullRequestStatus;
use App\Modules\Translations\Enums\TranslationSyncRunStatus;
use App\Modules\Translations\Models\GithubWebhookDelivery;
use App\Modules\Translations\Models\TranslationSyncRun;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('team members can list, filter, and paginate github webhook deliveries', function () {
    $member = User::factory()->create();
    $outsider = User::factory()->create();
    $team = Team::factory()->create(['slug' => 'acme']);
    $team->users()->attach($member->id, ['role' => 'member']);

    $projectA = Project::factory()->create(['team_id' => $team->id, 'name' => 'App A', 'slug' => 'app-a']);
    $projectB = Project::factory()->create(['team_id' => $team->id, 'name' => 'App B', 'slug' => 'app-b']);
    $foreignProject = Project::factory()->create(['slug' => 'foreign']);

    $run = TranslationSyncRun::factory()->create([
        'project_id' => $projectA->id,
        'status' => TranslationSyncRunStatus::Completed->value,
        'pull_request_status' => TranslationSyncPullRequestStatus::Created->value,
        'pull_request_url' => 'https://github.com/octo/app-a/pull/7',
    ]);

    $accepted = GithubWebhookDelivery::factory()->create([
        'project_id' => $projectA->id,
        'translation_sync_run_id' => $run->id,
        'event' => 'push',
        'receipt_status' => GithubWebhookReceiptStatus::Accepted->value,
        'cli_sync_status' => GithubWebhookCliSyncStatus::Completed->value,
        'received_at' => now()->subMinutes(1),
    ]);
    $rejected = GithubWebhookDelivery::factory()->create([
        'project_id' => $projectB->id,
        'event' => 'ping',
        'receipt_status' => GithubWebhookReceiptStatus::Rejected->value,
        'cli_sync_status' => null,
        'reason_code' => 'invalid_signature',
        'message' => 'Invalid webhook signature.',
        'http_status' => 401,
        'received_at' => now()->subMinutes(2),
    ]);
    GithubWebhookDelivery::factory()->create(['project_id' => $foreignProject->id]);

    $this->actingAs($outsider)
        ->getJson('/api/teams/acme/logs/github-webhooks')
        ->assertForbidden();

    $response = $this->actingAs($member)
        ->getJson('/api/teams/acme/logs/github-webhooks')
        ->assertOk()
        ->assertJsonPath('total', 2)
        ->assertJsonPath('page', 1)
        ->assertJsonPath('last_page', 1);

    expect(array_column($response->json('records'), 'id'))->toBe([$accepted->public_id, $rejected->public_id])
        ->and($response->json('records.0.pull_request_url'))->toBe('https://github.com/octo/app-a/pull/7')
        ->and($response->json('records.0.sync_run_id'))->toBe($run->public_id);

    $this->actingAs($member)
        ->getJson('/api/teams/acme/logs/github-webhooks?project=app-b&receipt_status=rejected&event=ping')
        ->assertOk()
        ->assertJsonCount(1, 'records')
        ->assertJsonPath('records.0.id', $rejected->public_id);

    $this->actingAs($member)
        ->getJson('/api/teams/acme/logs/github-webhooks?project=foreign')
        ->assertUnprocessable()
        ->assertJsonValidationErrorFor('project');
});

test('team members can list, filter, and paginate translation sync runs', function () {
    $member = User::factory()->create();
    $team = Team::factory()->create(['slug' => 'acme']);
    $team->users()->attach($member->id, ['role' => 'member']);

    $project = Project::factory()->create(['team_id' => $team->id, 'name' => 'App A', 'slug' => 'app-a']);
    $otherTeamProject = Project::factory()->create(['slug' => 'other-team']);

    $createdRun = TranslationSyncRun::factory()->create([
        'project_id' => $project->id,
        'idempotency_key' => '72d3162e-cc78-11e3-81ab-4c9367dc0958',
        'status' => TranslationSyncRunStatus::Completed->value,
        'pull_request_status' => TranslationSyncPullRequestStatus::Created->value,
        'pull_request_url' => 'https://github.com/octo/app-a/pull/9',
        'created_at' => now()->subMinute(),
    ]);
    $failedRun = TranslationSyncRun::factory()->create([
        'project_id' => $project->id,
        'idempotency_key' => 'manual-release-42',
        'status' => TranslationSyncRunStatus::Failed->value,
        'pull_request_status' => TranslationSyncPullRequestStatus::Failed->value,
        'failure_reason' => 'GitHub pull request failed (403): Resource not accessible by personal access token',
        'created_at' => now()->subMinutes(5),
    ]);
    TranslationSyncRun::factory()->create(['project_id' => $otherTeamProject->id]);

    $response = $this->actingAs($member)
        ->getJson('/api/teams/acme/logs/translation-sync-runs')
        ->assertOk()
        ->assertJsonPath('total', 2);

    expect(array_column($response->json('records'), 'id'))->toBe([$createdRun->public_id, $failedRun->public_id])
        ->and($response->json('records.0.trigger'))->toBe('webhook')
        ->and($response->json('records.1.trigger'))->toBe('cli')
        ->and($response->json('records.1.pull_request_status'))->toBe('failed');

    $this->actingAs($member)
        ->getJson('/api/teams/acme/logs/translation-sync-runs?status=failed&pull_request_status=failed')
        ->assertOk()
        ->assertJsonCount(1, 'records')
        ->assertJsonPath('records.0.id', $failedRun->public_id);
});

test('github webhook deliveries older than 30 days are prunable', function () {
    $old = GithubWebhookDelivery::factory()->create(['received_at' => now()->subDays(31)]);
    $recent = GithubWebhookDelivery::factory()->create(['received_at' => now()->subDays(5)]);

    $prunedIds = (new GithubWebhookDelivery)->prunable()->pluck('id')->all();

    expect($prunedIds)->toContain($old->id)
        ->not->toContain($recent->id);
});
