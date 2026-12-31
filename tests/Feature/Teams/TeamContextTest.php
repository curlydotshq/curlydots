<?php

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\Teams\Models\TeamInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * @return array{
 *     team: Team,
 *     owner: User,
 *     admin: User,
 *     member: User,
 *     outsider: User,
 *     removable_member: User,
 *     invitation: TeamInvitation,
 *     project: Project
 * }
 */
function createTeamContextFixture(): array
{
    $team = Team::factory()->create();

    $owner = User::factory()->asTeamOwner($team)->create();
    $admin = User::factory()->withTeam($team, 'admin')->create();
    $member = User::factory()->withTeam($team, 'member')->create();
    $removableMember = User::factory()->withTeam($team, 'member')->create();
    $outsider = User::factory()->create();

    $invitation = TeamInvitation::factory()->create([
        'team_id' => $team->id,
        'inviter_id' => $owner->id,
        'email' => 'invitee@example.com',
        'role' => 'member',
    ]);

    $project = Project::factory()->create([
        'team_id' => $team->id,
    ]);

    return [
        'team' => $team,
        'owner' => $owner,
        'admin' => $admin,
        'member' => $member,
        'outsider' => $outsider,
        'removable_member' => $removableMember,
        'invitation' => $invitation,
        'project' => $project,
    ];
}

test('members index authorization matrix', function () {
    $fixture = createTeamContextFixture();

    $expectations = [
        'guest' => 401,
        'outsider' => 403,
        'member' => 200,
        'admin' => 200,
        'owner' => 200,
    ];

    foreach ($expectations as $actor => $expectedStatus) {
        $request = $actor === 'guest'
            ? $this
            : $this->actingAs($fixture[$actor], 'sanctum');

        $response = $request->getJson("/api/teams/{$fixture['team']->slug}/members");

        $response->assertStatus($expectedStatus);
    }
});

test('invitation store authorization matrix', function () {
    $expectations = [
        'guest' => 401,
        'outsider' => 403,
        'member' => 403,
        'admin' => 403,
        'owner' => 201,
    ];

    foreach ($expectations as $actor => $expectedStatus) {
        $fixture = createTeamContextFixture();

        $request = $actor === 'guest'
            ? $this
            : $this->actingAs($fixture[$actor], 'sanctum');

        $response = $request->postJson("/api/teams/{$fixture['team']->slug}/members/invitations", [
            'email' => 'new-invitee@example.com',
            'role' => 'member',
        ]);

        $response->assertStatus($expectedStatus);
    }
});

test('invitation resend authorization matrix', function () {
    $expectations = [
        'guest' => 401,
        'outsider' => 403,
        'member' => 403,
        'admin' => 403,
        'owner' => 200,
    ];

    foreach ($expectations as $actor => $expectedStatus) {
        $fixture = createTeamContextFixture();

        $request = $actor === 'guest'
            ? $this
            : $this->actingAs($fixture[$actor], 'sanctum');

        $response = $request->postJson("/api/teams/{$fixture['team']->slug}/members/invitations/{$fixture['invitation']->uuid}/resend");

        $response->assertStatus($expectedStatus);
    }
});

test('invitation delete authorization matrix', function () {
    $expectations = [
        'guest' => 401,
        'outsider' => 403,
        'member' => 403,
        'admin' => 200,
        'owner' => 200,
    ];

    foreach ($expectations as $actor => $expectedStatus) {
        $fixture = createTeamContextFixture();

        $request = $actor === 'guest'
            ? $this
            : $this->actingAs($fixture[$actor], 'sanctum');

        $response = $request->deleteJson("/api/teams/{$fixture['team']->slug}/members/invitations/{$fixture['invitation']->uuid}");

        $response->assertStatus($expectedStatus);
    }
});

test('member removal authorization matrix', function () {
    $expectations = [
        'guest' => 401,
        'outsider' => 403,
        'member' => 403,
        'admin' => 200,
        'owner' => 200,
    ];

    foreach ($expectations as $actor => $expectedStatus) {
        $fixture = createTeamContextFixture();

        $request = $actor === 'guest'
            ? $this
            : $this->actingAs($fixture[$actor], 'sanctum');

        $response = $request->deleteJson("/api/teams/{$fixture['team']->slug}/members/{$fixture['removable_member']->public_id}");

        $response->assertStatus($expectedStatus);
    }
});

test('project index authorization matrix', function () {
    $expectations = [
        'guest' => 401,
        'outsider' => 403,
        'member' => 200,
        'admin' => 200,
        'owner' => 200,
    ];

    foreach ($expectations as $actor => $expectedStatus) {
        $fixture = createTeamContextFixture();

        $request = $actor === 'guest'
            ? $this
            : $this->actingAs($fixture[$actor], 'sanctum');

        $response = $request->getJson("/api/teams/{$fixture['team']->slug}/projects");

        $response->assertStatus($expectedStatus);
    }
});
