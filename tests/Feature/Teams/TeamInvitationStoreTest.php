<?php

use App\Models\Team;
use App\Models\User;
use App\Modules\Teams\Mail\TeamInvitationMail;
use App\Modules\Teams\Models\TeamInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

test('team owner can invite a member', function () {
    Mail::fake();

    $team = Team::factory()->create();
    $owner = User::factory()->asTeamOwner($team)->create();

    $response = $this->actingAs($owner, 'sanctum')
        ->postJson("/api/teams/{$team->slug}/members/invitations", [
            'email' => 'invitee@example.com',
            'role' => 'member',
        ]);

    $response->assertCreated();
    $response->assertJsonPath('data.email', 'invitee@example.com');
    $response->assertJsonPath('data.role', 'member');

    $this->assertDatabaseHas('team_invitations', [
        'team_id' => $team->id,
        'email' => 'invitee@example.com',
    ]);

    $storedInvitation = TeamInvitation::query()
        ->where('team_id', $team->id)
        ->where('email', 'invitee@example.com')
        ->firstOrFail();

    Mail::assertSent(TeamInvitationMail::class, function (TeamInvitationMail $mail) use ($storedInvitation): bool {
        $query = parse_url($mail->invitationUrl, PHP_URL_QUERY);

        if (! is_string($query)) {
            return false;
        }

        parse_str($query, $params);

        if (! isset($params['token']) || ! is_string($params['token'])) {
            return false;
        }

        $token = $params['token'];

        return $token !== $storedInvitation->token_hash
            && hash('sha256', $token) === $storedInvitation->token_hash;
    });
});

test('duplicate invitation replaces existing pending invite', function () {
    Mail::fake();

    $team = Team::factory()->create();
    $owner = User::factory()->asTeamOwner($team)->create();
    $existing = TeamInvitation::factory()->create([
        'team_id' => $team->id,
        'inviter_id' => $owner->id,
        'email' => 'invitee@example.com',
    ]);

    $response = $this->actingAs($owner, 'sanctum')
        ->postJson("/api/teams/{$team->slug}/members/invitations", [
            'email' => 'invitee@example.com',
            'role' => 'admin',
        ]);

    $response->assertCreated();
    $this->assertDatabaseCount('team_invitations', 1);
    $this->assertDatabaseMissing('team_invitations', [
        'id' => $existing->id,
    ]);
});

test('non-owner cannot invite members', function () {
    $team = Team::factory()->create();
    $member = User::factory()->withTeam($team, 'member')->create();

    $response = $this->actingAs($member, 'sanctum')
        ->postJson("/api/teams/{$team->slug}/members/invitations", [
            'email' => 'invitee@example.com',
            'role' => 'member',
        ]);

    $response->assertForbidden();
});

test('invitation requires a valid email', function () {
    $team = Team::factory()->create();
    $owner = User::factory()->asTeamOwner($team)->create();

    $response = $this->actingAs($owner, 'sanctum')
        ->postJson("/api/teams/{$team->slug}/members/invitations", [
            'email' => 'not-an-email',
            'role' => 'member',
        ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['email']);
});

test('cannot invite existing team member', function () {
    $team = Team::factory()->create();
    $owner = User::factory()->asTeamOwner($team)->create();
    $existingMember = User::factory()->withTeam($team, 'member')->create();

    $response = $this->actingAs($owner, 'sanctum')
        ->postJson("/api/teams/{$team->slug}/members/invitations", [
            'email' => $existingMember->email,
            'role' => 'member',
        ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['email']);
});
