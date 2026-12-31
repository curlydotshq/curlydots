<?php

use App\Models\Project;
use App\Models\ProjectSetting;
use App\Models\Team;
use App\Models\User;
use App\Modules\Projects\Enums\ProjectMode;
use App\Modules\Projects\Services\LanguageTokenService;
use App\Modules\Projects\Services\PullRequestOutputTransformerTemplateService;
use App\Modules\Translations\Jobs\AutotranslateProjectJob;
use App\Modules\Translations\Services\Exports\SandboxExportFunctionService;
use App\Modules\Translations\Services\Exports\SandboxPullRequestFunctionService;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

test('team member can fetch project settings via api', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);

    $project = Project::factory()->create([
        'team_id' => $team->id,
        'slug' => 'my-project',
    ]);

    ProjectSetting::factory()->for($project)->setting('default_language', language_token('en'))->create();
    ProjectSetting::factory()->for($project)->setting('translated_languages', json_encode([language_token('de'), language_token('fr')], JSON_THROW_ON_ERROR))->create();
    ProjectSetting::factory()->for($project)->setting('target_language_rules', json_encode([language_token('de') => 'Formal'], JSON_THROW_ON_ERROR))->create();
    ProjectSetting::factory()->for($project)->setting('translation_rules', 'Rules')->create();
    ProjectSetting::factory()->for($project)->setting('translation_context', 'Context')->create();
    ProjectSetting::factory()->for($project)->setting('cdn_output_format', 'json')->create();
    ProjectSetting::factory()->for($project)->setting('cdn_output_transformer', '')->create();

    $response = $this->actingAs($user, 'sanctum')->getJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings");

    $response->assertOk();
    $response->assertJsonStructure([
        'data' => [
            'mode',
            'default_language',
            'translated_languages',
            'target_language_rules',
            'translation_rules',
            'translation_context',
            'cdn_output_transformer',
            'github_repository',
            'github_base_branch',
            'automatic_pr_creation',
            'github_access_token',
            'github_access_token_preview',
            'github_webhook_secret',
            'github_webhook_secret_preview',
            'cli_translations_dir',
            'cli_parser_file',
            'cli_extensions',
            'pr_output_transformer',
        ],
        'project' => ['id', 'name', 'slug'],
        'output_transformer_templates' => [
            'pull_request',
        ],
    ]);
    $response->assertJsonPath('data.default_language', language_token('en'));
    expect($response->json('data.target_language_rules'))->toMatchArray([
        language_token('de') => 'Formal',
    ]);
    $response->assertJsonPath('data.cdn_output_transformer', '');
    $response->assertJsonPath('data.mode', ProjectMode::Cdn->value);
    $response->assertJsonPath('data.github_repository', '');
    $response->assertJsonPath('data.github_base_branch', '');
    $response->assertJsonPath('data.automatic_pr_creation', 'never');
    $response->assertJsonPath('data.github_access_token_preview', '');
    $response->assertJsonPath('data.github_webhook_secret_preview', '');
    $response->assertJsonPath('data.cli_translations_dir', 'translations');
    $response->assertJsonPath('data.cli_parser_file', '');
    $response->assertJsonPath('data.cli_extensions', '');
    $response->assertJsonPath('data.pr_output_transformer', '');
    $response->assertJsonPath(
        'output_transformer_templates.pull_request',
        app(PullRequestOutputTransformerTemplateService::class)->template(),
    );
    $response->assertJsonPath('project.slug', 'my-project');
});

test('team member can delete a stored github token without recreating an empty setting', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);

    $project = Project::factory()->create(['team_id' => $team->id]);

    ProjectSetting::factory()->for($project)->setting('default_language', language_token('en'))->create();
    ProjectSetting::factory()->for($project)->setting('translated_languages', json_encode([language_token('de')], JSON_THROW_ON_ERROR))->create();
    ProjectSetting::factory()->for($project)->setting('target_language_rules', json_encode([], JSON_THROW_ON_ERROR))->create();
    ProjectSetting::factory()->for($project)->setting('translation_rules', 'Rules')->create();
    ProjectSetting::factory()->for($project)->setting('translation_context', 'Context')->create();
    ProjectSetting::factory()->for($project)->setting('cdn_output_format', 'json')->create();
    ProjectSetting::factory()->for($project)->setting('cdn_output_transformer', '')->create();
    ProjectSetting::factory()->for($project)->setting('github_access_token', Crypt::encryptString('github_pat_existing'))->create();

    $url = "/api/teams/{$team->slug}/projects/{$project->slug}/settings/github-access-token";

    $response = $this->actingAs($user, 'sanctum')->deleteJson($url);

    $response->assertOk();
    $response->assertJsonPath('data.github_access_token_preview', '');
    $response->assertJsonPath('message', 'GitHub access token deleted successfully.');
    $this->assertDatabaseMissing('project_settings', [
        'project_id' => $project->id,
        'setting_key' => 'github_access_token',
    ]);

    $this->actingAs($user, 'sanctum')->deleteJson($url)->assertOk();

    $this->mock(SandboxExportFunctionService::class)
        ->shouldReceive('execute')
        ->once()
        ->andReturn([]);

    $this->actingAs($user, 'sanctum')->putJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings", [
        'mode' => ProjectMode::Cdn->value,
        'default_language' => language_token('en'),
        'translated_languages' => [language_token('de')],
        'target_language_rules' => [language_token('de') => ''],
        'translation_rules' => 'Rules',
        'translation_context' => 'Context',
        'cdn_output_transformer' => 'function getOutputFiles() { return []; }',
    ])->assertOk();

    $this->assertDatabaseMissing('project_settings', [
        'project_id' => $project->id,
        'setting_key' => 'github_access_token',
    ]);
    $this->assertDatabaseMissing('project_settings', [
        'project_id' => $project->id,
        'setting_key' => 'github_webhook_secret',
    ]);
});

test('project settings endpoint requires authentication', function () {
    $team = Team::factory()->create(['slug' => 'my-team']);
    $project = Project::factory()->create(['team_id' => $team->id, 'slug' => 'my-project']);

    $response = $this->getJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings");

    $response->assertUnauthorized();
});

test('non member receives 403 for project settings endpoint', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create(['slug' => 'my-team']);
    $project = Project::factory()->create(['team_id' => $team->id, 'slug' => 'my-project']);

    $response = $this->actingAs($user, 'sanctum')->getJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings");

    $response->assertForbidden();
});

test('project settings endpoint returns 404 when project does not belong to team', function () {
    $user = User::factory()->create();

    $team = Team::factory()->create(['slug' => 'team-a']);
    $team->users()->attach($user->id, ['role' => 'owner']);

    $otherTeam = Team::factory()->create(['slug' => 'team-b']);
    $project = Project::factory()->create(['team_id' => $otherTeam->id, 'slug' => 'other-project']);

    $response = $this->actingAs($user, 'sanctum')->getJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings");

    $response->assertNotFound();
});

test('project settings endpoint returns 422 when settings are incomplete', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);

    $project = Project::factory()->create(['team_id' => $team->id]);

    ProjectSetting::factory()->for($project)->setting('default_language', 'en')->create();

    $response = $this->actingAs($user, 'sanctum')->getJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings");

    $response->assertUnprocessable();
    $response->assertJsonPath('message', 'Project settings are incomplete.');
});

test('team member can update project settings via api', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);

    $project = Project::factory()->create(['team_id' => $team->id]);

    ProjectSetting::factory()->for($project)->setting('default_language', language_token('en'))->create();
    ProjectSetting::factory()->for($project)->setting('translated_languages', json_encode([language_token('de'), language_token('fr')], JSON_THROW_ON_ERROR))->create();
    ProjectSetting::factory()->for($project)->setting('target_language_rules', json_encode([language_token('de') => 'Formal'], JSON_THROW_ON_ERROR))->create();
    ProjectSetting::factory()->for($project)->setting('translation_rules', 'Rules')->create();
    ProjectSetting::factory()->for($project)->setting('translation_context', 'Context')->create();
    ProjectSetting::factory()->for($project)->setting('cdn_output_format', 'json')->create();
    ProjectSetting::factory()->for($project)->setting('cdn_output_transformer', '')->create();

    $this->mock(SandboxExportFunctionService::class)
        ->shouldReceive('execute')
        ->once()
        ->andReturn([]);

    $transformer = <<<'TS'
function getOutputFiles(
  translationData: Record<string, string>,
  outputLanguage: string,
): { filename: string; content: string }[] {
  return [{
    filename: `translations/${outputLanguage}.json`,
    content: JSON.stringify(translationData),
  }];
}
TS;

    $payload = [
        'mode' => ProjectMode::Cdn->value,
        'default_language' => language_token('en'),
        'translated_languages' => [language_token('de')],
        'target_language_rules' => [language_token('de') => 'Updated rules'],
        'translation_rules' => 'New rules',
        'translation_context' => 'New context',
        'cdn_output_transformer' => $transformer,
    ];

    $response = $this->actingAs($user, 'sanctum')->putJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings", $payload);

    $response->assertOk();
    $response->assertJsonStructure([
        'data' => [
            'mode',
            'default_language',
            'translated_languages',
            'target_language_rules',
            'translation_rules',
            'translation_context',
            'cdn_output_transformer',
            'github_repository',
            'github_base_branch',
            'automatic_pr_creation',
            'github_access_token',
            'github_access_token_preview',
            'github_webhook_secret',
            'github_webhook_secret_preview',
            'cli_translations_dir',
            'cli_parser_file',
            'cli_extensions',
            'pr_output_transformer',
        ],
        'project' => ['id', 'name', 'slug'],
        'output_transformer_templates' => [
            'pull_request',
        ],
        'message',
    ]);
    $response->assertJsonPath('data.cdn_output_transformer', $transformer);
    $response->assertJsonPath('data.automatic_pr_creation', 'never');
    $response->assertJsonPath('data.cli_translations_dir', 'translations');
    $response->assertJsonPath(
        'output_transformer_templates.pull_request',
        app(PullRequestOutputTransformerTemplateService::class)->template(),
    );

    $this->assertDatabaseHas('project_settings', [
        'project_id' => $project->id,
        'setting_key' => 'target_language_rules',
        'setting_value' => json_encode([language_token('de') => 'Updated rules'], JSON_THROW_ON_ERROR),
    ]);

    $this->assertDatabaseHas('project_settings', [
        'project_id' => $project->id,
        'setting_key' => 'cdn_output_transformer',
        'setting_value' => $transformer,
    ]);
});

test('settings updates queue translations only for newly added targets', function (array $targets, array $added) {
    Queue::fake();

    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create(['team_id' => $team->id]);

    ProjectSetting::factory()->for($project)->setting('default_language', 'en')->create();
    ProjectSetting::factory()->for($project)->setting('translated_languages', '["de","fr"]')->create();
    ProjectSetting::factory()->for($project)->setting('target_language_rules', '[]')->create();
    ProjectSetting::factory()->for($project)->setting('translation_rules', 'Rules')->create();
    ProjectSetting::factory()->for($project)->setting('translation_context', 'Context')->create();
    ProjectSetting::factory()->for($project)->setting('cdn_output_format', 'json')->create();

    $this->actingAs($user, 'sanctum')->putJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings", [
        'default_language' => language_token('en'),
        'translated_languages' => array_map('language_token', $targets),
        'translation_rules' => 'Updated rules',
        'translation_context' => 'Context',
        'cdn_output_format' => 'json',
    ])->assertOk();

    if ($added === []) {
        Queue::assertNotPushed(AutotranslateProjectJob::class);

        return;
    }

    Queue::assertPushed(AutotranslateProjectJob::class, 1);
    Queue::assertPushed(AutotranslateProjectJob::class, fn (AutotranslateProjectJob $job): bool => $job->projectId === $project->id
        && $job->onlyLanguages === array_map('language_token', $added)
        && $job->includeRecentKeys
    );
})->with([
    'added languages' => [['de', 'es', 'fr', 'it'], ['es', 'it']],
    'edited rules' => [['de', 'fr'], []],
    'reordered languages' => [['fr', 'de'], []],
    'removed language' => [['de'], []],
]);

test('update project settings validates payload', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);

    $project = Project::factory()->create(['team_id' => $team->id]);

    $response = $this->actingAs($user, 'sanctum')->putJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings", [
        'mode' => ProjectMode::Cdn->value,
        'default_language' => language_token('en'),
        'translated_languages' => [language_token('en'), language_token('en')],
        'target_language_rules' => [language_token('es') => 'Unknown'],
        'translation_rules' => '',
        'translation_context' => '',
    ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors([
        'translated_languages.1',
        'translation_rules',
        'translation_context',
    ]);
    expect(
        collect(array_keys($response->json('errors', [])))
            ->contains(static fn (string $key): bool => str_starts_with($key, 'target_language_rules.'))
    )->toBeTrue();
});

test('update project settings allows empty target language rules', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);

    $project = Project::factory()->create(['team_id' => $team->id]);

    $this->mock(SandboxExportFunctionService::class)
        ->shouldNotReceive('execute');

    $response = $this->actingAs($user, 'sanctum')->putJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings", [
        'mode' => ProjectMode::Cdn->value,
        'default_language' => language_token('en'),
        'translated_languages' => [language_token('de')],
        'target_language_rules' => [language_token('de') => ''],
        'translation_rules' => 'Rules',
        'translation_context' => 'Context',
        'cdn_output_transformer' => '',
    ]);

    $response->assertOk();
    expect($response->json('data.target_language_rules'))->toMatchArray([
        language_token('de') => '',
    ]);
    $response->assertJsonPath(
        'data.cdn_output_transformer',
        '',
    );
});

test('update project settings allows empty cdn output transformer in cdn mode', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);

    $project = Project::factory()->create(['team_id' => $team->id]);

    $this->mock(SandboxExportFunctionService::class)
        ->shouldNotReceive('execute');

    $response = $this->actingAs($user, 'sanctum')->putJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings", [
        'mode' => ProjectMode::Cdn->value,
        'default_language' => language_token('en'),
        'translated_languages' => [language_token('de')],
        'target_language_rules' => [language_token('de') => ''],
        'translation_rules' => 'Rules',
        'translation_context' => 'Context',
        'cdn_output_transformer' => '',
    ]);

    $response->assertOk();
    $response->assertJsonPath('data.cdn_output_format', 'json');
    $response->assertJsonPath('data.cdn_output_transformer', '');
});

test('update project settings validates cdn output transformer runtime', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);

    $project = Project::factory()->create(['team_id' => $team->id]);

    $this->mock(SandboxExportFunctionService::class)
        ->shouldReceive('execute')
        ->once()
        ->andThrow(new RuntimeException('CDN output transformer execution failed: Imports are not allowed.'));

    $response = $this->actingAs($user, 'sanctum')->putJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings", [
        'mode' => ProjectMode::Cdn->value,
        'default_language' => language_token('en'),
        'translated_languages' => [language_token('de')],
        'target_language_rules' => [language_token('de') => ''],
        'translation_rules' => 'Rules',
        'translation_context' => 'Context',
        'cdn_output_transformer' => 'function getOutputFiles() { return []; }',
    ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['cdn_output_transformer']);
});

test('update project settings accepts long cdn output transformer values', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);

    $project = Project::factory()->create(['team_id' => $team->id]);

    $this->mock(SandboxExportFunctionService::class)
        ->shouldReceive('execute')
        ->once()
        ->andReturn([]);

    $transformer = "function getOutputFiles() { return [{ filename: 'translations/en.json', content: '".str_repeat('x', 17000)."' }]; }";

    $response = $this->actingAs($user, 'sanctum')->putJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings", [
        'mode' => ProjectMode::Cdn->value,
        'default_language' => language_token('en'),
        'translated_languages' => [language_token('de')],
        'target_language_rules' => [language_token('de') => ''],
        'translation_rules' => 'Rules',
        'translation_context' => 'Context',
        'cdn_output_transformer' => $transformer,
    ]);

    $response->assertOk();
    $response->assertJsonPath('data.cdn_output_transformer', $transformer);

    $this->assertDatabaseHas('project_settings', [
        'project_id' => $project->id,
        'setting_key' => 'cdn_output_transformer',
        'setting_value' => $transformer,
    ]);
});

test('update project settings returns 422 for invalid language tokens', function (array $invalidFields, string $attribute): void {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->for($team)->create();

    $this->actingAs($user, 'sanctum')->putJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings", [
        'mode' => ProjectMode::Cdn->value,
        'default_language' => language_token('en'),
        'translated_languages' => [language_token('de')],
        'translation_rules' => 'Rules',
        'translation_context' => 'Context',
        'cdn_output_transformer' => '',
        ...$invalidFields,
    ])->assertUnprocessable()->assertJsonValidationErrors($attribute);
})->with([
    'default language' => [['default_language' => '{"l":"de","f":"loud"}'], 'default_language'],
    'translated language' => [['translated_languages' => ['{"l":"de","f":"loud"}']], 'translated_languages.0'],
    'named translated language' => [['translated_languages' => ['example' => '{"l":"de","f":"loud"}']], 'translated_languages.example'],
    'language rule' => [['target_language_rules' => ['{"l":"de","f":"loud"}' => 'Rule']], 'target_language_rules.{"l":"de","f":"loud"}'],
]);

test('team member can update project settings to pull request mode without re-entering token', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);

    $project = Project::factory()->create(['team_id' => $team->id]);

    ProjectSetting::factory()->for($project)->setting('default_language', language_token('en'))->create();
    ProjectSetting::factory()->for($project)->setting('translated_languages', json_encode([language_token('de')], JSON_THROW_ON_ERROR))->create();
    ProjectSetting::factory()->for($project)->setting('target_language_rules', json_encode([], JSON_THROW_ON_ERROR))->create();
    ProjectSetting::factory()->for($project)->setting('translation_rules', 'Rules')->create();
    ProjectSetting::factory()->for($project)->setting('translation_context', 'Context')->create();
    ProjectSetting::factory()->for($project)->setting('cdn_output_format', 'json')->create();
    ProjectSetting::factory()->for($project)->setting('cdn_output_transformer', '')->create();
    ProjectSetting::factory()->for($project)->setting('github_access_token', Crypt::encryptString('github_pat_existing'))->create();
    ProjectSetting::factory()->for($project)->setting('github_webhook_secret', Crypt::encryptString('existing-webhook-secret'))->create();

    $this->mock(SandboxPullRequestFunctionService::class)
        ->shouldReceive('execute')
        ->once()
        ->withArgs(function (string $transformerCode, array $translationsByLanguage, array $metadata) use ($project, $team): bool {
            expect($transformerCode)->toContain('function getPullRequestFiles');
            expect($translationsByLanguage)->toBe([
                'en' => [
                    'sample.key' => 'Sample value',
                ],
                'de' => [
                    'sample.key' => 'Sample value',
                ],
            ]);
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
            [
                'filename' => 'translations/en.json',
                'content' => '{}',
            ],
        ]);

    $transformer = <<<'TS'
function getPullRequestFiles(
  translationsByLanguage: Record<string, Record<string, string>>,
  metadata: Record<string, unknown>,
): { filename: string; content: string }[] {
  return [{
    filename: 'translations/en.json',
    content: JSON.stringify(translationsByLanguage.en ?? {}),
  }];
}
TS;

    $response = $this->actingAs($user, 'sanctum')->putJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings", [
        'mode' => ProjectMode::PullRequest->value,
        'default_language' => language_token('en'),
        'translated_languages' => [language_token('de')],
        'target_language_rules' => [language_token('de') => ''],
        'translation_rules' => 'Rules',
        'translation_context' => 'Context',
        'github_repository' => 'octo/example',
        'github_base_branch' => 'main',
        'automatic_pr_creation' => 'merge_main_branch',
        'cli_translations_dir' => 'resources/lang',
        'cli_parser_file' => 'tools/curlydots-parser.ts',
        'cli_extensions' => 'ts,tsx,vue',
        'pr_output_transformer' => $transformer,
    ]);

    $response->assertOk();
    $response->assertJsonPath('data.mode', ProjectMode::PullRequest->value);
    $response->assertJsonPath('data.github_repository', 'octo/example');
    $response->assertJsonPath('data.github_base_branch', 'main');
    $response->assertJsonPath('data.automatic_pr_creation', 'merge_main_branch');
    $response->assertJsonPath('data.github_access_token_preview', 'g**********g');
    $response->assertJsonPath('data.github_webhook_secret_preview', 'e**********t');
    $response->assertJsonPath('data.cli_translations_dir', 'resources/lang');
    $response->assertJsonPath('data.cli_parser_file', 'tools/curlydots-parser.ts');
    $response->assertJsonPath('data.cli_extensions', 'ts,tsx,vue');
    $response->assertJsonPath('data.pr_output_transformer', $transformer);
});

test('update project settings rejects invalid automatic pr creation value', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);

    $project = Project::factory()->create(['team_id' => $team->id]);

    $response = $this->actingAs($user, 'sanctum')->putJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings", [
        'mode' => ProjectMode::PullRequest->value,
        'default_language' => language_token('en'),
        'translated_languages' => [language_token('de')],
        'target_language_rules' => [language_token('de') => ''],
        'translation_rules' => 'Rules',
        'translation_context' => 'Context',
        'github_repository' => 'octo/example',
        'github_base_branch' => 'main',
        'automatic_pr_creation' => 'always',
        'github_access_token' => 'github_pat_test_123',
        'pr_output_transformer' => 'function getPullRequestFiles() { return []; }',
    ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['automatic_pr_creation']);
    $response->assertJsonPath(
        'errors.automatic_pr_creation.0',
        'Choose "Manual" or "Automatic" for PR creation.',
    );
});

test('update project settings rejects translation paths outside the repository checkout', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);

    $project = Project::factory()->create(['team_id' => $team->id]);

    $response = $this->actingAs($user, 'sanctum')->putJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings", [
        'mode' => ProjectMode::PullRequest->value,
        'default_language' => language_token('en'),
        'translated_languages' => [language_token('de')],
        'target_language_rules' => [language_token('de') => ''],
        'translation_rules' => 'Rules',
        'translation_context' => 'Context',
        'github_repository' => 'octo/example',
        'github_base_branch' => 'main',
        'github_access_token' => 'github_pat_test_123',
        'cli_translations_dir' => '../resources/lang',
        'cli_parser_file' => 'C:\\tmp\\parser.ts',
    ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['cli_translations_dir', 'cli_parser_file']);
});

test('update project settings requires webhook secret when automatic pr creation is enabled', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);

    $project = Project::factory()->create(['team_id' => $team->id]);

    ProjectSetting::factory()->for($project)->setting('github_access_token', Crypt::encryptString('github_pat_existing'))->create();

    $this->mock(SandboxPullRequestFunctionService::class)
        ->shouldNotReceive('execute');

    $response = $this->actingAs($user, 'sanctum')->putJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings", [
        'mode' => ProjectMode::PullRequest->value,
        'default_language' => language_token('en'),
        'translated_languages' => [language_token('de')],
        'target_language_rules' => [language_token('de') => ''],
        'translation_rules' => 'Rules',
        'translation_context' => 'Context',
        'github_repository' => 'octo/example',
        'github_base_branch' => 'main',
        'automatic_pr_creation' => 'merge_main_branch',
        'pr_output_transformer' => 'function getPullRequestFiles() { return []; }',
    ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['github_webhook_secret']);
});

test('update project settings does not normalize automatic pr creation values', function () {
    $this->withoutMiddleware(TrimStrings::class);

    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);

    $project = Project::factory()->create(['team_id' => $team->id]);

    $this->mock(SandboxPullRequestFunctionService::class)
        ->shouldNotReceive('execute');

    $response = $this->actingAs($user, 'sanctum')->putJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings", [
        'mode' => ProjectMode::PullRequest->value,
        'default_language' => language_token('en'),
        'translated_languages' => [language_token('de')],
        'target_language_rules' => [language_token('de') => ''],
        'translation_rules' => 'Rules',
        'translation_context' => 'Context',
        'github_repository' => 'octo/example',
        'github_base_branch' => 'main',
        'automatic_pr_creation' => ' merge_main_branch ',
        'github_access_token' => 'github_pat_test_123',
        'pr_output_transformer' => 'function getPullRequestFiles() { return []; }',
    ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['automatic_pr_creation']);
});

test('team member can update project settings to pull request mode with default transformer', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);

    $project = Project::factory()->create(['team_id' => $team->id]);

    ProjectSetting::factory()->for($project)->setting('default_language', language_token('en'))->create();
    ProjectSetting::factory()->for($project)->setting('translated_languages', json_encode([language_token('de')], JSON_THROW_ON_ERROR))->create();
    ProjectSetting::factory()->for($project)->setting('target_language_rules', json_encode([], JSON_THROW_ON_ERROR))->create();
    ProjectSetting::factory()->for($project)->setting('translation_rules', 'Rules')->create();
    ProjectSetting::factory()->for($project)->setting('translation_context', 'Context')->create();
    ProjectSetting::factory()->for($project)->setting('cdn_output_format', 'json')->create();
    ProjectSetting::factory()->for($project)->setting('cdn_output_transformer', '')->create();
    ProjectSetting::factory()->for($project)->setting('github_access_token', Crypt::encryptString('github_pat_existing'))->create();

    $this->mock(SandboxPullRequestFunctionService::class)
        ->shouldNotReceive('execute');

    $response = $this->actingAs($user, 'sanctum')->putJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings", [
        'mode' => ProjectMode::PullRequest->value,
        'default_language' => language_token('en'),
        'translated_languages' => [language_token('de')],
        'target_language_rules' => [language_token('de') => ''],
        'translation_rules' => 'Rules',
        'translation_context' => 'Context',
        'github_repository' => 'octo/example',
        'github_base_branch' => 'main',
    ]);

    $response->assertOk();
    $response->assertJsonPath(
        'data.pr_output_transformer',
        app(PullRequestOutputTransformerTemplateService::class)->template(),
    );
});

test('update project settings accepts long pull request output transformer', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);

    $project = Project::factory()->create(['team_id' => $team->id]);

    ProjectSetting::factory()->for($project)->setting('default_language', language_token('en'))->create();
    ProjectSetting::factory()->for($project)->setting('translated_languages', json_encode([language_token('de')], JSON_THROW_ON_ERROR))->create();
    ProjectSetting::factory()->for($project)->setting('target_language_rules', json_encode([], JSON_THROW_ON_ERROR))->create();
    ProjectSetting::factory()->for($project)->setting('translation_rules', 'Rules')->create();
    ProjectSetting::factory()->for($project)->setting('translation_context', 'Context')->create();
    ProjectSetting::factory()->for($project)->setting('cdn_output_format', 'json')->create();
    ProjectSetting::factory()->for($project)->setting('cdn_output_transformer', '')->create();
    ProjectSetting::factory()->for($project)->setting('github_access_token', Crypt::encryptString('github_pat_existing'))->create();

    $this->mock(SandboxPullRequestFunctionService::class)
        ->shouldReceive('execute')
        ->once()
        ->andReturn([
            [
                'filename' => 'translations/en.json',
                'content' => '{}',
            ],
        ]);

    $transformer = "function getPullRequestFiles(translationsByLanguage, metadata) { const padding = '".str_repeat('x', 17000)."'; return [{ filename: 'translations/en.json', content: JSON.stringify({ translations: translationsByLanguage.en ?? {}, project: metadata.project ?? null, paddingLength: padding.length }) }]; }";

    $response = $this->actingAs($user, 'sanctum')->putJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings", [
        'mode' => ProjectMode::PullRequest->value,
        'default_language' => language_token('en'),
        'translated_languages' => [language_token('de')],
        'target_language_rules' => [language_token('de') => ''],
        'translation_rules' => 'Rules',
        'translation_context' => 'Context',
        'github_repository' => 'octo/example',
        'github_base_branch' => 'main',
        'pr_output_transformer' => $transformer,
    ]);

    $response->assertOk();
    $response->assertJsonPath('data.pr_output_transformer', $transformer);

    $this->assertDatabaseHas('project_settings', [
        'project_id' => $project->id,
        'setting_key' => 'pr_output_transformer',
        'setting_value' => $transformer,
    ]);
});

test('updating project settings to pull request mode requires github access token when no token exists', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);

    $project = Project::factory()->create(['team_id' => $team->id]);

    $this->mock(SandboxPullRequestFunctionService::class)
        ->shouldNotReceive('execute');

    $response = $this->actingAs($user, 'sanctum')->putJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings", [
        'mode' => ProjectMode::PullRequest->value,
        'default_language' => language_token('en'),
        'translated_languages' => [language_token('de')],
        'target_language_rules' => [language_token('de') => ''],
        'translation_rules' => 'Rules',
        'translation_context' => 'Context',
        'github_repository' => 'octo/example',
        'github_base_branch' => 'main',
        'pr_output_transformer' => 'function getPullRequestFiles() { return []; }',
    ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['github_access_token']);
});

test('update project settings rejects stringified mode values', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);

    $project = Project::factory()->create(['team_id' => $team->id]);

    $response = $this->actingAs($user, 'sanctum')->putJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings", [
        'mode' => '2',
        'default_language' => language_token('en'),
        'translated_languages' => [language_token('de')],
        'target_language_rules' => [language_token('de') => ''],
        'translation_rules' => 'Rules',
        'translation_context' => 'Context',
    ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['mode']);
});

test('update project settings preserves existing pull request mode when mode is omitted', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);

    $project = Project::factory()->create(['team_id' => $team->id]);
    ProjectSetting::factory()->for($project)->setting('mode', (string) ProjectMode::PullRequest->value)->create();
    ProjectSetting::factory()->for($project)->setting('default_language', language_token('en'))->create();
    ProjectSetting::factory()->for($project)->setting('translated_languages', json_encode([language_token('de')]))->create();
    ProjectSetting::factory()->for($project)->setting('target_language_rules', json_encode([]))->create();
    ProjectSetting::factory()->for($project)->setting('translation_rules', 'Old rules')->create();
    ProjectSetting::factory()->for($project)->setting('translation_context', 'Old context')->create();
    ProjectSetting::factory()->for($project)->setting('cdn_output_format', 'json')->create();
    ProjectSetting::factory()->for($project)->setting('github_repository', 'octo/example')->create();
    ProjectSetting::factory()->for($project)->setting('github_base_branch', 'main')->create();

    $response = $this->actingAs($user, 'sanctum')->putJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings", [
        'default_language' => language_token('en'),
        'translated_languages' => [language_token('de')],
        'target_language_rules' => [language_token('de') => ''],
        'translation_rules' => 'Rules',
        'translation_context' => 'Context',
    ]);

    $response->assertOk();
    $response->assertJsonPath('data.mode', ProjectMode::PullRequest->value);
    $response->assertJsonPath('data.github_repository', 'octo/example');
    $response->assertJsonPath('data.github_base_branch', 'main');
});

test('update project settings rejects translated languages including default language', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);

    $project = Project::factory()->create(['team_id' => $team->id]);

    $response = $this->actingAs($user, 'sanctum')->putJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings", [
        'mode' => ProjectMode::Cdn->value,
        'default_language' => language_token('en'),
        'translated_languages' => [language_token('en'), language_token('de')],
        'translation_rules' => 'Rules',
        'translation_context' => 'Context',
    ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['translated_languages']);
});

test('update project settings allows same base language with different formalities', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);

    $project = Project::factory()->create(['team_id' => $team->id]);

    $formalEnglish = language_token('en', 'formal');
    $informalEnglish = language_token('en', 'informal');

    $this->mock(SandboxExportFunctionService::class)
        ->shouldNotReceive('execute');

    $response = $this->actingAs($user, 'sanctum')->putJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings", [
        'mode' => ProjectMode::Cdn->value,
        'default_language' => language_token('en'),
        'translated_languages' => [$formalEnglish, $informalEnglish],
        'target_language_rules' => [
            $formalEnglish => 'Use very polite wording.',
            $informalEnglish => 'Use conversational wording.',
        ],
        'translation_rules' => 'Rules',
        'translation_context' => 'Context',
        'cdn_output_transformer' => '',
    ]);

    $response->assertOk();
    $response->assertJsonPath('data.translated_languages.0', $formalEnglish);
    $response->assertJsonPath('data.translated_languages.1', $informalEnglish);
});

test('update project settings preserves custom language text without validation normalization', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);

    $project = Project::factory()->create(['team_id' => $team->id]);

    $customLanguageToken = app(LanguageTokenService::class)
        ->fromCustomInput("Klingon (Qo'noS)", null);

    $this->mock(SandboxExportFunctionService::class)
        ->shouldNotReceive('execute');

    $response = $this->actingAs($user, 'sanctum')->putJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings", [
        'mode' => ProjectMode::Cdn->value,
        'default_language' => language_token('en'),
        'translated_languages' => [$customLanguageToken],
        'target_language_rules' => [$customLanguageToken => ''],
        'translation_rules' => 'Rules',
        'translation_context' => 'Context',
        'cdn_output_transformer' => '',
    ]);

    $response->assertOk();
    $response->assertJsonPath('data.translated_languages.0', $customLanguageToken);

    $this->assertDatabaseHas('project_settings', [
        'project_id' => $project->id,
        'setting_key' => 'translated_languages',
        'setting_value' => json_encode([$customLanguageToken], JSON_THROW_ON_ERROR),
    ]);
});

test('update project settings without mode validates pr output transformer for pull request mode projects', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);

    $project = Project::factory()->create(['team_id' => $team->id]);
    ProjectSetting::factory()->for($project)->setting('mode', (string) ProjectMode::PullRequest->value)->create();
    ProjectSetting::factory()->for($project)->setting('default_language', language_token('en'))->create();
    ProjectSetting::factory()->for($project)->setting('translated_languages', json_encode([language_token('de')]))->create();
    ProjectSetting::factory()->for($project)->setting('target_language_rules', json_encode([]))->create();
    ProjectSetting::factory()->for($project)->setting('translation_rules', 'Old rules')->create();
    ProjectSetting::factory()->for($project)->setting('translation_context', 'Old context')->create();
    ProjectSetting::factory()->for($project)->setting('cdn_output_format', 'json')->create();
    ProjectSetting::factory()->for($project)->setting('github_repository', 'octo/example')->create();
    ProjectSetting::factory()->for($project)->setting('github_base_branch', 'main')->create();

    $this->mock(SandboxExportFunctionService::class)
        ->shouldNotReceive('execute');

    $this->mock(SandboxPullRequestFunctionService::class)
        ->shouldReceive('execute')
        ->once()
        ->andThrow(new RuntimeException('Invalid PR transformer syntax'));

    $response = $this->actingAs($user, 'sanctum')->putJson("/api/teams/{$team->slug}/projects/{$project->slug}/settings", [
        'default_language' => language_token('en'),
        'translated_languages' => [language_token('de')],
        'target_language_rules' => [language_token('de') => ''],
        'translation_rules' => 'Rules',
        'translation_context' => 'Context',
        'pr_output_transformer' => 'function getPullRequestFiles() { broken(',
    ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['pr_output_transformer']);
});
