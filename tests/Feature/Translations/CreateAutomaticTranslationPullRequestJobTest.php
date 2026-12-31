<?php

use App\Models\Project;
use App\Models\ProjectSetting;
use App\Models\Team;
use App\Modules\Projects\Enums\AutomaticPrCreationMode;
use App\Modules\Projects\Enums\ProjectSettingKey;
use App\Modules\Projects\Services\ProjectLifecycleLock;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Enums\GithubPullRequestStatus;
use App\Modules\Translations\Enums\TranslationSyncPullRequestStatus;
use App\Modules\Translations\Enums\TranslationSyncRunStatus;
use App\Modules\Translations\Jobs\CreateAutomaticTranslationPullRequestJob;
use App\Modules\Translations\Models\TranslationSyncRun;
use App\Modules\Translations\Services\TranslationPullRequestService;
use App\Modules\Translations\Services\TranslationSyncRunService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;

uses(RefreshDatabase::class);

test('automatic pull request job uses run snapshot values and stores the pull request url', function () {
    $team = Team::factory()->create(['slug' => 'team-a']);
    $project = Project::factory()->create([
        'team_id' => $team->id,
        'slug' => 'project-a',
    ]);

    ProjectSetting::factory()
        ->for($project)
        ->setting(ProjectSettingKey::GithubAccessToken->value, Crypt::encryptString('github_pat_existing'))
        ->create();

    $run = TranslationSyncRun::factory()->create([
        'project_id' => $project->id,
        'status' => TranslationSyncRunStatus::Completed->value,
        'changed_keys_count' => 2,
        'automatic_pr_creation' => AutomaticPrCreationMode::MergeMainBranch->value,
        'github_repository' => 'snapshot/repository',
        'github_base_branch' => 'snapshot-main',
        'pr_output_transformer' => 'function getPullRequestFiles() { return []; }',
    ]);

    $this->mock(TranslationPullRequestService::class)
        ->shouldReceive('createForProject')
        ->once()
        ->withArgs(function (
            Project $resolvedProject,
            Team $resolvedTeam,
            string $repository,
            string $baseBranch,
            string $accessToken,
            string $transformerCode,
        ) use ($project, $team): bool {
            return $resolvedProject->is($project)
                && $resolvedTeam->is($team)
                && $repository === 'snapshot/repository'
                && $baseBranch === 'snapshot-main'
                && $accessToken === 'github_pat_existing'
                && $transformerCode === 'function getPullRequestFiles() { return []; }';
        })
        ->andReturn([
            'status' => GithubPullRequestStatus::Created->value,
            'pr_url' => 'https://github.com/snapshot/repository/pull/1',
            'branch' => 'curlydots/project-a/20260409',
            'changed_files_count' => 2,
        ]);

    $job = new CreateAutomaticTranslationPullRequestJob($run->id);
    $job->handle(
        app(TranslationPullRequestService::class),
        app(ProjectSettingsService::class),
        app(TranslationSyncRunService::class),
    );

    $run->refresh();

    expect($run->pull_request_url)->toBe('https://github.com/snapshot/repository/pull/1')
        ->and($run->pull_request_status)->toBe(TranslationSyncPullRequestStatus::Created->value)
        ->and($run->status)->toBe(TranslationSyncRunStatus::Completed->value);
});

test('automatic pull request job opens no pull request when the project is deleted while waiting for the lifecycle lock', function () {
    $project = Project::factory()->create();
    ProjectSetting::factory()
        ->for($project)
        ->setting(ProjectSettingKey::GithubAccessToken->value, Crypt::encryptString('github_pat_existing'))
        ->create();
    $run = TranslationSyncRun::factory()->create([
        'project_id' => $project->id,
        'status' => TranslationSyncRunStatus::Completed->value,
    ]);

    $this->mock(TranslationPullRequestService::class)->shouldNotReceive('createForProject');
    $this->mock(ProjectLifecycleLock::class)
        ->shouldReceive('withLock')
        ->once()
        ->andReturnUsing(function (string $publicId, Closure $callback) use ($project): mixed {
            expect($publicId)->toBe($project->public_id);
            $project->delete();

            return $callback();
        });

    (new CreateAutomaticTranslationPullRequestJob($run->id))->handle(
        app(TranslationPullRequestService::class),
        app(ProjectSettingsService::class),
        app(TranslationSyncRunService::class),
    );
});

test('automatic pull request job records failures on the run', function () {
    $run = TranslationSyncRun::factory()->create([
        'status' => TranslationSyncRunStatus::Completed->value,
        'pull_request_status' => TranslationSyncPullRequestStatus::Pending->value,
    ]);

    (new CreateAutomaticTranslationPullRequestJob($run->id))->failed(new RuntimeException('Job timed out.'));

    $run->refresh();
    expect($run->status)->toBe(TranslationSyncRunStatus::Failed->value)
        ->and($run->pull_request_status)->toBe(TranslationSyncPullRequestStatus::Failed->value)
        ->and($run->failure_reason)->toBe('Job timed out.');
});
