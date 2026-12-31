<?php

use App\Enums\CliTokenActivityEvent;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\CliAuth\Models\CliToken;
use App\Modules\Translations\Models\TranslationKey;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Queue;

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

function createMiddlewareCliToken(string $plainToken, array $overrides = []): CliToken
{
    return CliToken::factory()->create(array_merge([
        'type' => CliToken::TYPE_CLI_SESSION,
        'name' => 'CLI Token',
        'scopes' => ['translations:write'],
        'token_hash' => hash('sha256', $plainToken),
        'secret_suffix' => (string) Str::upper(Str::substr($plainToken, -6)),
        'project_id' => null,
        'expires_at' => now()->addDays(30),
    ], $overrides));
}

test('authenticated user can create team scoped api token', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();

    $response = $this
        ->actingAs($user)
        ->postJson('/api/cli/api-tokens', [
            'name' => 'CI Pipeline',
            'team_id' => $team->public_id,
        ]);

    $response->assertStatus(201);
    $response->assertJsonStructure([
        'token',
        'token_id',
        'name',
        'team' => ['id', 'name'],
        'secret_suffix',
        'created_at',
    ]);

    $this->assertDatabaseHas('cli_tokens', [
        'type' => CliToken::TYPE_API_TOKEN,
        'team_id' => $team->id,
        'project_id' => null,
        'user_id' => $user->id,
    ]);
});

test('api tokens list is paginated', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();

    $plainToken = Str::random(40);
    createMiddlewareCliToken($plainToken, [
        'type' => CliToken::TYPE_API_TOKEN,
        'name' => 'CI Token A',
        'user_id' => $user->id,
        'team_id' => $team->id,
        'expires_at' => null,
    ]);

    $plainTokenTwo = Str::random(40);
    createMiddlewareCliToken($plainTokenTwo, [
        'type' => CliToken::TYPE_API_TOKEN,
        'name' => 'CI Token B',
        'user_id' => $user->id,
        'team_id' => $team->id,
        'expires_at' => null,
    ]);

    $response = $this
        ->actingAs($user)
        ->getJson('/api/cli/api-tokens?per_page=1&page=1');

    $response->assertOk();
    $response->assertJsonStructure([
        'data',
        'meta' => ['current_page', 'last_page', 'per_page', 'total'],
    ]);
    $response->assertJson([
        'meta' => [
            'current_page' => 1,
            'per_page' => 1,
            'total' => 2,
        ],
    ]);
    expect($response->json('data'))->toHaveCount(1);
});

test('team scoped cli token can access translations within team', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);
    TranslationKey::factory()->create(['project_id' => $project->id]);

    $plainToken = Str::random(40);
    $token = createMiddlewareCliToken($plainToken, [
        'name' => 'CLI',
        'user_id' => $user->id,
        'team_id' => $team->id,
    ]);

    $response = $this
        ->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson("/api/teams/{$team->slug}/projects/{$project->slug}/translations");

    $response->assertOk();
    $token->refresh();

    expect($token->last_used_at)->not->toBeNull();
});

test('team scoped cli token cannot access projects in other teams', function () {
    $teamA = Team::factory()->create();
    $teamB = Team::factory()->create();
    $user = User::factory()->asTeamOwner($teamA)->create();
    $projectA = Project::factory()->create(['team_id' => $teamA->id]);
    $projectB = Project::factory()->create(['team_id' => $teamB->id]);
    TranslationKey::factory()->create(['project_id' => $projectA->id]);
    TranslationKey::factory()->create(['project_id' => $projectB->id]);

    $plainToken = Str::random(40);
    createMiddlewareCliToken($plainToken, [
        'user_id' => $user->id,
        'team_id' => $teamA->id,
    ]);

    $allowedResponse = $this
        ->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson("/api/teams/{$teamA->slug}/projects/{$projectA->slug}/translations");

    $allowedResponse->assertOk();

    $deniedResponse = $this
        ->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson("/api/teams/{$teamB->slug}/projects/{$projectB->slug}/translations");

    $deniedResponse->assertStatus(403);
});

test('team scoped api token can access projects in its team and not outside it', function () {
    $teamA = Team::factory()->create();
    $teamB = Team::factory()->create();
    $user = User::factory()->asTeamOwner($teamA)->create();
    $projectA = Project::factory()->create(['team_id' => $teamA->id]);
    $projectASecond = Project::factory()->create(['team_id' => $teamA->id]);
    $projectB = Project::factory()->create(['team_id' => $teamB->id]);
    TranslationKey::factory()->create(['project_id' => $projectA->id]);
    TranslationKey::factory()->create(['project_id' => $projectASecond->id]);
    TranslationKey::factory()->create(['project_id' => $projectB->id]);

    $plainToken = Str::random(40);
    createMiddlewareCliToken($plainToken, [
        'type' => CliToken::TYPE_API_TOKEN,
        'name' => 'CI Token',
        'user_id' => $user->id,
        'team_id' => $teamA->id,
        'expires_at' => null,
    ]);

    $allowedResponse = $this
        ->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson("/api/teams/{$teamA->slug}/projects/{$projectA->slug}/translations");

    $allowedResponse->assertOk();

    $allowedSecondResponse = $this
        ->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson("/api/teams/{$teamA->slug}/projects/{$projectASecond->slug}/translations");

    $allowedSecondResponse->assertOk();

    $deniedResponse = $this
        ->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson("/api/teams/{$teamB->slug}/projects/{$projectB->slug}/translations");

    $deniedResponse->assertStatus(403);
});

test('cli auth status returns ok for any active token', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();

    $plainToken = Str::random(40);
    $token = createMiddlewareCliToken($plainToken, [
        'user_id' => $user->id,
    ]);

    $response = $this
        ->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson('/api/cli/auth/status');

    $response->assertOk();
    $response->assertJson([
        'authenticated' => true,
    ]);

    $this->assertDatabaseHas('cli_token_activities', [
        'cli_token_id' => $token->id,
        'event' => CliTokenActivityEvent::AuthStatus->value,
        'context->source' => 'cli',
    ]);
});

test('cli auth status rejects deactivated token', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();

    $plainToken = Str::random(40);
    createMiddlewareCliToken($plainToken, [
        'user_id' => $user->id,
        'deactivated_at' => now(),
    ]);

    $response = $this
        ->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson('/api/cli/auth/status');

    $response->assertStatus(403);
});

test('cli auth status reports unauthenticated without cli token', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();

    $response = $this
        ->actingAs($user, 'sanctum')
        ->getJson('/api/cli/auth/status');

    $response->assertOk();
    $response->assertJson([
        'authenticated' => false,
        'expires_at' => null,
    ]);
});

test('sanctum user can list projects via cli projects endpoint', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $projectA = Project::factory()->create(['team_id' => $team->id]);
    $projectB = Project::factory()->create(['team_id' => $team->id]);

    $response = $this
        ->actingAs($user, 'sanctum')
        ->getJson('/api/cli/projects');

    $response->assertOk();
    $data = $response->json('data');
    expect($data)->toHaveCount(2);
    expect(collect($data)->pluck('id'))->toContain($projectA->public_id, $projectB->public_id);
});

test('team scoped cli token lists only projects from token team', function () {
    $teamA = Team::factory()->create();
    $teamB = Team::factory()->create();
    $user = User::factory()->asTeamOwner($teamA)->create();
    $user->teams()->attach($teamB, ['role' => 'owner']);

    $projectA = Project::factory()->create(['team_id' => $teamA->id]);
    Project::factory()->create(['team_id' => $teamB->id]);

    $plainToken = Str::random(40);
    createMiddlewareCliToken($plainToken, [
        'user_id' => $user->id,
        'team_id' => $teamA->id,
    ]);

    $response = $this
        ->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson('/api/cli/projects');

    $response->assertOk();
    $data = $response->json('data');
    expect($data)->toHaveCount(1);
    expect($data[0]['id'] ?? null)->toBe($projectA->public_id);
});

test('ownerless cli token does not inherit an authenticated sanctum user context', function () {
    $teamA = Team::factory()->create();
    $teamB = Team::factory()->create();
    $sanctumUser = User::factory()->asTeamOwner($teamB)->create();

    $projectA = Project::factory()->create(['team_id' => $teamA->id]);
    $projectB = Project::factory()->create(['team_id' => $teamB->id]);

    $plainToken = Str::random(40);
    createMiddlewareCliToken($plainToken, [
        'user_id' => null,
        'project_id' => $projectA->id,
    ]);

    $response = $this
        ->actingAs($sanctumUser, 'sanctum')
        ->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson('/api/cli/projects');

    $response->assertOk();
    $data = $response->json('data');

    expect($data)->toHaveCount(1);
    expect($data[0]['id'] ?? null)->toBe($projectA->public_id);
    expect(collect($data)->pluck('id'))->not->toContain($projectB->public_id);
});

test('project scoped cli token without owner lists only the scoped project', function () {
    $team = Team::factory()->create();
    $projectA = Project::factory()->create(['team_id' => $team->id]);
    $projectB = Project::factory()->create(['team_id' => $team->id]);

    $plainToken = Str::random(40);
    createMiddlewareCliToken($plainToken, [
        'user_id' => null,
        'project_id' => $projectA->id,
    ]);

    $response = $this
        ->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson('/api/cli/projects');

    $response->assertOk();
    $data = $response->json('data');
    expect($data)->toHaveCount(1);
    expect($data[0]['id'] ?? null)->toBe($projectA->public_id);
    expect(collect($data)->pluck('id'))->not->toContain($projectB->public_id);
});

test('legacy cli session token without team scope can still list accessible projects', function () {
    $teamA = Team::factory()->create();
    $teamB = Team::factory()->create();
    $user = User::factory()->asTeamOwner($teamA)->create();
    $user->teams()->attach($teamB, ['role' => 'member']);

    $projectA = Project::factory()->create(['team_id' => $teamA->id]);
    $projectB = Project::factory()->create(['team_id' => $teamB->id]);

    $plainToken = Str::random(40);
    createMiddlewareCliToken($plainToken, [
        'name' => 'Legacy Session',
        'user_id' => $user->id,
        'team_id' => null,
    ]);

    $response = $this
        ->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson('/api/cli/projects');

    $response->assertOk();
    $projectIds = collect($response->json('data'))->pluck('id');

    expect($projectIds)->toContain($projectA->public_id, $projectB->public_id);
});

test('wildcard scope allows access to any endpoint', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();

    $plainToken = Str::random(40);
    createMiddlewareCliToken($plainToken, [
        'scopes' => ['*'],
        'user_id' => $user->id,
    ]);

    $response = $this
        ->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson('/api/cli/auth/status');

    $response->assertOk();
    $response->assertJson([
        'authenticated' => true,
    ]);
});

test('existing sanctum bearer tokens retain translation read and write access', function (): void {
    Queue::fake();
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);
    $key = TranslationKey::factory()->create(['project_id' => $project->id]);
    app(\App\Modules\Projects\Services\ProjectSettingsService::class)->saveForProject($project, new \App\Modules\Projects\Data\ProjectSettingsData(
        default_language: language_token('en'), translated_languages: [language_token('fr')],
        target_language_rules: [], translation_rules: '', translation_context: '',
    ));
    $token = $user->createToken('Existing integration')->plainTextToken;
    $url = "/api/teams/{$team->slug}/projects/{$project->slug}/translations";

    $this->withToken($token)->getJson($url)->assertOk();
    $this->withToken($token)->getJson("{$url}/{$key->public_id}")->assertOk();
    $this->withToken($token)->postJson("{$url}/{$key->public_id}/values", [
        'translations' => [['language_code' => language_token('en'), 'value' => 'Updated', 'expected_version' => 0]],
    ])->assertOk();
    $this->assertDatabaseHas('translation_values', ['translation_key_id' => $key->id, 'translation_value' => 'Updated']);
});

test('sanctum bearer tokens cannot access another teams translations', function (): void {
    $user = User::factory()->create();
    $project = Project::factory()->create();
    $token = $user->createToken('Existing integration')->plainTextToken;

    $this->withToken($token)->getJson("/api/teams/{$project->team->slug}/projects/{$project->slug}/translations")->assertForbidden();
});

test('scoped token stops working once its owner is no longer a team member', function (string $scope): void {
    Queue::fake();
    $project = Project::factory()->create();
    $user = User::factory()->withTeam($project->team, 'member')->withTeam(Team::factory()->create(), 'owner')->create();
    $plainToken = Str::random(40);
    $token = createMiddlewareCliToken($plainToken, [
        'type' => CliToken::TYPE_API_TOKEN,
        'user_id' => $user->id,
        'team_id' => $scope === 'team' ? $project->team_id : null,
        'project_id' => $scope === 'project' ? $project->id : null,
        'expires_at' => null,
    ]);
    $keysUrl = "/api/projects/{$project->public_id}/translation-keys";
    $upload = ['entries' => [['translationKey' => 'greeting', 'sourceValue' => 'Hello', 'sourceLanguage' => 'en']]];

    $this->withToken($plainToken)->getJson('/api/cli/projects')->assertOk()->assertJsonPath('data.0.id', $project->public_id);
    $this->withToken($plainToken)->getJson($keysUrl)->assertOk();

    $project->team->users()->detach($user->id);

    $this->withToken($plainToken)->getJson('/api/cli/projects')->assertForbidden();
    $this->withToken($plainToken)->getJson('/api/cli/auth/status')->assertForbidden();
    $this->withToken($plainToken)->getJson("{$keysUrl}?includeSourceValues=1")->assertForbidden();
    $this->withToken($plainToken)->postJson($keysUrl, $upload)->assertForbidden();
    $this->assertDatabaseMissing('translation_keys', ['project_id' => $project->id]);
    expect($token->fresh()->deactivated_at)->toBeNull();
})->with(['team', 'project']);
