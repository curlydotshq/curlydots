<?php

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use Carbon\CarbonImmutable;

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

test('team member can fetch translation key detail via api', function () {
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
        'context' => 'Used for greeting the user',
    ]);

    $englishVersionZeroCreatedAt = CarbonImmutable::create(2026, 1, 10, 9, 15, 0, 'UTC');
    $englishVersionOneCreatedAt = CarbonImmutable::create(2026, 1, 11, 12, 30, 0, 'UTC');
    $englishVersionTwoCreatedAt = CarbonImmutable::create(2026, 1, 12, 8, 45, 0, 'UTC');

    TranslationValue::factory()->aiGenerated()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Hello',
        'version' => 0,
        'created_at' => $englishVersionZeroCreatedAt,
        'updated_at' => $englishVersionZeroCreatedAt,
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Hi',
        'version' => 1,
        'created_at' => $englishVersionOneCreatedAt,
        'updated_at' => $englishVersionOneCreatedAt,
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Hey',
        'version' => 2,
        'created_at' => $englishVersionTwoCreatedAt,
        'updated_at' => $englishVersionTwoCreatedAt,
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('de'),
        'translation_value' => 'Hallo',
        'version' => 0,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/teams/{$team->slug}/projects/{$project->slug}/translations/{$translationKey->public_id}");

    $response->assertOk();
    $response->assertJsonStructure([
        'data' => [
            'id',
            'key',
            'languages_count',
            'languages',
            'has_context',
            'context',
            'created_at',
            'translations' => [
                '*' => [
                    'language_code',
                    'language_name',
                    'value',
                    'latest_version',
                    'latest_created_at',
                    'latest_is_ai_translation',
                    'updated_at',
                    'value_history',
                ],
            ],
        ],
    ]);

    $response->assertJsonPath('data.key', 'greeting.hello');
    $response->assertJsonPath('data.languages_count', 3);
    $response->assertJsonPath('data.languages', [language_token('en'), language_token('de'), language_token('fr')]);

    $translations = $response->json('data.translations');

    expect($translations)->toHaveCount(3);

    $response->assertJsonPath('data.translations.0.language_code', language_token('en'));
    $response->assertJsonPath('data.translations.1.language_code', language_token('de'));
    $response->assertJsonPath('data.translations.2.language_code', language_token('fr'));

    expect(collect($translations)->firstWhere('language_code', language_token('en')))
        ->toMatchArray([
            'language_code' => language_token('en'),
            'value' => 'Hey',
            'latest_version' => 2,
            'latest_created_at' => $englishVersionTwoCreatedAt->toIso8601String(),
            'latest_is_ai_translation' => false,
        ]);

    expect(collect($translations)->firstWhere('language_code', language_token('en'))['value_history'])
        ->toBe([
            [
                'version' => 1,
                'created_at' => $englishVersionOneCreatedAt->toIso8601String(),
                'value' => 'Hi',
                'is_ai_translation' => false,
            ],
            [
                'version' => 0,
                'created_at' => $englishVersionZeroCreatedAt->toIso8601String(),
                'value' => 'Hello',
                'is_ai_translation' => true,
            ],
        ]);

    expect(collect($translations)->firstWhere('language_code', language_token('fr')))
        ->toMatchArray([
            'language_code' => language_token('fr'),
            'value' => '',
            'latest_version' => 0,
            'latest_created_at' => null,
            'latest_is_ai_translation' => false,
            'value_history' => [],
        ]);
});

test('unauthenticated user receives 401 for translation key detail', function () {
    $team = Team::factory()->create();
    $project = Project::factory()->create(['team_id' => $team->id]);
    $translationKey = TranslationKey::factory()->create(['project_id' => $project->id]);

    $response = $this->getJson("/api/teams/{$team->slug}/projects/{$project->slug}/translations/{$translationKey->public_id}");

    $response->assertUnauthorized();
});

test('non member receives 403 for translation key detail', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $project = Project::factory()->create(['team_id' => $team->id]);
    $translationKey = TranslationKey::factory()->create(['project_id' => $project->id]);
    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/teams/{$team->slug}/projects/{$project->slug}/translations/{$translationKey->public_id}");

    $response->assertForbidden();
});

test('translation key from different project returns 404 for translation key detail', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $projectA = Project::factory()->create(['team_id' => $team->id, 'slug' => 'a']);
    $projectB = Project::factory()->create(['team_id' => $team->id, 'slug' => 'b']);

    $translationKey = TranslationKey::factory()->create(['project_id' => $projectB->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/teams/{$team->slug}/projects/{$projectA->slug}/translations/{$translationKey->public_id}");

    $response->assertNotFound();
});

test('language names include formality suffix when language token has explicit formality', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create([
        'team_id' => $team->id,
    ]);

    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('de', 'formal')],
        target_language_rules: [],
        translation_rules: 'Rules',
        translation_context: 'Context',
    ));

    $translationKey = TranslationKey::factory()->create([
        'project_id' => $project->id,
        'key' => 'greeting.title',
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Title',
        'version' => 0,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/teams/{$team->slug}/projects/{$project->slug}/translations/{$translationKey->public_id}");

    $response->assertOk();
    $translation = collect($response->json('data.translations'))
        ->firstWhere('language_code', language_token('de', 'formal'));

    expect($translation)->not->toBeNull();
    expect($translation['language_name'])->toBe('German (Formal)');
});
