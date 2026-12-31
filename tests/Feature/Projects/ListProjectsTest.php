<?php

use App\Models\Project;
use App\Models\ProjectSetting;
use App\Models\Team;
use App\Models\User;

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

function createCompleteProjectSettings(Project $project): void
{
    ProjectSetting::factory()->for($project)->setting('default_language', 'en')->create();
    ProjectSetting::factory()->for($project)->setting('translated_languages', json_encode(['de', 'fr'], JSON_THROW_ON_ERROR))->create();
    ProjectSetting::factory()->for($project)->setting('target_language_rules', json_encode(['de' => 'Formal'], JSON_THROW_ON_ERROR))->create();
    ProjectSetting::factory()->for($project)->setting('translation_rules', 'Preserve placeholders.')->create();
    ProjectSetting::factory()->for($project)->setting('translation_context', 'Navigation labels for the admin app.')->create();
    ProjectSetting::factory()->for($project)->setting('cdn_output_format', 'json')->create();
}

test('projects endpoint returns deterministic first project by name', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'member']);

    Project::factory()->create([
        'team_id' => $team->id,
        'name' => 'Zebra',
        'slug' => 'zebra',
    ]);
    Project::factory()->create([
        'team_id' => $team->id,
        'name' => 'Alpha',
        'slug' => 'alpha',
    ]);
    Project::factory()->create([
        'team_id' => $team->id,
        'name' => 'Mango',
        'slug' => 'mango',
    ]);

    $response = $this->actingAs($user, 'sanctum')->getJson("/api/teams/{$team->slug}/projects");

    $response->assertOk();
    $response->assertJsonPath('data.0.name', 'Alpha');
    $response->assertJsonPath('data.1.name', 'Mango');
    $response->assertJsonPath('data.2.name', 'Zebra');
    $response->assertJsonPath('data.0.slug', 'alpha');
});

test('different teams each return their own first project independently', function () {
    $user = User::factory()->create();

    $teamOne = Team::factory()->create(['slug' => 'team-one']);
    $teamOne->users()->attach($user->id, ['role' => 'owner']);
    Project::factory()->create([
        'team_id' => $teamOne->id,
        'name' => 'Beta Team One',
        'slug' => 'beta-team-one',
    ]);
    Project::factory()->create([
        'team_id' => $teamOne->id,
        'name' => 'Alpha Team One',
        'slug' => 'alpha-team-one',
    ]);

    $teamTwo = Team::factory()->create(['slug' => 'team-two']);
    $teamTwo->users()->attach($user->id, ['role' => 'member']);
    Project::factory()->create([
        'team_id' => $teamTwo->id,
        'name' => 'Delta Team Two',
        'slug' => 'delta-team-two',
    ]);
    Project::factory()->create([
        'team_id' => $teamTwo->id,
        'name' => 'Charlie Team Two',
        'slug' => 'charlie-team-two',
    ]);

    $teamOneResponse = $this->actingAs($user, 'sanctum')->getJson("/api/teams/{$teamOne->slug}/projects");
    $teamTwoResponse = $this->actingAs($user, 'sanctum')->getJson("/api/teams/{$teamTwo->slug}/projects");

    $teamOneResponse->assertOk();
    $teamOneResponse->assertJsonPath('data.0.name', 'Alpha Team One');
    $teamOneResponse->assertJsonPath('data.0.slug', 'alpha-team-one');

    $teamTwoResponse->assertOk();
    $teamTwoResponse->assertJsonPath('data.0.name', 'Charlie Team Two');
    $teamTwoResponse->assertJsonPath('data.0.slug', 'charlie-team-two');
});

test('first returned project slug is valid for translations and settings endpoints', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'owner']);

    $firstProject = Project::factory()->create([
        'team_id' => $team->id,
        'name' => 'Alpha',
        'slug' => 'alpha',
    ]);
    createCompleteProjectSettings($firstProject);

    Project::factory()->create([
        'team_id' => $team->id,
        'name' => 'Omega',
        'slug' => 'omega',
    ]);

    $projectsResponse = $this->actingAs($user, 'sanctum')->getJson("/api/teams/{$team->slug}/projects");

    $projectsResponse->assertOk();
    $firstProjectSlug = $projectsResponse->json('data.0.slug');

    expect($firstProjectSlug)->toBe('alpha');

    $translationsResponse = $this->actingAs($user, 'sanctum')
        ->getJson("/api/teams/{$team->slug}/projects/{$firstProjectSlug}/translations");
    $translationsResponse->assertOk();

    $settingsResponse = $this->actingAs($user, 'sanctum')
        ->getJson("/api/teams/{$team->slug}/projects/{$firstProjectSlug}/settings");
    $settingsResponse->assertOk();
    $settingsResponse->assertJsonPath('project.slug', $firstProjectSlug);
});
