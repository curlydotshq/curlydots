<?php

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('team member can fetch translation keys via api', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create([
        'team_id' => $team->id,
    ]);

    TranslationKey::factory()->count(3)->create([
        'project_id' => $project->id,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/teams/{$team->slug}/projects/{$project->slug}/translations");

    $response->assertOk();
    $response->assertJsonStructure([
        'data' => [
            '*' => ['id', 'key', 'languages_count', 'languages', 'has_context', 'context', 'created_at'],
        ],
        'meta' => ['current_page', 'last_page', 'per_page', 'total'],
        'filters' => ['search', 'sort'],
        'project' => ['id', 'name', 'slug'],
    ]);
    $response->assertJsonCount(3, 'data');
});

test('project with no translation keys returns empty array', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create([
        'team_id' => $team->id,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/teams/{$team->slug}/projects/{$project->slug}/translations");

    $response->assertOk();
    $response->assertJsonCount(0, 'data');
    $response->assertJsonPath('meta.total', 0);
    $response->assertJsonPath('project.default_language', null);
});

test('search filters translation keys by key', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create([
        'team_id' => $team->id,
    ]);

    TranslationKey::factory()->create(['project_id' => $project->id, 'key' => 'alpha.first']);
    TranslationKey::factory()->create(['project_id' => $project->id, 'key' => 'alpha.second']);
    TranslationKey::factory()->create(['project_id' => $project->id, 'key' => 'beta.only']);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/teams/{$team->slug}/projects/{$project->slug}/translations?search=alpha");

    $response->assertOk();
    $response->assertJsonCount(2, 'data');
    $response->assertJsonPath('filters.search', 'alpha');
});

test('pagination metadata is returned', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create([
        'team_id' => $team->id,
    ]);

    TranslationKey::factory()->count(16)->create([
        'project_id' => $project->id,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/teams/{$team->slug}/projects/{$project->slug}/translations");

    $response->assertOk();
    $response->assertJsonCount(15, 'data');
    $response->assertJsonPath('meta.total', 16);
    $response->assertJsonPath('meta.per_page', 15);
    $response->assertJsonPath('meta.last_page', 2);
});

test('language count includes distinct language codes', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create([
        'team_id' => $team->id,
    ]);

    $translationKey = TranslationKey::factory()->create([
        'project_id' => $project->id,
        'key' => 'greeting.hello',
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('en'),
    ]);
    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('de'),
    ]);
    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('fr'),
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/teams/{$team->slug}/projects/{$project->slug}/translations");

    $response->assertOk();
    $response->assertJsonPath('data.0.languages_count', 3);
    $response->assertJsonPath('data.0.languages', [language_token('de'), language_token('en'), language_token('fr')]);
});

test('non member receives 403', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $project = Project::factory()->create([
        'team_id' => $team->id,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/teams/{$team->slug}/projects/{$project->slug}/translations");

    $response->assertForbidden();
});

test('invalid project slug returns 404', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/teams/{$team->slug}/projects/nonexistent-project/translations");

    $response->assertNotFound();
});

test('unauthenticated user receives 401', function () {
    $team = Team::factory()->create();
    $project = Project::factory()->create([
        'team_id' => $team->id,
    ]);

    $response = $this->getJson("/api/teams/{$team->slug}/projects/{$project->slug}/translations");

    $response->assertUnauthorized();
});

test('sorting by key descending', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create([
        'team_id' => $team->id,
    ]);

    TranslationKey::factory()->create(['project_id' => $project->id, 'key' => 'alpha']);
    TranslationKey::factory()->create(['project_id' => $project->id, 'key' => 'zebra']);
    TranslationKey::factory()->create(['project_id' => $project->id, 'key' => 'mango']);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/teams/{$team->slug}/projects/{$project->slug}/translations?sort=key_desc");

    $response->assertOk();
    $response->assertJsonPath('data.0.key', 'zebra');
    $response->assertJsonPath('data.1.key', 'mango');
    $response->assertJsonPath('data.2.key', 'alpha');
    $response->assertJsonPath('filters.sort', 'key_desc');
});

test('languages are not truncated when stored as json token strings', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create([
        'team_id' => $team->id,
    ]);

    $translationKey = TranslationKey::factory()->create([
        'project_id' => $project->id,
        'key' => 'button.save',
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('en', 'formal'),
    ]);
    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => language_token('de'),
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/teams/{$team->slug}/projects/{$project->slug}/translations");

    $response->assertOk();
    $response->assertJsonPath('data.0.languages_count', 2);
    $response->assertJsonPath('data.0.languages', [
        language_token('de'),
        language_token('en', 'formal'),
    ]);
});

test('missing only filters configured targets before pagination', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create(['team_id' => $team->id]);
    $targets = [language_token('de'), language_token('fr')];
    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: $targets,
        target_language_rules: [],
        translation_rules: 'Follow the glossary.',
        translation_context: 'Product UI.',
        cdn_output_format: 'json',
    ));

    $complete = TranslationKey::factory()->create(['project_id' => $project->id, 'key' => 'a.complete']);
    foreach ($targets as $target) {
        TranslationValue::factory()->create(['translation_key_id' => $complete->id, 'language_code' => $target]);
    }
    $partial = TranslationKey::factory()->create(['project_id' => $project->id, 'key' => 'z.partial']);
    foreach ([language_token('en'), $targets[0]] as $language) {
        TranslationValue::factory()->create(['translation_key_id' => $partial->id, 'language_code' => $language]);
    }
    TranslationKey::factory()->count(10)->sequence(fn ($sequence) => ['key' => "b.{$sequence->index}"])
        ->create(['project_id' => $project->id]);

    $this->actingAs($user, 'sanctum')
        ->getJson("/api/teams/{$team->slug}/projects/{$project->slug}/translations?missing_only=1&per_page=10&page=2")
        ->assertOk()
        ->assertJsonPath('filters.missing_only', true)
        ->assertJsonPath('project.default_language', language_token('en'))
        ->assertJsonPath('project.target_languages', $targets)
        ->assertJsonPath('meta.total', 11)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.key', 'z.partial');
});

test('includes latest default language translation for each key', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);
    $project = Project::factory()->create(['team_id' => $team->id]);
    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('de')],
        target_language_rules: [],
        translation_rules: '',
        translation_context: '',
        cdn_output_format: 'json',
    ));

    $translated = TranslationKey::factory()->create(['project_id' => $project->id, 'key' => 'a.greeting']);
    TranslationValue::factory()->create([
        'translation_key_id' => $translated->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Old Hello',
        'version' => 1,
    ]);
    TranslationValue::factory()->create([
        'translation_key_id' => $translated->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Hello world',
        'version' => 2,
    ]);
    TranslationValue::factory()->create([
        'translation_key_id' => $translated->id,
        'language_code' => language_token('de'),
        'translation_value' => 'Hallo Welt',
        'version' => 1,
    ]);

    $missingDefault = TranslationKey::factory()->create(['project_id' => $project->id, 'key' => 'b.only_german']);
    TranslationValue::factory()->create([
        'translation_key_id' => $missingDefault->id,
        'language_code' => language_token('de'),
        'translation_value' => 'Nur Deutsch',
        'version' => 1,
    ]);

    $this->actingAs($user, 'sanctum')
        ->getJson("/api/teams/{$team->slug}/projects/{$project->slug}/translations")
        ->assertOk()
        ->assertJsonPath('data.0.key', 'a.greeting')
        ->assertJsonPath('data.0.default_translation', 'Hello world')
        ->assertJsonPath('data.1.key', 'b.only_german')
        ->assertJsonPath('data.1.default_translation', null);
});
