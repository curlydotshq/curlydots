<?php

use App\Enums\CliTokenActivityEvent;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\CliAuth\Models\CliToken;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('admin can remove another member', function () {
    $team = Team::factory()->create();
    $admin = User::factory()->withTeam($team, 'admin')->create();
    $member = User::factory()->withTeam($team, 'member')->create();

    $response = $this->actingAs($admin, 'sanctum')
        ->deleteJson("/api/teams/{$team->slug}/members/{$member->public_id}");

    $response->assertOk();
    $response->assertJsonPath('data.member_id', $member->public_id);
    $response->assertJsonPath('message', 'Member removed.');
    $this->assertDatabaseMissing('team_user', [
        'team_id' => $team->id,
        'user_id' => $member->id,
    ]);
});

test('admin can remove another admin', function () {
    $team = Team::factory()->create();
    $admin = User::factory()->withTeam($team, 'admin')->create();
    $otherAdmin = User::factory()->withTeam($team, 'admin')->create();

    $response = $this->actingAs($admin, 'sanctum')
        ->deleteJson("/api/teams/{$team->slug}/members/{$otherAdmin->public_id}");

    $response->assertOk();
    $response->assertJsonPath('data.member_id', $otherAdmin->public_id);
    $this->assertDatabaseMissing('team_user', [
        'team_id' => $team->id,
        'user_id' => $otherAdmin->id,
    ]);
});

test('team owner cannot be removed', function (string $callerRole) {
    $team = Team::factory()->create();
    $owner = User::factory()->withTeam($team, 'owner')->create();
    $caller = User::factory()->withTeam($team, $callerRole)->create();

    $response = $this->actingAs($caller, 'sanctum')
        ->deleteJson("/api/teams/{$team->slug}/members/{$owner->public_id}");

    $response->assertForbidden();
    $response->assertJsonPath('message', 'You cannot remove a team owner.');
    $this->assertDatabaseHas('team_user', [
        'team_id' => $team->id,
        'user_id' => $owner->id,
        'role' => 'owner',
    ]);
})->with(['admin', 'owner']);

test('admin cannot remove themselves', function () {
    $team = Team::factory()->create();
    $admin = User::factory()->withTeam($team, 'admin')->create();

    $response = $this->actingAs($admin, 'sanctum')
        ->deleteJson("/api/teams/{$team->slug}/members/{$admin->public_id}");

    $response->assertForbidden();
    $response->assertJsonPath('message', 'You cannot remove yourself from the team.');
    $this->assertDatabaseHas('team_user', [
        'team_id' => $team->id,
        'user_id' => $admin->id,
    ]);
});

test('non-admin cannot remove members', function () {
    $team = Team::factory()->create();
    $member = User::factory()->withTeam($team, 'member')->create();
    $target = User::factory()->withTeam($team, 'member')->create();

    $response = $this->actingAs($member, 'sanctum')
        ->deleteJson("/api/teams/{$team->slug}/members/{$target->public_id}");

    $response->assertForbidden();
});

test('removing non-member returns not found', function () {
    $team = Team::factory()->create();
    $admin = User::factory()->withTeam($team, 'admin')->create();
    $outsider = User::factory()->create();

    $response = $this->actingAs($admin, 'sanctum')
        ->deleteJson("/api/teams/{$team->slug}/members/{$outsider->public_id}");

    $response->assertNotFound();
});

test('removing a member deactivates only their tokens for that team', function (): void {
    $team = Team::factory()->create();
    $otherTeam = Team::factory()->create();
    $project = Project::factory()->create(['team_id' => $team->id]);
    $otherProject = Project::factory()->create(['team_id' => $otherTeam->id]);
    $admin = User::factory()->withTeam($team, 'admin')->create();
    $member = User::factory()->withTeam($team, 'member')->withTeam($otherTeam, 'member')->create();

    $revoked = [
        CliToken::factory()->apiToken()->create(['user_id' => $member->id, 'team_id' => $team->id, 'expires_at' => null]),
        CliToken::factory()->create(['user_id' => $member->id, 'team_id' => $team->id]),
        CliToken::factory()->apiToken()->create(['user_id' => $member->id, 'project_id' => $project->id]),
    ];
    $kept = [
        CliToken::factory()->apiToken()->create(['user_id' => $member->id, 'team_id' => $otherTeam->id]),
        CliToken::factory()->apiToken()->create(['user_id' => $member->id, 'project_id' => $otherProject->id]),
        CliToken::factory()->create(['user_id' => $member->id]),
        CliToken::factory()->apiToken()->create(['user_id' => $admin->id, 'team_id' => $team->id]),
        CliToken::factory()->apiToken()->create(['user_id' => null, 'team_id' => $team->id]),
    ];

    $this->actingAs($admin, 'sanctum')
        ->deleteJson("/api/teams/{$team->slug}/members/{$member->public_id}")
        ->assertOk();

    foreach ($revoked as $token) {
        expect($token->fresh()->deactivated_at)->not->toBeNull();
        $this->assertDatabaseHas('cli_token_activities', [
            'cli_token_id' => $token->id,
            'event' => CliTokenActivityEvent::Deactivated->value,
            'context->performed_by_user_id' => $admin->id,
        ]);
    }
    foreach ($kept as $token) {
        expect($token->fresh()->deactivated_at)->toBeNull();
    }
});

test('a removed members token stays deactivated after they rejoin', function (): void {
    $team = Team::factory()->create();
    $admin = User::factory()->withTeam($team, 'admin')->create();
    $member = User::factory()->withTeam($team, 'member')->create();
    CliToken::factory()->apiToken()->create([
        'user_id' => $member->id, 'team_id' => $team->id, 'token_hash' => hash('sha256', 'sk-old'), 'expires_at' => null,
    ]);

    $this->actingAs($admin, 'sanctum')
        ->deleteJson("/api/teams/{$team->slug}/members/{$member->public_id}")
        ->assertOk();
    $team->users()->attach($member->id, ['role' => 'member']);

    $this->withToken('sk-old')->getJson('/api/cli/projects')->assertForbidden();
});
