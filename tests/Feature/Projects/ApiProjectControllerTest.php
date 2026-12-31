<?php

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\Translations\Services\Exports\SandboxExportFunctionService;

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

test('team member can fetch projects via api', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);

    $project = Project::factory()->create([
        'team_id' => $team->id,
        'name' => 'My Project',
    ]);

    $response = $this->actingAs($user, 'sanctum')->getJson("/api/teams/{$team->slug}/projects");

    $response->assertOk();
    $response->assertJsonStructure([
        'data' => [
            '*' => ['id', 'name', 'slug', 'created_at'],
        ],
    ]);
    $response->assertJsonPath('data.0.name', 'My Project');
});

test('team with no projects returns empty array', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'owner']);

    $response = $this->actingAs($user, 'sanctum')->getJson("/api/teams/{$team->slug}/projects");

    $response->assertOk();
    $response->assertJson(['data' => []]);
});

test('non member receives 403', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();

    $response = $this->actingAs($user, 'sanctum')->getJson("/api/teams/{$team->slug}/projects");

    $response->assertForbidden();
});

test('invalid team slug returns 404', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')->getJson('/api/teams/nonexistent-team/projects');

    $response->assertNotFound();
});

test('unauthenticated user receives 401', function () {
    $team = Team::factory()->create();

    $response = $this->getJson("/api/teams/{$team->slug}/projects");

    $response->assertUnauthorized();
});

test('team member can create project via api', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);

    $settings = [
        'default_language' => language_token('en'),
        'translated_languages' => [language_token('de'), language_token('fr')],
        'translation_rules' => 'Always preserve placeholders.',
        'translation_context' => 'UI copy for marketing website.',
        'cdn_output_format' => 'json',
    ];

    $response = $this->actingAs($user, 'sanctum')->postJson("/api/teams/{$team->slug}/projects", [
        'name' => 'New Project',
        'settings' => $settings,
    ]);

    $response->assertCreated();
    $response->assertJsonStructure([
        'data' => ['id', 'name', 'slug', 'created_at'],
        'message',
    ]);
    $response->assertJsonPath('data.name', 'New Project');

    $this->assertDatabaseHas('projects', [
        'team_id' => $team->id,
        'name' => 'New Project',
    ]);

    $project = Project::query()->where('team_id', $team->id)->where('name', 'New Project')->firstOrFail();

    $this->assertDatabaseHas('project_settings', [
        'project_id' => $project->id,
        'setting_key' => 'default_language',
        'setting_value' => language_token('en'),
    ]);
    $this->assertDatabaseHas('project_settings', [
        'project_id' => $project->id,
        'setting_key' => 'translated_languages',
        'setting_value' => json_encode([language_token('de'), language_token('fr')], JSON_THROW_ON_ERROR),
    ]);
    $this->assertDatabaseHas('project_settings', [
        'project_id' => $project->id,
        'setting_key' => 'translation_rules',
        'setting_value' => 'Always preserve placeholders.',
    ]);
    $this->assertDatabaseHas('project_settings', [
        'project_id' => $project->id,
        'setting_key' => 'translation_context',
        'setting_value' => 'UI copy for marketing website.',
    ]);
    $this->assertDatabaseHas('project_settings', [
        'project_id' => $project->id,
        'setting_key' => 'cdn_output_format',
        'setting_value' => 'json',
    ]);
    $this->assertDatabaseHas('project_settings', [
        'project_id' => $project->id,
        'setting_key' => 'cdn_output_transformer',
        'setting_value' => '',
    ]);
});

test('team member can create project while ignoring cdn output transformer via api', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);

    $this->mock(SandboxExportFunctionService::class)
        ->shouldNotReceive('execute');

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

    $settings = [
        'default_language' => language_token('en'),
        'translated_languages' => [language_token('de'), language_token('fr')],
        'translation_rules' => 'Always preserve placeholders.',
        'translation_context' => 'UI copy for marketing website.',
        'cdn_output_format' => 'json',
        'cdn_output_transformer' => $transformer,
    ];

    $response = $this->actingAs($user, 'sanctum')->postJson("/api/teams/{$team->slug}/projects", [
        'name' => 'Transformer Project',
        'settings' => $settings,
    ]);

    $response->assertCreated();

    $project = Project::query()->where('team_id', $team->id)->where('name', 'Transformer Project')->firstOrFail();

    $this->assertDatabaseHas('project_settings', [
        'project_id' => $project->id,
        'setting_key' => 'cdn_output_transformer',
        'setting_value' => '',
    ]);
});

test('create project requires settings', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'owner']);

    $response = $this->actingAs($user, 'sanctum')->postJson("/api/teams/{$team->slug}/projects", [
        'name' => 'New Project',
    ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors([
        'settings.default_language',
        'settings.translated_languages',
        'settings.translation_rules',
        'settings.translation_context',
        'settings.cdn_output_format',
    ]);
});

test('create project rejects invalid settings', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'owner']);

    $response = $this->actingAs($user, 'sanctum')->postJson("/api/teams/{$team->slug}/projects", [
        'name' => 'New Project',
        'settings' => [
            'default_language' => language_token('en'),
            'translated_languages' => [language_token('de'), language_token('de')],
            'translation_rules' => '',
            'translation_context' => '',
            'cdn_output_format' => 'xml',
        ],
    ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors([
        'settings.translated_languages.1',
        'settings.translation_rules',
        'settings.translation_context',
        'settings.cdn_output_format',
    ]);
});

test('create project returns 422 for invalid language tokens', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'owner']);

    $response = $this->actingAs($user, 'sanctum')->postJson("/api/teams/{$team->slug}/projects", [
        'name' => 'New Project',
        'settings' => [
            'default_language' => language_token('en'),
            'translated_languages' => ['{"l":"de","f":"loud"}'],
            'translation_rules' => 'Rules',
            'translation_context' => 'Context',
            'cdn_output_format' => 'json',
        ],
    ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['settings.translated_languages.0']);
});

test('create project rejects translated languages including default language', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'owner']);

    $response = $this->actingAs($user, 'sanctum')->postJson("/api/teams/{$team->slug}/projects", [
        'name' => 'New Project',
        'settings' => [
            'default_language' => language_token('en'),
            'translated_languages' => [language_token('en'), language_token('de')],
            'translation_rules' => 'Rules',
            'translation_context' => 'Context',
            'cdn_output_format' => 'json',
        ],
    ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['settings.translated_languages']);
});

test('create project requires name', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'owner']);

    $response = $this->actingAs($user, 'sanctum')->postJson("/api/teams/{$team->slug}/projects", [
        'settings' => [
            'default_language' => language_token('en'),
            'translated_languages' => [language_token('de')],
            'translation_rules' => 'Rules',
            'translation_context' => 'Context',
            'cdn_output_format' => 'json',
        ],
    ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['name']);
});

test('create project generates unique slug', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'owner']);

    // Create first project in a different team (slug is global, not team-scoped)
    $otherTeam = Team::factory()->create();
    Project::factory()->create([
        'team_id' => $otherTeam->id,
        'name' => 'Test Project',
        'slug' => 'test-project',
    ]);

    // Create project with same name in user's team - should get unique slug
    $response = $this->actingAs($user, 'sanctum')->postJson("/api/teams/{$team->slug}/projects", [
        'name' => 'Test Project',
        'settings' => [
            'default_language' => language_token('en'),
            'translated_languages' => [language_token('de')],
            'translation_rules' => 'Rules',
            'translation_context' => 'Context',
            'cdn_output_format' => 'json',
        ],
    ]);

    $response->assertCreated();
    $this->assertNotEquals('test-project', $response->json('data.slug'));
});

test('non member cannot create project', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson("/api/teams/{$team->slug}/projects", [
        'name' => 'New Project',
    ]);

    $response->assertForbidden();
});

test('projects are ordered by name', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);

    Project::factory()->create(['team_id' => $team->id, 'name' => 'Zebra']);
    Project::factory()->create(['team_id' => $team->id, 'name' => 'Alpha']);
    Project::factory()->create(['team_id' => $team->id, 'name' => 'Mango']);

    $response = $this->actingAs($user, 'sanctum')->getJson("/api/teams/{$team->slug}/projects");

    $response->assertOk();
    $response->assertJsonPath('data.0.name', 'Alpha');
    $response->assertJsonPath('data.1.name', 'Mango');
    $response->assertJsonPath('data.2.name', 'Zebra');
});
