<?php

use App\Models\Team;
use App\Models\User;
use App\Modules\Teams\Models\TeamInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('admin can delete a pending invitation', function () {
    $team = Team::factory()->create();
    $admin = User::factory()->withTeam($team, 'admin')->create();
    $invitation = TeamInvitation::factory()->create([
        'team_id' => $team->id,
        'inviter_id' => $admin->id,
        'email' => 'invitee@example.com',
    ]);

    $response = $this->actingAs($admin, 'sanctum')
        ->deleteJson("/api/teams/{$team->slug}/members/invitations/{$invitation->uuid}");

    $response->assertOk();
    $response->assertJsonPath('data.invitation_id', (string) $invitation->id);
    $response->assertJsonPath('message', 'Invitation deleted.');
    $this->assertDatabaseMissing('team_invitations', [
        'id' => $invitation->id,
    ]);
});

test('non-admin cannot delete invitations', function () {
    $team = Team::factory()->create();
    $member = User::factory()->withTeam($team, 'member')->create();
    $invitation = TeamInvitation::factory()->create([
        'team_id' => $team->id,
        'inviter_id' => $member->id,
    ]);

    $response = $this->actingAs($member, 'sanctum')
        ->deleteJson("/api/teams/{$team->slug}/members/invitations/{$invitation->uuid}");

    $response->assertForbidden();
});

test('deleting invitation from another team returns not found', function () {
    $team = Team::factory()->create();
    $otherTeam = Team::factory()->create();
    $admin = User::factory()->withTeam($team, 'admin')->create();
    $invitation = TeamInvitation::factory()->create([
        'team_id' => $otherTeam->id,
        'inviter_id' => $admin->id,
    ]);

    $response = $this->actingAs($admin, 'sanctum')
        ->deleteJson("/api/teams/{$team->slug}/members/invitations/{$invitation->uuid}");

    $response->assertNotFound();
});
