<?php

use App\Models\Team;
use App\Models\User;
use App\Modules\Teams\Models\TeamInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('team member can view members and invitations', function () {
    $team = Team::factory()->create();
    $owner = User::factory()->asTeamOwner($team)->create();
    $member = User::factory()->withTeam($team, 'member')->create();

    $invitation = TeamInvitation::factory()->create([
        'team_id' => $team->id,
        'inviter_id' => $owner->id,
        'email' => 'invitee@example.com',
    ]);

    $response = $this->actingAs($member, 'sanctum')
        ->getJson("/api/teams/{$team->slug}/members");

    $response->assertOk();
    $response->assertJsonStructure([
        'data' => [
            'members' => [
                '*' => ['id', 'name', 'email', 'role', 'joined_at'],
            ],
            'invitations' => [
                '*' => ['id', 'uuid', 'email', 'role', 'invited_by', 'invited_at'],
            ],
        ],
    ]);

    $response->assertJsonPath('data.invitations.0.uuid', $invitation->uuid);
});

test('non-member cannot view team members', function () {
    $team = Team::factory()->create();
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/teams/{$team->slug}/members");

    $response->assertForbidden();
});

test('expired invitations are not returned', function () {
    $team = Team::factory()->create();
    $owner = User::factory()->asTeamOwner($team)->create();

    TeamInvitation::factory()->create([
        'team_id' => $team->id,
        'inviter_id' => $owner->id,
        'expires_at' => now()->subDay(),
    ]);

    $response = $this->actingAs($owner, 'sanctum')
        ->getJson("/api/teams/{$team->slug}/members");

    $response->assertOk();
    $response->assertJsonPath('data.invitations', []);
});
