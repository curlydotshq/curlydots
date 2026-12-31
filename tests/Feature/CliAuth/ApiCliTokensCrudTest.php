<?php

use App\Enums\CliTokenActivityEvent;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\CliAuth\Exceptions\CliTokenGenerationFailedException;
use App\Modules\CliAuth\Models\CliToken;
use Illuminate\Support\Str;

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

function createCliToken(User $user, Team $team, array $overrides = []): CliToken
{
    return CliToken::factory()
        ->apiToken()
        ->create(array_merge([
            'name' => 'CI Token',
            'scopes' => ['translations:write'],
            'user_id' => $user->id,
            'team_id' => $team->id,
            'project_id' => null,
            'expires_at' => null,
        ], $overrides));
}

test('api token list includes tokens from team admins and owners', function () {
    $team = Team::factory()->create();
    $admin = User::factory()->asTeamOwner($team)->create();
    $member = User::factory()->withTeam($team, 'member')->create();

    $adminToken = createCliToken($admin, $team);
    $memberToken = createCliToken($member, $team, ['name' => 'Member Token']);

    $response = $this
        ->actingAs($admin)
        ->getJson('/api/cli/api-tokens');

    $response->assertOk();
    $ids = collect($response->json('data'))->pluck('id');

    expect($ids)->toContain($adminToken->public_id, $memberToken->public_id);
});

test('api token list shows only owned tokens for non-admins', function () {
    $team = Team::factory()->create();
    $admin = User::factory()->asTeamOwner($team)->create();
    $member = User::factory()->withTeam($team, 'member')->create();

    $adminToken = createCliToken($admin, $team);
    $memberToken = createCliToken($member, $team, ['name' => 'Member Token']);

    $response = $this
        ->actingAs($member)
        ->getJson('/api/cli/api-tokens');

    $response->assertOk();
    $ids = collect($response->json('data'))->pluck('id');

    expect($ids)->toContain($memberToken->public_id);
    expect($ids)->not->toContain($adminToken->public_id);
});

test('api token store returns 422 when team is invalid', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();

    $response = $this
        ->actingAs($user)
        ->postJson('/api/cli/api-tokens', [
            'name' => 'Missing team',
            'team_id' => (string) Str::uuid(),
        ]);

    $response->assertStatus(422);
});

test('api token store returns 403 when user lacks team access', function () {
    $team = Team::factory()->create();
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->postJson('/api/cli/api-tokens', [
            'name' => 'No access',
            'team_id' => $team->public_id,
        ]);

    $response->assertForbidden();
});

test('api token store logs issued activity with secret suffix', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();

    $response = $this
        ->actingAs($user)
        ->postJson('/api/cli/api-tokens', [
            'name' => 'Release Token',
            'team_id' => $team->public_id,
        ]);

    $response->assertCreated();
    expect(str_starts_with((string) $response->json('token'), 'sk-'))->toBeTrue();

    $token = CliToken::query()
        ->where('public_id', $response->json('token_id'))
        ->firstOrFail();

    expect($token->team_id)->toBe($team->id);
    expect($token->project_id)->toBeNull();

    $this->assertDatabaseHas('cli_token_activities', [
        'cli_token_id' => $token->id,
        'event' => CliTokenActivityEvent::Created->value,
        'context->source' => 'api',
        'context->secret_suffix' => $response->json('secret_suffix'),
    ]);
});

test('api token store retries until it generates a unique token hash', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $duplicateBody = str_repeat('a', 40);
    $uniqueBody = str_repeat('b', 40);

    CliToken::factory()
        ->apiToken()
        ->create([
            'name' => 'Existing Token',
            'scopes' => ['translations:write'],
            'token_hash' => hash('sha256', "sk-{$duplicateBody}"),
            'secret_suffix' => 'AAAAAA',
            'user_id' => $user->id,
            'team_id' => $team->id,
            'project_id' => null,
            'expires_at' => null,
        ]);

    $tokenAttempts = 0;

    Str::createRandomStringsUsing(function (int $length) use (&$tokenAttempts, $duplicateBody, $uniqueBody): string {
        if ($length === 40) {
            $tokenAttempts++;

            return $tokenAttempts === 1 ? $duplicateBody : $uniqueBody;
        }

        return str_repeat('x', $length);
    });

    try {
        $response = $this
            ->actingAs($user)
            ->postJson('/api/cli/api-tokens', [
                'name' => 'Retry Token',
                'team_id' => $team->public_id,
            ]);

        $response->assertCreated();
        $response->assertJsonPath('token', "sk-{$uniqueBody}");

        $token = CliToken::query()
            ->where('public_id', $response->json('token_id'))
            ->firstOrFail();

        expect($token->token_hash)->toBe(hash('sha256', "sk-{$uniqueBody}"));
    } finally {
        Str::createRandomStringsNormally();
    }
});

test('api token store fails after 10 duplicate token hash collisions', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $duplicateBody = str_repeat('a', 40);

    CliToken::factory()
        ->apiToken()
        ->create([
            'name' => 'Existing Token',
            'scopes' => ['translations:write'],
            'token_hash' => hash('sha256', "sk-{$duplicateBody}"),
            'secret_suffix' => 'AAAAAA',
            'user_id' => $user->id,
            'team_id' => $team->id,
            'project_id' => null,
            'expires_at' => null,
        ]);

    Str::createRandomStringsUsing(function (int $length) use ($duplicateBody): string {
        if ($length === 40) {
            return $duplicateBody;
        }

        return str_repeat('x', $length);
    });

    try {
        $this->withoutExceptionHandling();

        expect(fn () => $this
            ->actingAs($user)
            ->postJson('/api/cli/api-tokens', [
                'name' => 'Fail Token',
                'team_id' => $team->public_id,
            ]))->toThrow(
                CliTokenGenerationFailedException::class,
                'Unable to generate a unique CLI token after 10 attempts.',
            );
    } finally {
        Str::createRandomStringsNormally();
    }
});

test('generated api token with sk prefix can access cli projects endpoint', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    $storeResponse = $this
        ->actingAs($user)
        ->postJson('/api/cli/api-tokens', [
            'name' => 'Team Access Token',
            'team_id' => $team->public_id,
        ]);

    $storeResponse->assertCreated();
    $plainToken = (string) $storeResponse->json('token');
    expect(str_starts_with($plainToken, 'sk-'))->toBeTrue();

    $projectsResponse = $this
        ->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson('/api/cli/projects');

    $projectsResponse->assertOk();
    $projectsResponse->assertJsonPath('data.0.id', $project->public_id);
});

test('api token revoke reactivate and delete log activities', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();

    $token = createCliToken($user, $team);

    $response = $this
        ->actingAs($user)
        ->patchJson("/api/cli/api-tokens/{$token->public_id}/revoke");

    $response->assertOk();
    $token->refresh();
    expect($token->deactivated_at)->not->toBeNull();
    $this->assertDatabaseHas('cli_token_activities', [
        'cli_token_id' => $token->id,
        'event' => CliTokenActivityEvent::Deactivated->value,
    ]);

    $response = $this
        ->actingAs($user)
        ->patchJson("/api/cli/api-tokens/{$token->public_id}/reactivate");

    $response->assertOk();
    $token->refresh();
    expect($token->deactivated_at)->toBeNull();
    $this->assertDatabaseHas('cli_token_activities', [
        'cli_token_id' => $token->id,
        'event' => CliTokenActivityEvent::Activated->value,
    ]);

    $response = $this
        ->actingAs($user)
        ->deleteJson("/api/cli/api-tokens/{$token->public_id}");

    $response->assertOk();
    $this->assertDatabaseMissing('cli_tokens', ['id' => $token->id]);
    $this->assertDatabaseHas('cli_token_activities', [
        'cli_token_id' => null,
        'event' => CliTokenActivityEvent::Deleted->value,
        'context->source' => 'api',
        'context->secret_suffix' => $token->secret_suffix,
    ]);
});

test('team owners can delete tokens created by other members', function () {
    $team = Team::factory()->create();
    $owner = User::factory()->asTeamOwner($team)->create();
    $member = User::factory()->withTeam($team, 'member')->create();

    $token = createCliToken($member, $team, ['name' => 'Member Token']);

    $response = $this
        ->actingAs($owner)
        ->deleteJson("/api/cli/api-tokens/{$token->public_id}");

    $response->assertOk();
    $this->assertDatabaseMissing('cli_tokens', ['id' => $token->id]);
});

test('non-admins cannot delete tokens they do not own', function () {
    $team = Team::factory()->create();
    $member = User::factory()->withTeam($team, 'member')->create();
    $otherMember = User::factory()->withTeam($team, 'member')->create();

    $token = createCliToken($otherMember, $team, ['name' => 'Other Token']);

    $response = $this
        ->actingAs($member)
        ->deleteJson("/api/cli/api-tokens/{$token->public_id}");

    $response->assertForbidden();
    $this->assertDatabaseHas('cli_tokens', ['id' => $token->id]);
});

test('api token names respect the storage limit', function (int $length, int $status): void {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $response = $this->actingAs($user)->postJson('/api/cli/api-tokens', [
        'name' => str_repeat('a', $length),
        'team_id' => $team->public_id,
    ])->assertStatus($status);
    if ($status === 422) {
        $response->assertJsonValidationErrors('name');
    }
})->with([[120, 201], [121, 422]]);

test('former members can neither see nor manage the tokens they created for the team', function (string $scope): void {
    $project = Project::factory()->create();
    $formerMember = User::factory()->create();
    $token = createCliToken($formerMember, $project->team, [
        'team_id' => $scope === 'team' ? $project->team_id : null,
        'project_id' => $scope === 'project' ? $project->id : null,
        'deactivated_at' => now(),
    ]);

    $this->actingAs($formerMember);

    $this->getJson('/api/cli/api-tokens')->assertOk()->assertJsonCount(0, 'data');
    $this->patchJson("/api/cli/api-tokens/{$token->public_id}/reactivate")->assertForbidden();
    $this->patchJson("/api/cli/api-tokens/{$token->public_id}/revoke")->assertForbidden();
    $this->deleteJson("/api/cli/api-tokens/{$token->public_id}")->assertForbidden();
    expect($token->fresh()->deactivated_at)->not->toBeNull();
})->with(['team', 'project']);

test('members can manage the project scoped tokens they created', function (): void {
    $project = Project::factory()->create();
    $member = User::factory()->withTeam($project->team, 'member')->create();
    $token = createCliToken($member, $project->team, ['team_id' => null, 'project_id' => $project->id]);

    $this->actingAs($member);

    $this->getJson('/api/cli/api-tokens')->assertOk()->assertJsonPath('data.0.id', $token->public_id);
    $this->patchJson("/api/cli/api-tokens/{$token->public_id}/revoke")->assertOk();
    $this->patchJson("/api/cli/api-tokens/{$token->public_id}/reactivate")->assertOk();
    expect($token->fresh()->deactivated_at)->toBeNull();
});

test('team admins can delete but not reactivate a former members token', function (): void {
    $team = Team::factory()->create();
    $admin = User::factory()->withTeam($team, 'admin')->create();
    $token = createCliToken(User::factory()->create(), $team, ['deactivated_at' => now()]);

    $this->actingAs($admin);

    $this->patchJson("/api/cli/api-tokens/{$token->public_id}/reactivate")
        ->assertForbidden()
        ->assertJsonPath('message', 'The creator of this token is no longer a member of the team.');
    expect($token->fresh()->deactivated_at)->not->toBeNull();
    $this->deleteJson("/api/cli/api-tokens/{$token->public_id}")->assertOk();
});

test('team admins can reactivate tokens of current members and tokens without an owner', function (bool $hasOwner): void {
    $team = Team::factory()->create();
    $admin = User::factory()->withTeam($team, 'admin')->create();
    $member = User::factory()->withTeam($team, 'member')->create();
    $token = createCliToken($member, $team, ['user_id' => $hasOwner ? $member->id : null, 'deactivated_at' => now()]);

    $this->actingAs($admin)
        ->patchJson("/api/cli/api-tokens/{$token->public_id}/reactivate")
        ->assertOk();
    expect($token->fresh()->deactivated_at)->toBeNull();
})->with(['current member' => true, 'no owner' => false]);
