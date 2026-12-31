<?php

use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('admin can update a member role to admin', function () {
    $team = Team::factory()->create();
    $admin = User::factory()->withTeam($team, 'admin')->create();
    $member = User::factory()->withTeam($team, 'member')->create();

    $response = $this->actingAs($admin, 'sanctum')
        ->patchJson("/api/teams/{$team->slug}/members/{$member->public_id}/role", [
            'role' => 'admin',
        ]);

    $response->assertOk();
    $response->assertJsonPath('message', 'Member role updated.');
    $response->assertJsonPath('data.id', $member->public_id);
    $response->assertJsonPath('data.role', 'admin');
    $this->assertDatabaseHas('team_user', [
        'team_id' => $team->id,
        'user_id' => $member->id,
        'role' => 'admin',
    ]);
});

test('owner can downgrade an admin to member', function () {
    $team = Team::factory()->create();
    $owner = User::factory()->withTeam($team, 'owner')->create();
    $admin = User::factory()->withTeam($team, 'admin')->create();

    $response = $this->actingAs($owner, 'sanctum')
        ->patchJson("/api/teams/{$team->slug}/members/{$admin->public_id}/role", [
            'role' => 'member',
        ]);

    $response->assertOk();
    $response->assertJsonPath('data.id', $admin->public_id);
    $response->assertJsonPath('data.role', 'member');
    $this->assertDatabaseHas('team_user', [
        'team_id' => $team->id,
        'user_id' => $admin->id,
        'role' => 'member',
    ]);
});

test('member cannot update team member roles', function () {
    $team = Team::factory()->create();
    $member = User::factory()->withTeam($team, 'member')->create();
    $target = User::factory()->withTeam($team, 'member')->create();

    $response = $this->actingAs($member, 'sanctum')
        ->patchJson("/api/teams/{$team->slug}/members/{$target->public_id}/role", [
            'role' => 'admin',
        ]);

    $response->assertForbidden();
    $response->assertJsonPath('message', 'You are not allowed to update team members.');
    $this->assertDatabaseHas('team_user', [
        'team_id' => $team->id,
        'user_id' => $target->id,
        'role' => 'member',
    ]);
});

test('user cannot update their own team role', function () {
    $team = Team::factory()->create();
    $admin = User::factory()->withTeam($team, 'admin')->create();

    $response = $this->actingAs($admin, 'sanctum')
        ->patchJson("/api/teams/{$team->slug}/members/{$admin->public_id}/role", [
            'role' => 'member',
        ]);

    $response->assertForbidden();
    $response->assertJsonPath('message', 'You cannot update your own membership level.');
    $this->assertDatabaseHas('team_user', [
        'team_id' => $team->id,
        'user_id' => $admin->id,
        'role' => 'admin',
    ]);
});

test('owner role cannot be changed', function () {
    $team = Team::factory()->create();
    $owner = User::factory()->withTeam($team, 'owner')->create();
    $admin = User::factory()->withTeam($team, 'admin')->create();

    $response = $this->actingAs($admin, 'sanctum')
        ->patchJson("/api/teams/{$team->slug}/members/{$owner->public_id}/role", [
            'role' => 'member',
        ]);

    $response->assertForbidden();
    $response->assertJsonPath('message', 'You cannot change the role for a team owner.');
    $this->assertDatabaseHas('team_user', [
        'team_id' => $team->id,
        'user_id' => $owner->id,
        'role' => 'owner',
    ]);
});

test('updating non-member returns not found', function () {
    $team = Team::factory()->create();
    $admin = User::factory()->withTeam($team, 'admin')->create();
    $outsider = User::factory()->create();

    $response = $this->actingAs($admin, 'sanctum')
        ->patchJson("/api/teams/{$team->slug}/members/{$outsider->public_id}/role", [
            'role' => 'member',
        ]);

    $response->assertNotFound();
    $response->assertJsonPath('message', 'Member not found.');
});

test('role validation only allows member or admin', function () {
    $team = Team::factory()->create();
    $admin = User::factory()->withTeam($team, 'admin')->create();
    $member = User::factory()->withTeam($team, 'member')->create();

    $response = $this->actingAs($admin, 'sanctum')
        ->patchJson("/api/teams/{$team->slug}/members/{$member->public_id}/role", [
            'role' => 'owner',
        ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['role']);
    $this->assertDatabaseHas('team_user', [
        'team_id' => $team->id,
        'user_id' => $member->id,
        'role' => 'member',
    ]);
});
