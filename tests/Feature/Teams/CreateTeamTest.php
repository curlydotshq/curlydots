<?php

use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('authenticated user can create a team and becomes owner', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson('/api/teams', [
        'name' => 'Platform Team',
    ]);

    $response->assertCreated();
    $response->assertJsonPath('data.name', 'Platform Team');
    $response->assertJsonPath('data.role', 'owner');

    $team = Team::query()->where('name', 'Platform Team')->firstOrFail();

    $this->assertDatabaseHas('team_user', [
        'team_id' => $team->id,
        'user_id' => $user->id,
        'role' => 'owner',
    ]);
});

test('create team requires authentication', function () {
    $response = $this->postJson('/api/teams', [
        'name' => 'Platform Team',
    ]);

    $response->assertUnauthorized();
});

test('create team validates required fields', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson('/api/teams', []);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['name']);
});

test('create team generates unique slug for duplicate names', function () {
    $user = User::factory()->create();

    Team::factory()->create([
        'name' => 'Platform Team',
        'slug' => 'platform-team',
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/api/teams', [
        'name' => 'Platform Team',
    ]);

    $response->assertCreated();
    expect($response->json('data.slug'))->not->toBe('platform-team');
});
