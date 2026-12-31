<?php

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Enums\AutomaticPrCreationMode;
use App\Modules\Projects\Enums\ProjectMode;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Enums\TranslationSyncRunStatus;
use App\Modules\Translations\Jobs\BatchTranslateTranslationKeysJob;
use App\Modules\Translations\Jobs\CreateAutomaticTranslationPullRequestJob;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationSyncRun;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

function seed_translation_sync_project_settings(Project $project, array $overrides = []): void
{
    $settings = array_merge([
        'default_language' => language_token('en'),
        'translated_languages' => [language_token('de'), language_token('fr')],
        'target_language_rules' => [],
        'translation_rules' => 'Rules',
        'translation_context' => 'Context',
        'cdn_output_transformer' => '',
        'mode' => ProjectMode::PullRequest->value,
        'github_repository' => 'octo/example',
        'github_base_branch' => 'main',
        'automatic_pr_creation' => AutomaticPrCreationMode::Never->value,
        'github_access_token' => 'github_pat_test_123',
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
        pr_output_transformer: $settings['pr_output_transformer'],
    ));
}

test('team member can start a translation sync run and dispatch batch jobs for new keys', function () {
    Queue::fake();

    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create(['team_id' => $team->id, 'slug' => 'demo']);

    seed_translation_sync_project_settings($project);

    $response = $this->actingAs($user, 'sanctum')->postJson("/api/teams/{$team->slug}/projects/{$project->slug}/translation-sync-runs", [
        'source_language' => 'en',
        'keys' => [
            [
                'key' => 'welcome.title',
                'default_value' => 'Welcome',
                'context' => 'Homepage title',
            ],
            [
                'key' => 'welcome.subtitle',
                'default_value' => 'Hello there',
            ],
        ],
    ]);

    $response->assertAccepted();
    $response->assertJsonPath('data.status', 'processing');
    $response->assertJsonPath('data.imported_keys_count', 2);
    $response->assertJsonPath('data.queued_batches_count', 2);

    $run = TranslationSyncRun::query()->firstOrFail();

    expect($response->json('data.run_id'))->toBe($run->public_id);
    $this->assertDatabaseHas('translation_keys', [
        'project_id' => $project->id,
        'key' => 'welcome.title',
        'context' => 'Homepage title',
    ]);
    $this->assertDatabaseHas('translation_values', [
        'language_code' => language_token('en'),
        'translation_value' => 'Welcome',
        'is_ai_translation' => 0,
    ]);

    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, 2);
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, function (BatchTranslateTranslationKeysJob $job) use ($run): bool {
        return $job->syncRunId === $run->id
            && in_array($job->targetLanguage, [language_token('de'), language_token('fr')], true)
            && count($job->translationKeyIds) === 2;
    });
});

test('translation sync run is marked as failed when initial job dispatch fails', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create(['team_id' => $team->id, 'slug' => 'demo']);

    seed_translation_sync_project_settings($project, [
        'translated_languages' => [language_token('de')],
    ]);

    $dispatcher = Mockery::mock(Dispatcher::class);
    $dispatcher
        ->shouldReceive('dispatch')
        ->once()
        ->andThrow(new RuntimeException('Queue unavailable'));
    $this->app->instance(Dispatcher::class, $dispatcher);

    $response = $this->actingAs($user, 'sanctum')->postJson("/api/teams/{$team->slug}/projects/{$project->slug}/translation-sync-runs", [
        'source_language' => 'en',
        'keys' => [[
            'key' => 'welcome.title',
            'default_value' => 'Welcome',
        ]],
    ]);

    $response->assertInternalServerError();

    $run = TranslationSyncRun::query()->firstOrFail();
    expect($run->status)->toBe(TranslationSyncRunStatus::Failed->value)
        ->and($run->pending_batch_jobs)->toBe(0)
        ->and($run->failure_reason)->toBe('Queue unavailable');
});

test('translation sync run is marked as failed when importing values fails', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create(['team_id' => $team->id, 'slug' => 'demo']);

    seed_translation_sync_project_settings($project, [
        'translated_languages' => [language_token('de')],
    ]);

    $translationValueRepository = Mockery::mock(TranslationValueRepository::class);
    $translationValueRepository
        ->shouldReceive('getLatestValuesForKeysByLanguage')
        ->once()
        ->andReturn(collect());
    $translationValueRepository
        ->shouldReceive('createNextVersions')
        ->once()
        ->andThrow(new RuntimeException('Import unavailable'));
    $this->app->instance(TranslationValueRepository::class, $translationValueRepository);

    $response = $this->actingAs($user, 'sanctum')->postJson("/api/teams/{$team->slug}/projects/{$project->slug}/translation-sync-runs", [
        'source_language' => 'en',
        'keys' => [[
            'key' => 'welcome.title',
            'default_value' => 'Welcome',
        ]],
    ]);

    $response->assertInternalServerError();

    $run = TranslationSyncRun::query()->firstOrFail();
    expect($run->status)->toBe(TranslationSyncRunStatus::Failed->value)
        ->and($run->pending_batch_jobs)->toBe(0)
        ->and($run->failure_reason)->toBe('Import unavailable')
        ->and(TranslationKey::query()->count())->toBe(0)
        ->and(TranslationValue::query()->count())->toBe(0);
});

test('translation sync run rejects a source language that does not match the project default', function () {
    Queue::fake();

    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create(['team_id' => $team->id, 'slug' => 'demo']);

    seed_translation_sync_project_settings($project);

    $response = $this->actingAs($user, 'sanctum')->postJson("/api/teams/{$team->slug}/projects/{$project->slug}/translation-sync-runs", [
        'source_language' => 'de',
        'keys' => [[
            'key' => 'welcome.title',
            'default_value' => 'Willkommen',
        ]],
    ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['source_language']);
    expect(TranslationSyncRun::query()->count())->toBe(0)
        ->and(TranslationKey::query()->count())->toBe(0)
        ->and(TranslationValue::query()->count())->toBe(0);

    Queue::assertNothingPushed();
});

test('translation sync run requeues translations when default values change', function () {
    Queue::fake();

    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create(['team_id' => $team->id, 'slug' => 'demo']);

    seed_translation_sync_project_settings($project, [
        'translated_languages' => [language_token('de')],
    ]);

    $translationKey = TranslationKey::factory()->create([
        'project_id' => $project->id,
        'key' => 'welcome.title',
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Old title',
        'version' => 1,
    ]);
    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('de'),
        'translation_value' => 'Alter Titel',
        'version' => 1,
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson("/api/teams/{$team->slug}/projects/{$project->slug}/translation-sync-runs", [
        'source_language' => 'en',
        'keys' => [
            [
                'key' => 'welcome.title',
                'default_value' => 'New title',
            ],
        ],
    ]);

    $response->assertAccepted();
    $response->assertJsonPath('data.queued_batches_count', 1);

    $this->assertDatabaseHas('translation_values', [
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'New title',
        'version' => 2,
        'is_ai_translation' => 0,
    ]);

    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, function (BatchTranslateTranslationKeysJob $job) use ($translationKey): bool {
        return $job->translationKeyIds === [$translationKey->id]
            && $job->targetLanguage === language_token('de')
            && $job->syncRunId !== null;
    });
});

test('translation sync run completes immediately without dispatching jobs when defaults are unchanged', function () {
    Queue::fake();

    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create(['team_id' => $team->id, 'slug' => 'demo']);

    seed_translation_sync_project_settings($project, [
        'automatic_pr_creation' => AutomaticPrCreationMode::MergeMainBranch->value,
    ]);

    $translationKey = TranslationKey::factory()->create([
        'project_id' => $project->id,
        'key' => 'welcome.title',
    ]);
    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Welcome',
        'version' => 1,
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson("/api/teams/{$team->slug}/projects/{$project->slug}/translation-sync-runs", [
        'source_language' => 'en',
        'keys' => [
            [
                'key' => 'welcome.title',
                'default_value' => 'Welcome',
            ],
        ],
    ]);

    $response->assertAccepted();
    $response->assertJsonPath('data.status', 'completed');
    $response->assertJsonPath('data.queued_batches_count', 0);

    $run = TranslationSyncRun::query()->firstOrFail();
    expect($run->status)->toBe('completed')
        ->and($run->changed_keys_count)->toBe(0);

    Queue::assertNotPushed(BatchTranslateTranslationKeysJob::class);
    Queue::assertNotPushed(CreateAutomaticTranslationPullRequestJob::class);
});

test('translation sync run replays return the original run without duplicating work', function () {
    Queue::fake();

    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create(['team_id' => $team->id, 'slug' => 'demo']);

    seed_translation_sync_project_settings($project, [
        'translated_languages' => [language_token('de')],
    ]);

    $keys = [
        [
            'key' => 'welcome.title',
            'default_value' => 'Welcome',
        ],
        [
            'key' => 'welcome.subtitle',
            'default_value' => 'Hello there',
            'context' => 'Homepage subtitle',
        ],
    ];

    $firstResponse = $this->actingAs($user, 'sanctum')
        ->withHeader('Idempotency-Key', 'github-delivery-123')
        ->postJson("/api/teams/{$team->slug}/projects/{$project->slug}/translation-sync-runs", [
            'source_language' => 'en',
            'keys' => $keys,
        ]);

    $replayResponse = $this->actingAs($user, 'sanctum')
        ->withHeader('Idempotency-Key', 'github-delivery-123')
        ->postJson("/api/teams/{$team->slug}/projects/{$project->slug}/translation-sync-runs", [
            'source_language' => 'en',
            'keys' => array_reverse($keys),
        ]);

    $firstResponse->assertAccepted();
    $replayResponse->assertAccepted();
    expect($replayResponse->json('data.run_id'))->toBe($firstResponse->json('data.run_id'))
        ->and(TranslationSyncRun::query()->count())->toBe(1)
        ->and(TranslationValue::query()->count())->toBe(2);

    $run = TranslationSyncRun::query()->firstOrFail();
    expect($run->idempotency_key)->toBe('github-delivery-123')
        ->and($run->request_hash)->toMatch('/^[a-f0-9]{64}$/');

    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, 1);
});

test('translation sync run rejects an idempotency key reused with a different payload', function () {
    Queue::fake();

    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create(['team_id' => $team->id, 'slug' => 'demo']);

    seed_translation_sync_project_settings($project, [
        'translated_languages' => [language_token('de')],
    ]);

    $firstResponse = $this->actingAs($user, 'sanctum')
        ->withHeader('Idempotency-Key', 'github-delivery-456')
        ->postJson("/api/teams/{$team->slug}/projects/{$project->slug}/translation-sync-runs", [
            'source_language' => 'en',
            'keys' => [[
                'key' => 'welcome.title',
                'default_value' => 'Welcome',
            ]],
        ]);

    $conflictResponse = $this->actingAs($user, 'sanctum')
        ->withHeader('Idempotency-Key', 'github-delivery-456')
        ->postJson("/api/teams/{$team->slug}/projects/{$project->slug}/translation-sync-runs", [
            'source_language' => 'en',
            'keys' => [[
                'key' => 'welcome.title',
                'default_value' => 'Goodbye',
            ]],
        ]);

    $firstResponse->assertAccepted();
    $conflictResponse->assertStatus(409);
    expect(TranslationSyncRun::query()->count())->toBe(1)
        ->and(TranslationValue::query()->count())->toBe(1);

    $this->assertDatabaseMissing('translation_values', [
        'translation_value' => 'Goodbye',
    ]);
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, 1);
});

test('translation sync run rejects an idempotency key longer than 255 characters', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create(['team_id' => $team->id, 'slug' => 'demo']);

    $response = $this->actingAs($user, 'sanctum')
        ->withHeader('Idempotency-Key', str_repeat('a', 256))
        ->postJson("/api/teams/{$team->slug}/projects/{$project->slug}/translation-sync-runs", [
            'source_language' => 'en',
            'keys' => [],
        ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['idempotency_key']);
    expect(TranslationSyncRun::query()->count())->toBe(0);
});

test('translation sync run endpoint requires authentication', function () {
    $team = Team::factory()->create();
    $project = Project::factory()->create(['team_id' => $team->id, 'slug' => 'demo']);

    $response = $this->postJson("/api/teams/{$team->slug}/projects/{$project->slug}/translation-sync-runs", [
        'source_language' => 'en',
        'keys' => [],
    ]);

    $response->assertUnauthorized();
});

test('project-scoped translation sync token is accepted for its own project and rejected for another project', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($owner->id, ['role' => 'owner']);
    $project = Project::factory()->create(['team_id' => $team->id, 'slug' => 'demo']);
    $otherProject = Project::factory()->create(['team_id' => $team->id, 'slug' => 'other']);

    seed_translation_sync_project_settings($project);
    seed_translation_sync_project_settings($otherProject);

    $token = $owner->createToken(
        name: "translation-sync:project:{$project->id}",
        abilities: ['translation-sync:run', "translation-sync:project:{$project->id}"],
        expiresAt: now()->addMinutes(15),
    )->plainTextToken;

    $allowed = $this->withToken($token)->postJson("/api/teams/{$team->slug}/projects/{$project->slug}/translation-sync-runs", [
        'source_language' => 'en',
        'keys' => [[
            'key' => 'welcome.title',
            'default_value' => 'Welcome',
        ]],
    ]);
    $allowed->assertAccepted();

    $forbidden = $this->withToken($token)->postJson("/api/teams/{$team->slug}/projects/{$otherProject->slug}/translation-sync-runs", [
        'source_language' => 'en',
        'keys' => [[
            'key' => 'welcome.title',
            'default_value' => 'Welcome',
        ]],
    ]);
    $forbidden->assertForbidden();
});
