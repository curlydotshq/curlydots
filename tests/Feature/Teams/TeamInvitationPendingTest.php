<?php

use App\Models\Team;
use App\Models\User;
use App\Modules\Teams\Models\TeamInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;

uses(RefreshDatabase::class);

test('pending invitation returns newest invitation for user', function () {
    $team = Team::factory()->create();
    $otherTeam = Team::factory()->create();
    $user = User::factory()->create(['email' => 'invitee@example.com']);

    TeamInvitation::factory()->create([
        'team_id' => $otherTeam->id,
        'email' => 'invitee@example.com',
        'token_hash' => hash('sha256', 'older-token'),
        'created_at' => now()->subDay(),
    ]);

    $originalNewestTokenHash = hash('sha256', 'new-token');

    $newest = TeamInvitation::factory()->create([
        'team_id' => $team->id,
        'email' => 'invitee@example.com',
        'token_hash' => $originalNewestTokenHash,
        'created_at' => now(),
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson('/api/invitations/pending');

    $response->assertOk();
    $response->assertJsonPath('data.uuid', $newest->uuid);

    $issuedToken = (string) $response->json('data.token');
    expect($issuedToken)->not->toBe('');

    $newest->refresh();
    expect($newest->token_hash)->toBe(hash('sha256', $issuedToken));
    expect($newest->token_hash)->not->toBe($originalNewestTokenHash);
});

test('pending invitation returns null when none exist', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')
        ->getJson('/api/invitations/pending');

    $response->assertOk();
    $response->assertJsonPath('data', null);
});

test('registering an invited address does not reveal or change its invitation', function () {
    $invitation = TeamInvitation::factory()->create(['email' => 'invitee@example.com']);
    $originalTokenHash = $invitation->token_hash;

    $this->postJson('/register', [
        'name' => 'Attacker',
        'email' => 'invitee@example.com',
        'password' => 'attacker-password-123',
        'password_confirmation' => 'attacker-password-123',
    ])->assertCreated();

    $this->getJson('/api/invitations/pending')->assertOk()->assertJsonPath('data', null);
    expect($invitation->refresh()->token_hash)->toBe($originalTokenHash);
});

test('changing to an invited address does not reveal or change its invitation', function () {
    $user = User::factory()->create(['email' => 'attacker@example.com']);
    $invitation = TeamInvitation::factory()->create(['email' => 'invitee@example.com']);
    $originalTokenHash = $invitation->token_hash;

    $this->actingAs($user)->patchJson('/api/user/profile/email', [
        'email' => 'invitee@example.com',
        'current_password' => 'password',
    ])->assertOk();

    $this->getJson('/api/invitations/pending')->assertOk()->assertJsonPath('data', null);
    expect($invitation->refresh()->token_hash)->toBe($originalTokenHash);
});

test('verifying the invited address makes its invitation available', function () {
    $user = User::factory()->unverified()->create(['email' => 'invitee@example.com']);
    $invitation = TeamInvitation::factory()->create(['email' => 'invitee@example.com']);

    $this->actingAs($user)->get(URL::temporarySignedRoute('verification.verify', now()->addHour(), [
        'id' => $user->id,
        'hash' => sha1('invitee@example.com'),
    ]))->assertRedirect();

    $this->getJson('/api/invitations/pending')->assertOk()->assertJsonPath('data.uuid', $invitation->uuid);
});
