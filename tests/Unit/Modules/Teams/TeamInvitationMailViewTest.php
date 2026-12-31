<?php

use App\Models\Team;
use App\Models\User;
use App\Modules\Teams\Mail\TeamInvitationMail;
use App\Modules\Teams\Models\TeamInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('team invitation mail renders view content', function () {
    $team = Team::factory()->create(['name' => 'CurlyDots']);
    $inviter = User::factory()->create(['name' => 'Ada Lovelace']);

    $invitation = TeamInvitation::factory()->create([
        'team_id' => $team->id,
        'inviter_id' => $inviter->id,
        'email' => 'invitee@example.com',
    ]);

    $mail = new TeamInvitationMail($invitation, 'https://curlydots.test/invite');
    $rendered = $mail->render();

    expect($rendered)->toContain('CurlyDots');
    expect($rendered)->toContain('Ada Lovelace');
    expect($rendered)->toContain('https://curlydots.test/invite');
});
