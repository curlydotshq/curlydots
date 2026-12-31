<?php

use App\Models\Team;
use App\Models\User;
use App\Modules\Teams\Mail\TeamInvitationMail;
use App\Modules\Teams\Models\TeamInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

test('team owner can resend invitation', function () {
    Mail::fake();

    $team = Team::factory()->create();
    $owner = User::factory()->asTeamOwner($team)->create();
    $invitation = TeamInvitation::factory()->create([
        'team_id' => $team->id,
        'inviter_id' => $owner->id,
        'email' => 'invitee@example.com',
        'token_hash' => hash('sha256', 'original-token'),
    ]);

    $response = $this->actingAs($owner, 'sanctum')
        ->postJson("/api/teams/{$team->slug}/members/invitations/{$invitation->uuid}/resend");

    $response->assertOk();
    $response->assertJsonPath('data.email', 'invitee@example.com');
    $updatedInvitation = TeamInvitation::query()->firstOrFail();
    expect($updatedInvitation->token_hash)->not->toBe(hash('sha256', 'original-token'));

    Mail::assertSent(TeamInvitationMail::class, function (TeamInvitationMail $mail) use ($updatedInvitation): bool {
        $query = parse_url($mail->invitationUrl, PHP_URL_QUERY);

        if (! is_string($query)) {
            return false;
        }

        parse_str($query, $params);

        if (! isset($params['token']) || ! is_string($params['token'])) {
            return false;
        }

        return hash('sha256', $params['token']) === $updatedInvitation->token_hash;
    });
});

test('non-owner cannot resend invitation', function () {
    $team = Team::factory()->create();
    $member = User::factory()->withTeam($team, 'member')->create();
    $invitation = TeamInvitation::factory()->create([
        'team_id' => $team->id,
        'inviter_id' => $member->id,
    ]);

    $response = $this->actingAs($member, 'sanctum')
        ->postJson("/api/teams/{$team->slug}/members/invitations/{$invitation->uuid}/resend");

    $response->assertForbidden();
});
