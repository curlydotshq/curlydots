<?php

use App\Models\Team;
use App\Models\User;

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

test('authenticated user can fetch their teams via api', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create(['name' => 'My Team']);
    $team->users()->attach($user->id, ['role' => 'owner']);

    $response = $this->actingAs($user, 'sanctum')->getJson('/api/teams');

    $response->assertOk();
    $response->assertJsonStructure([
        'data' => [
            '*' => ['id', 'name', 'slug', 'role'],
        ],
    ]);
    $response->assertJsonPath('data.0.name', 'My Team');
    $response->assertJsonPath('data.0.role', 'owner');
});

test('user with no teams receives empty array', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')->getJson('/api/teams');

    $response->assertOk();
    $response->assertJson(['data' => []]);
});

test('user only sees their own teams', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $userTeam = Team::factory()->create(['name' => 'User Team']);
    $userTeam->users()->attach($user->id, ['role' => 'member']);

    $otherTeam = Team::factory()->create(['name' => 'Other Team']);
    $otherTeam->users()->attach($otherUser->id, ['role' => 'owner']);

    $response = $this->actingAs($user, 'sanctum')->getJson('/api/teams');

    $response->assertOk();
    $response->assertJsonCount(1, 'data');
    $response->assertJsonPath('data.0.name', 'User Team');
});

test('unauthenticated user receives 401', function () {
    $response = $this->getJson('/api/teams');

    $response->assertUnauthorized();
});

test('teams are ordered by name', function () {
    $user = User::factory()->create();

    $teamB = Team::factory()->create(['name' => 'Beta Team']);
    $teamB->users()->attach($user->id, ['role' => 'member']);

    $teamA = Team::factory()->create(['name' => 'Alpha Team']);
    $teamA->users()->attach($user->id, ['role' => 'owner']);

    $teamC = Team::factory()->create(['name' => 'Charlie Team']);
    $teamC->users()->attach($user->id, ['role' => 'admin']);

    $response = $this->actingAs($user, 'sanctum')->getJson('/api/teams');

    $response->assertOk();
    $response->assertJsonPath('data.0.name', 'Alpha Team');
    $response->assertJsonPath('data.1.name', 'Beta Team');
    $response->assertJsonPath('data.2.name', 'Charlie Team');
});

test('authenticated user can create team via api', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson('/api/teams', [
        'name' => 'New Team',
    ]);

    $response->assertCreated();
    $response->assertJsonStructure([
        'data' => ['id', 'name', 'slug', 'role'],
        'message',
    ]);
    $response->assertJsonPath('data.name', 'New Team');
    $response->assertJsonPath('data.role', 'owner');

    $this->assertDatabaseHas('teams', ['name' => 'New Team']);
});

test('create team requires name', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson('/api/teams', []);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['name']);
});

test('create team generates unique slug', function () {
    $user = User::factory()->create();

    // Create first team
    Team::factory()->create(['name' => 'Test Team', 'slug' => 'test-team']);

    // Create team with same name
    $response = $this->actingAs($user, 'sanctum')->postJson('/api/teams', [
        'name' => 'Test Team',
    ]);

    $response->assertCreated();
    $this->assertNotEquals('test-team', $response->json('data.slug'));
});

test('unauthenticated user cannot create team', function () {
    $response = $this->postJson('/api/teams', [
        'name' => 'New Team',
    ]);

    $response->assertUnauthorized();
});

test('bearer token authentication allows access to api controller', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create(['name' => 'My Team']);
    $team->users()->attach($user->id, ['role' => 'owner']);

    $plainTextToken = $user->createToken('test-device')->plainTextToken;

    $response = $this
        ->withHeader('Authorization', "Bearer {$plainTextToken}")
        ->getJson('/api/teams');

    $response->assertOk();
    $response->assertJsonPath('data.0.name', 'My Team');
});

test('cookie session authentication allows access to api controller for stateful requests', function () {
    $user = User::factory()->withoutTwoFactor()->create();
    $team = Team::factory()->create(['name' => 'My Team']);
    $team->users()->attach($user->id, ['role' => 'owner']);

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect();

    $response = $this
        ->withHeader('Origin', 'http://curlydots.com')
        ->getJson('/api/teams');

    $response->assertOk();
    $response->assertJsonPath('data.0.name', 'My Team');
});
