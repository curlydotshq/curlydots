<?php

use App\Models\Team;
use App\Models\User;
use App\Modules\Teams\Models\TeamInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('invitation show returns details for valid token', function () {
    $team = Team::factory()->create();
    $inviter = User::factory()->asTeamOwner($team)->create();
    $rawToken = 'valid-token';
    $invitation = TeamInvitation::factory()->create([
        'team_id' => $team->id,
        'inviter_id' => $inviter->id,
        'token_hash' => hash('sha256', $rawToken),
    ]);

    $response = $this->getJson("/api/invitations/{$invitation->uuid}?token={$rawToken}");

    $response->assertOk();
    $response->assertJsonPath('data.uuid', $invitation->uuid);
    $response->assertJsonPath('data.token', $rawToken);
    $response->assertJsonPath('data.inviter.email', $inviter->email);
});

test('invitation show rejects invalid token', function () {
    $rawToken = 'real-token';
    $invitation = TeamInvitation::factory()->create([
        'token_hash' => hash('sha256', $rawToken),
    ]);

    $response = $this->getJson("/api/invitations/{$invitation->uuid}?token=wrong");

    $response->assertNotFound();
});

test('invitation show rejects expired invitation', function () {
    $rawToken = 'valid-token';
    $invitation = TeamInvitation::factory()->create([
        'token_hash' => hash('sha256', $rawToken),
        'expires_at' => now()->subDay(),
    ]);

    $response = $this->getJson("/api/invitations/{$invitation->uuid}?token={$rawToken}");

    $response->assertNotFound();
});
