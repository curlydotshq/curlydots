<?php

use App\Models\Project;
use App\Models\ProjectSetting;
use App\Models\Team;
use App\Modules\Projects\Enums\ProjectMode;
use App\Modules\Projects\Enums\ProjectSettingKey;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Enums\GithubPullRequestStatus;
use App\Modules\Translations\Services\Exports\GithubPullRequestService;
use App\Modules\Translations\Services\Exports\SandboxPullRequestFunctionService;
use App\Modules\Translations\Services\TranslationPullRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

uses(RefreshDatabase::class);

function seed_pull_request_project_settings(Project $project): void
{
    $settings = [
        ProjectSettingKey::Mode->value => ProjectMode::PullRequest->value,
        ProjectSettingKey::DefaultLanguage->value => language_token('en'),
        ProjectSettingKey::TranslatedLanguages->value => json_encode([language_token('de')], JSON_THROW_ON_ERROR),
        ProjectSettingKey::TargetLanguageRules->value => json_encode([], JSON_THROW_ON_ERROR),
        ProjectSettingKey::TranslationRules->value => 'Rules',
        ProjectSettingKey::TranslationContext->value => 'Context',
        ProjectSettingKey::CdnOutputFormat->value => 'json',
        ProjectSettingKey::CdnOutputTransformer->value => '',
        ProjectSettingKey::GithubRepository->value => 'octo/example',
        ProjectSettingKey::GithubBaseBranch->value => 'main',
        ProjectSettingKey::GithubAccessToken->value => Crypt::encryptString('github_pat_existing'),
        ProjectSettingKey::PullRequestOutputTransformer->value => <<<'TS'
function getPullRequestFiles(
  translationsByLanguage: Record<string, Record<string, string>>,
  metadata: Record<string, unknown>,
): { filename: string; content: string }[] {
  return [{ filename: 'translations/en.json', content: '{}' }];
}
TS,
    ];

    foreach ($settings as $key => $value) {
        ProjectSetting::factory()
            ->for($project)
            ->setting($key, (string) $value)
            ->create();
    }
}

test('pull request service creates a pull request using project settings', function (): void {
    $team = Team::factory()->create(['slug' => 'team-a']);
    $project = Project::factory()->create([
        'team_id' => $team->id,
        'slug' => 'project-a',
    ]);

    seed_pull_request_project_settings($project);

    $this->mock(SandboxPullRequestFunctionService::class)
        ->shouldReceive('execute')
        ->once()
        ->withArgs(function (string $transformerCode, array $translationsByLanguage, array $metadata) use ($project, $team): bool {
            expect($transformerCode)->toContain('function getPullRequestFiles');
            expect(array_keys($translationsByLanguage))->toBe(['en', 'de']);
            expect($metadata['project'])->toBe([
                'id' => $project->public_id,
                'name' => $project->name,
                'slug' => $project->slug,
            ]);
            expect($metadata['team'])->toBe(['slug' => $team->slug]);
            expect($metadata['languages'])->toBe(['en', 'de']);
            expect($metadata['generated_at'])->toBeString();

            return true;
        })
        ->andReturn([
            ['filename' => 'translations/en.json', 'content' => '{}'],
        ]);

    $this->mock(GithubPullRequestService::class)
        ->shouldReceive('createPullRequest')
        ->once()
        ->andReturn([
            'status' => GithubPullRequestStatus::Created->value,
            'pr_url' => 'https://github.com/octo/example/pull/123',
            'branch' => 'curlydots/project-a/20260302',
            'changed_files_count' => 1,
        ]);

    $settings = app(ProjectSettingsService::class)->getForProject($project);

    $result = app(TranslationPullRequestService::class)->createForProject(
        project: $project,
        team: $team,
        repository: $settings->github_repository,
        baseBranch: $settings->github_base_branch,
        accessToken: 'github_pat_existing',
        transformerCode: $settings->pr_output_transformer,
    );

    expect($result)->toBe([
        'status' => GithubPullRequestStatus::Created->value,
        'pr_url' => 'https://github.com/octo/example/pull/123',
        'branch' => 'curlydots/project-a/20260302',
        'changed_files_count' => 1,
    ]);
});

test('pull request service returns the sandbox no changes result', function (): void {
    $team = Team::factory()->create(['slug' => 'team-a']);
    $project = Project::factory()->create([
        'team_id' => $team->id,
        'slug' => 'project-a',
    ]);

    seed_pull_request_project_settings($project);

    $this->mock(SandboxPullRequestFunctionService::class)
        ->shouldReceive('execute')
        ->once()
        ->andReturn([
            ['filename' => 'translations/en.json', 'content' => '{}'],
        ]);

    $this->mock(GithubPullRequestService::class)
        ->shouldReceive('createPullRequest')
        ->once()
        ->andReturn([
            'status' => GithubPullRequestStatus::Noop->value,
            'pr_url' => null,
            'branch' => 'curlydots/project-a/20260302',
            'changed_files_count' => 0,
        ]);

    $settings = app(ProjectSettingsService::class)->getForProject($project);

    $result = app(TranslationPullRequestService::class)->createForProject(
        project: $project,
        team: $team,
        repository: $settings->github_repository,
        baseBranch: $settings->github_base_branch,
        accessToken: 'github_pat_existing',
        transformerCode: $settings->pr_output_transformer,
    );

    expect($result)->toBe([
        'status' => GithubPullRequestStatus::Noop->value,
        'pr_url' => null,
        'branch' => 'curlydots/project-a/20260302',
        'changed_files_count' => 0,
    ]);
});

test('pull request service blocks duplicate pull request exports briefly', function (): void {
    Cache::flush();

    $team = Team::factory()->create(['slug' => 'team-a']);
    $project = Project::factory()->create([
        'team_id' => $team->id,
        'slug' => 'project-a',
    ]);

    seed_pull_request_project_settings($project);

    $this->mock(SandboxPullRequestFunctionService::class)
        ->shouldReceive('execute')
        ->twice()
        ->andReturn([
            ['filename' => 'translations/en.json', 'content' => '{}'],
        ]);

    $this->mock(GithubPullRequestService::class)
        ->shouldReceive('createPullRequest')
        ->once()
        ->andReturn([
            'status' => GithubPullRequestStatus::Created->value,
            'pr_url' => 'https://github.com/octo/example/pull/123',
            'branch' => 'curlydots/project-a/20260302',
            'changed_files_count' => 1,
        ]);

    $settings = app(ProjectSettingsService::class)->getForProject($project);

    $result = app(TranslationPullRequestService::class)->createForProject(
        project: $project,
        team: $team,
        repository: $settings->github_repository,
        baseBranch: $settings->github_base_branch,
        accessToken: 'github_pat_existing',
        transformerCode: $settings->pr_output_transformer,
    );

    expect($result['status'])->toBe(GithubPullRequestStatus::Created->value);

    expect(fn (): array => app(TranslationPullRequestService::class)->createForProject(
        project: $project,
        team: $team,
        repository: $settings->github_repository,
        baseBranch: $settings->github_base_branch,
        accessToken: 'github_pat_existing',
        transformerCode: $settings->pr_output_transformer,
    ))
        ->toThrow(RuntimeException::class, 'A matching translation pull request export was already started recently.');
});
