<?php

use App\Models\Team;
use App\Models\User;
use App\Modules\Teams\Mail\TeamInvitationMail;
use App\Modules\Teams\Models\TeamInvitation;
use App\Modules\Teams\Services\TeamInvitationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

test('user can accept invitation and becomes team member', function () {
    $team = Team::factory()->create();
    $user = User::factory()->create(['email' => 'invitee@example.com']);
    $rawToken = 'accept-token';
    $invitation = TeamInvitation::factory()->create([
        'team_id' => $team->id,
        'email' => 'invitee@example.com',
        'role' => 'member',
        'token_hash' => hash('sha256', $rawToken),
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/invitations/{$invitation->uuid}/accept", [
            'token' => $rawToken,
        ]);

    $response->assertOk();
    $this->assertDatabaseMissing('team_invitations', ['id' => $invitation->id]);
    $this->assertDatabaseHas('team_user', [
        'team_id' => $team->id,
        'user_id' => $user->id,
        'role' => 'member',
    ]);
});

test('user can deny invitation and it is removed', function () {
    $team = Team::factory()->create();
    $user = User::factory()->create(['email' => 'invitee@example.com']);
    $rawToken = 'deny-token';
    $invitation = TeamInvitation::factory()->create([
        'team_id' => $team->id,
        'email' => 'invitee@example.com',
        'token_hash' => hash('sha256', $rawToken),
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/invitations/{$invitation->uuid}/deny", [
            'token' => $rawToken,
        ]);

    $response->assertOk();
    $this->assertDatabaseMissing('team_invitations', ['id' => $invitation->id]);
});

test('invitation decision rejects invalid token', function () {
    $user = User::factory()->create(['email' => 'invitee@example.com']);
    $rawToken = 'real-token';
    $invitation = TeamInvitation::factory()->create([
        'email' => 'invitee@example.com',
        'token_hash' => hash('sha256', $rawToken),
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/invitations/{$invitation->uuid}/accept", [
            'token' => 'wrong',
        ]);

    $response->assertNotFound();
});

test('invitation decision rejects mismatched email', function () {
    $user = User::factory()->create(['email' => 'different@example.com']);
    $rawToken = 'real-token';
    $invitation = TeamInvitation::factory()->create([
        'email' => 'invitee@example.com',
        'token_hash' => hash('sha256', $rawToken),
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/invitations/{$invitation->uuid}/accept", [
            'token' => $rawToken,
        ]);

    $response->assertForbidden();
});

test('a new user can accept with the emailed token before verifying the address', function () {
    Mail::fake();
    $team = Team::factory()->create();
    $inviter = User::factory()->asTeamOwner($team)->create();
    app(TeamInvitationService::class)->createInvitation($team, $inviter, 'invitee@example.com', 'admin');
    $invitationUrl = Mail::sent(TeamInvitationMail::class)->sole()->invitationUrl;
    $uuid = basename((string) parse_url($invitationUrl, PHP_URL_PATH));
    $token = Str::after($invitationUrl, '?token=');

    $this->postJson('/register', [
        'name' => 'Invitee',
        'email' => 'invitee@example.com',
        'password' => 'invitee-password-123',
        'password_confirmation' => 'invitee-password-123',
    ])->assertCreated();
    $this->getJson('/api/invitations/pending')->assertOk()->assertJsonPath('data', null);

    $this->getJson("/api/invitations/{$uuid}?token={$token}")->assertOk();
    $this->postJson("/api/invitations/{$uuid}/accept", ['token' => $token])->assertOk();

    expect($team->users()->where('email', 'invitee@example.com')->sole()->pivot->role)->toBe('admin');
});
