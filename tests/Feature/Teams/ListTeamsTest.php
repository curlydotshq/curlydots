<?php

use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('list teams returns only authenticated users teams', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $alphaTeam = Team::factory()->create(['name' => 'Alpha Team']);
    $alphaTeam->users()->attach($user->id, ['role' => 'owner']);

    $betaTeam = Team::factory()->create(['name' => 'Beta Team']);
    $betaTeam->users()->attach($user->id, ['role' => 'member']);

    $foreignTeam = Team::factory()->create(['name' => 'Foreign Team']);
    $foreignTeam->users()->attach($otherUser->id, ['role' => 'owner']);

    $response = $this->actingAs($user, 'sanctum')->getJson('/api/teams');

    $response->assertOk();
    $response->assertJsonCount(2, 'data');
    $response->assertJsonPath('data.0.name', 'Alpha Team');
    $response->assertJsonPath('data.0.role', 'owner');
    $response->assertJsonPath('data.1.name', 'Beta Team');
    $response->assertJsonPath('data.1.role', 'member');
});

test('list teams returns an empty array when user has no teams', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')->getJson('/api/teams');

    $response->assertOk();
    $response->assertJson(['data' => []]);
});

test('list teams requires authentication', function () {
    $response = $this->getJson('/api/teams');

    $response->assertUnauthorized();
});
