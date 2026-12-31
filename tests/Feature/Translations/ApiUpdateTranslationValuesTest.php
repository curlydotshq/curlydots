<?php

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use Illuminate\Support\Facades\Queue;

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

beforeEach(fn () => Queue::fake());

test('team member can update translation values via api without overwriting history', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create([
        'team_id' => $team->id,
    ]);

    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('de'), language_token('fr')],
        target_language_rules: [],
        translation_rules: 'Follow the glossary.',
        translation_context: 'Product UI.',
    ));

    $translationKey = TranslationKey::factory()->create([
        'project_id' => $project->id,
        'key' => 'greeting.hello',
    ]);

    $enV0 = TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Hello',
        'version' => 0,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson(
            "/api/teams/{$team->slug}/projects/{$project->slug}/translations/{$translationKey->public_id}/values",
            [
                'translations' => [
                    [
                        'language_code' => language_token('en'),
                        'value' => 'Hey',
                        'expected_version' => $enV0->version,
                    ],
                ],
            ],
        );

    $response->assertOk();

    $this->assertDatabaseHas('translation_values', [
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('en'),
        'is_ai_translation' => 0,
        'version' => 0,
        'translation_value' => 'Hello',
    ]);

    $this->assertDatabaseHas('translation_values', [
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('en'),
        'is_ai_translation' => 0,
        'version' => 1,
        'translation_value' => 'Hey',
    ]);

    $response->assertJsonPath('data.translations.0.language_code', language_token('en'));
    $response->assertJsonPath('data.translations.0.latest_version', 1);
});

test('update endpoint returns 422 when payload is invalid', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create(['team_id' => $team->id]);

    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('de')],
        target_language_rules: [],
        translation_rules: 'Follow the glossary.',
        translation_context: 'Product UI.',
    ));
    $translationKey = TranslationKey::factory()->create(['project_id' => $project->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson(
            "/api/teams/{$team->slug}/projects/{$project->slug}/translations/{$translationKey->public_id}/values",
            [],
        );

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['translations']);
});

test('update endpoint returns 422 for invalid language tokens', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create(['team_id' => $team->id]);

    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('de')],
        target_language_rules: [],
        translation_rules: 'Follow the glossary.',
        translation_context: 'Product UI.',
    ));
    $translationKey = TranslationKey::factory()->create(['project_id' => $project->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson(
            "/api/teams/{$team->slug}/projects/{$project->slug}/translations/{$translationKey->public_id}/values",
            [
                'translations' => [
                    [
                        'language_code' => '{"l":"fr","f":"loud"}',
                        'value' => 'Salut',
                        'expected_version' => 0,
                    ],
                ],
            ],
        );

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['translations.0.language_code']);
});

test('update endpoint returns 409 on version conflict', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create(['team_id' => $team->id]);

    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('de')],
        target_language_rules: [],
        translation_rules: 'Follow the glossary.',
        translation_context: 'Product UI.',
    ));
    $translationKey = TranslationKey::factory()->create(['project_id' => $project->id]);

    $enV1 = TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Hello',
        'version' => 1,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson(
            "/api/teams/{$team->slug}/projects/{$project->slug}/translations/{$translationKey->public_id}/values",
            [
                'translations' => [
                    [
                        'language_code' => language_token('en'),
                        'value' => 'Hi',
                        'expected_version' => 0,
                    ],
                ],
            ],
        );

    $response->assertStatus(409);

    $this->assertDatabaseMissing('translation_values', [
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('en'),
        'is_ai_translation' => 0,
        'version' => 2,
        'translation_value' => 'Hi',
    ]);

    expect($enV1->version)->toBe(1);
});

test('update endpoint does not create new record when value is unchanged', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create(['team_id' => $team->id]);

    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('de')],
        target_language_rules: [],
        translation_rules: 'Follow the glossary.',
        translation_context: 'Product UI.',
    ));
    $translationKey = TranslationKey::factory()->create(['project_id' => $project->id]);

    $enV0 = TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Hello',
        'version' => 0,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson(
            "/api/teams/{$team->slug}/projects/{$project->slug}/translations/{$translationKey->public_id}/values",
            [
                'translations' => [
                    [
                        'language_code' => language_token('en'),
                        'value' => 'Hello',
                        'expected_version' => $enV0->version,
                    ],
                ],
            ],
        );

    $response->assertOk();

    expect(
        TranslationValue::query()
            ->where('translation_key_id', $translationKey->id)
            ->where('language_code', language_token('en'))
            ->where('is_ai_translation', false)
            ->count()
    )->toBe(1);
});

test('unauthenticated user receives 401 for update endpoint', function () {
    $team = Team::factory()->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('de')],
        target_language_rules: [],
        translation_rules: 'Follow the glossary.',
        translation_context: 'Product UI.',
    ));
    $translationKey = TranslationKey::factory()->create(['project_id' => $project->id]);

    $response = $this->postJson(
        "/api/teams/{$team->slug}/projects/{$project->slug}/translations/{$translationKey->public_id}/values",
        [
            'translations' => [
                [
                    'language_code' => language_token('en'),
                    'value' => 'Hello',
                    'expected_version' => 0,
                ],
            ],
        ],
    );

    $response->assertUnauthorized();
});

test('authenticated user without cli token can update endpoint via sanctum fallback', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create(['team_id' => $team->id]);

    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('de')],
        target_language_rules: [],
        translation_rules: 'Follow the glossary.',
        translation_context: 'Product UI.',
    ));
    $translationKey = TranslationKey::factory()->create(['project_id' => $project->id]);

    $response = $this->actingAs($user, 'sanctum')->postJson(
        "/api/teams/{$team->slug}/projects/{$project->slug}/translations/{$translationKey->public_id}/values",
        [
            'translations' => [
                [
                    'language_code' => language_token('en'),
                    'value' => 'Hello',
                    'expected_version' => 0,
                ],
            ],
        ],
    );

    $response->assertOk();
});

test('non member receives 403 for update endpoint', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('de')],
        target_language_rules: [],
        translation_rules: 'Follow the glossary.',
        translation_context: 'Product UI.',
    ));
    $translationKey = TranslationKey::factory()->create(['project_id' => $project->id]);

    $response = $this->actingAs($user, 'sanctum')->postJson(
        "/api/teams/{$team->slug}/projects/{$project->slug}/translations/{$translationKey->public_id}/values",
        [
            'translations' => [
                [
                    'language_code' => language_token('en'),
                    'value' => 'Hello',
                    'expected_version' => 0,
                ],
            ],
        ],
    );

    $response->assertForbidden();
});

test('translation key from different project returns 404 for update endpoint', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $projectA = Project::factory()->create(['team_id' => $team->id, 'slug' => 'a']);
    $projectB = Project::factory()->create(['team_id' => $team->id, 'slug' => 'b']);

    app(ProjectSettingsService::class)->saveForProject($projectA, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('de')],
        target_language_rules: [],
        translation_rules: 'Follow the glossary.',
        translation_context: 'Product UI.',
    ));
    app(ProjectSettingsService::class)->saveForProject($projectB, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('de')],
        target_language_rules: [],
        translation_rules: 'Follow the glossary.',
        translation_context: 'Product UI.',
    ));

    $translationKey = TranslationKey::factory()->create(['project_id' => $projectB->id]);

    $response = $this->actingAs($user, 'sanctum')->postJson(
        "/api/teams/{$team->slug}/projects/{$projectA->slug}/translations/{$translationKey->public_id}/values",
        [
            'translations' => [
                [
                    'language_code' => language_token('en'),
                    'value' => 'Hello',
                    'expected_version' => 0,
                ],
            ],
        ],
    );

    $response->assertNotFound();
});

test('update endpoint allows creating a translation for configured language', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create(['team_id' => $team->id]);

    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('fr')],
        target_language_rules: [],
        translation_rules: 'Follow the glossary.',
        translation_context: 'Product UI.',
    ));
    $translationKey = TranslationKey::factory()->create(['project_id' => $project->id]);

    $enV0 = TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Hello',
        'version' => 0,
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson(
        "/api/teams/{$team->slug}/projects/{$project->slug}/translations/{$translationKey->public_id}/values",
        [
            'translations' => [
                [
                    'language_code' => language_token('fr'),
                    'value' => 'Bonjour',
                    'expected_version' => 0,
                ],
            ],
        ],
    );

    $response->assertOk();
    $response->assertJsonPath('data.translations.0.language_code', language_token('en'));
    $response->assertJsonPath('data.translations.1.language_code', language_token('fr'));
    $response->assertJsonPath('data.translations.1.latest_version', 1);
});

test('update endpoint returns 422 when language is not configured for project', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create(['team_id' => $team->id]);

    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('de')],
        target_language_rules: [],
        translation_rules: 'Follow the glossary.',
        translation_context: 'Product UI.',
    ));
    $translationKey = TranslationKey::factory()->create(['project_id' => $project->id]);

    $response = $this->actingAs($user, 'sanctum')->postJson(
        "/api/teams/{$team->slug}/projects/{$project->slug}/translations/{$translationKey->public_id}/values",
        [
            'translations' => [
                [
                    'language_code' => language_token('fr'),
                    'value' => 'Bonjour',
                    'expected_version' => 0,
                ],
            ],
        ],
    );

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['translations.0.language_code']);
});
