<?php

use App\Enums\ExternalServiceMode;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Enums\AutomaticPrCreationMode;
use App\Modules\Projects\Enums\ProjectMode;
use App\Modules\Projects\Services\ProjectSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
});

function seed_github_connection_project(Project $project, array $overrides = []): void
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
        'github_access_token' => 'github_pat_saved_secret_123',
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

test('github connection test honors mock mode without sending outbound requests', function () {
    config()->set('external_services.mode', ExternalServiceMode::Mock->value);
    Http::fake();

    $user = User::factory()->create();
    $team = Team::factory()->create(['slug' => 'acme']);
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create(['team_id' => $team->id, 'slug' => 'web']);
    seed_github_connection_project($project);

    $response = $this->actingAs($user, 'web')
        ->postJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings/github-connection-test", [])
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('mode', 'mock')
        ->assertJsonPath('token_type', 'fine_grained')
        ->assertJsonCount(5, 'checks');

    expect(collect($response->json('checks'))->pluck('status', 'key')->all())->toBe([
        'authentication' => 'pass',
        'repository' => 'pass',
        'base_branch' => 'pass',
        'pull_requests' => 'pass',
        'write_permissions' => 'warning',
    ]);

    Http::assertNothingSent();
});

test('github connection test verifies unsaved draft settings in live mode for a fine-grained PAT', function () {
    config()->set('external_services.mode', ExternalServiceMode::Live->value);
    Sleep::fake();

    Http::fake([
        'https://api.github.com/rate_limit' => Http::response(
            ['resources' => ['core' => ['remaining' => 4999]]],
            200,
            ['github-authentication-token-expiration' => '2027-06-01 00:00:00 UTC'],
        ),
        'https://api.github.com/repos/octo/draft-repo' => Http::response([
            'private' => true,
            'permissions' => ['push' => true, 'pull' => true],
        ], 200),
        'https://api.github.com/repos/octo/draft-repo/git/ref/heads/release/v2' => Http::response([
            'object' => ['sha' => 'abc123'],
        ], 200),
        'https://api.github.com/repos/octo/draft-repo/pulls?state=open&per_page=1' => Http::response([], 200),
    ]);

    $user = User::factory()->create();
    $team = Team::factory()->create(['slug' => 'acme']);
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create(['team_id' => $team->id, 'slug' => 'web']);
    seed_github_connection_project($project);

    $response = $this->actingAs($user, 'web')
        ->postJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings/github-connection-test", [
            'github_repository' => 'octo/draft-repo',
            'github_base_branch' => 'release/v2',
            'github_access_token' => 'github_pat_draft_unsaved_token',
        ])
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('mode', 'live')
        ->assertJsonPath('token_type', 'fine_grained')
        ->assertJsonPath('token_expires_at', '2027-06-01 00:00:00 UTC');

    expect($response->getContent())->not->toContain('github_pat_draft_unsaved_token');

    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.github.com/repos/octo/draft-repo'
        && $request->hasHeader('Authorization', 'Bearer github_pat_draft_unsaved_token'));
});

test('github connection test verifies classic PAT repo scope as write permission pass', function () {
    config()->set('external_services.mode', ExternalServiceMode::Live->value);
    Sleep::fake();

    Http::fake([
        'https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo, read:org']),
        'https://api.github.com/repos/octo/example' => Http::response([
            'private' => true,
            'permissions' => ['push' => true],
        ], 200),
        'https://api.github.com/repos/octo/example/git/ref/heads/main' => Http::response([
            'object' => ['sha' => 'abc123'],
        ], 200),
        'https://api.github.com/repos/octo/example/pulls?state=open&per_page=1' => Http::response([], 200),
    ]);

    $user = User::factory()->create();
    $team = Team::factory()->create(['slug' => 'acme']);
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create(['team_id' => $team->id, 'slug' => 'web']);
    seed_github_connection_project($project);

    $response = $this->actingAs($user, 'web')
        ->postJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings/github-connection-test", [])
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('token_type', 'classic');

    expect(collect($response->json('checks'))->firstWhere('key', 'write_permissions')['status'])->toBe('pass');
});

test('github connection test explicitly handles 401, 403, 404, and 409 client errors without retrying', function () {
    config()->set('external_services.mode', ExternalServiceMode::Live->value);
    Sleep::fake();

    $user = User::factory()->create();
    $team = Team::factory()->create(['slug' => 'acme']);
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create(['team_id' => $team->id, 'slug' => 'web']);
    seed_github_connection_project($project);

    Http::fake([
        'https://api.github.com/rate_limit' => Http::sequence()
            ->push(['message' => 'Bad credentials'], 401)
            ->whenEmpty(Http::response([], 200)),
        'https://api.github.com/repos/octo/example' => Http::sequence()
            ->push(['private' => true, 'permissions' => ['push' => true]], 200)
            ->push(['message' => 'Not Found'], 404)
            ->push(['private' => true, 'permissions' => ['push' => true]], 200),
        'https://api.github.com/repos/octo/example/git/ref/heads/main' => Http::sequence()
            ->push(['message' => 'Resource not accessible by personal access token'], 403)
            ->push(['message' => 'Git Repository is empty.'], 409),
        'https://api.github.com/repos/octo/example/pulls?state=open&per_page=1' => Http::sequence()
            ->push(['message' => 'Resource not accessible by personal access token'], 403)
            ->push([], 200),
    ]);

    $response401 = $this->actingAs($user, 'web')
        ->postJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings/github-connection-test", [])
        ->assertOk()
        ->assertJsonPath('ok', false);

    expect(collect($response401->json('checks'))->pluck('status', 'key')->all())->toBe([
        'authentication' => 'fail',
        'repository' => 'skipped',
        'base_branch' => 'skipped',
        'pull_requests' => 'skipped',
        'write_permissions' => 'skipped',
    ]);
    Http::assertSentCount(1);

    $response403 = $this->actingAs($user, 'web')
        ->postJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings/github-connection-test", [])
        ->assertOk()
        ->assertJsonPath('ok', false);

    expect(collect($response403->json('checks'))->pluck('status', 'key')->all())->toBe([
        'authentication' => 'pass',
        'repository' => 'pass',
        'base_branch' => 'fail',
        'pull_requests' => 'fail',
        'write_permissions' => 'warning',
    ]);

    $response404 = $this->actingAs($user, 'web')
        ->postJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings/github-connection-test", [])
        ->assertOk()
        ->assertJsonPath('ok', false);

    expect(collect($response404->json('checks'))->pluck('status', 'key')->all())->toBe([
        'authentication' => 'pass',
        'repository' => 'fail',
        'base_branch' => 'skipped',
        'pull_requests' => 'skipped',
        'write_permissions' => 'skipped',
    ]);

    $response409 = $this->actingAs($user, 'web')
        ->postJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings/github-connection-test", [])
        ->assertOk()
        ->assertJsonPath('ok', false);

    expect(collect($response409->json('checks'))->firstWhere('key', 'base_branch')['message'])
        ->toContain('appears to be empty');

    Http::assertSentCount(11);
    Sleep::assertNeverSlept();
});

test('github connection test retries 5xx server errors with backoff and recovers', function () {
    config()->set('external_services.mode', ExternalServiceMode::Live->value);
    Sleep::fake();

    Http::fake([
        'https://api.github.com/rate_limit' => Http::sequence()
            ->push(['message' => 'Bad Gateway'], 502)
            ->push([], 200),
        'https://api.github.com/repos/octo/example' => Http::response([
            'private' => false,
            'permissions' => ['push' => true],
        ], 200),
        'https://api.github.com/repos/octo/example/git/ref/heads/main' => Http::response([
            'object' => ['sha' => 'abc123'],
        ], 200),
        'https://api.github.com/repos/octo/example/pulls?state=open&per_page=1' => Http::response([], 200),
    ]);

    $user = User::factory()->create();
    $team = Team::factory()->create(['slug' => 'acme']);
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create(['team_id' => $team->id, 'slug' => 'web']);
    seed_github_connection_project($project);

    $this->actingAs($user, 'web')
        ->postJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings/github-connection-test", [])
        ->assertOk()
        ->assertJsonPath('ok', true);

    Sleep::assertSleptTimes(1);
});

test('github connection test rejects outsiders and non-browser bearer tokens', function () {
    $member = User::factory()->create();
    $outsider = User::factory()->create();
    $team = Team::factory()->create(['slug' => 'acme']);
    $team->users()->attach($member->id, ['role' => 'member']);
    $project = Project::factory()->create(['team_id' => $team->id, 'slug' => 'web']);
    seed_github_connection_project($project);

    $this->actingAs($outsider, 'web')
        ->postJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings/github-connection-test", [])
        ->assertForbidden();

    $token = $member->createToken('test', ['*'])->plainTextToken;
    $this->withToken($token)
        ->postJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings/github-connection-test", [])
        ->assertForbidden();
});

test('github connection test reports an unreachable api after exhausting connection retries', function () {
    config()->set('external_services.mode', ExternalServiceMode::Live->value);
    Sleep::fake();
    Http::fake(['https://api.github.com/rate_limit' => Http::failedConnection()]);

    $user = User::factory()->create();
    $team = Team::factory()->create(['slug' => 'acme']);
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create(['team_id' => $team->id, 'slug' => 'web']);
    seed_github_connection_project($project);

    $this->actingAs($user, 'web')
        ->postJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings/github-connection-test", [])
        ->assertOk()
        ->assertJsonPath('ok', false)
        ->assertJsonPath('checks.0.message', 'Could not connect to GitHub API. Try again in a moment.');

    Sleep::assertSleptTimes(2);
});
