<?php

use App\Enums\CliTokenActivityEvent;
use App\Models\Team;
use App\Models\User;
use App\Modules\CliAuth\Exceptions\CliTokenGenerationFailedException;
use App\Modules\CliAuth\Models\CliPairingSession;
use App\Modules\CliAuth\Models\CliToken;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

function createPairingSession(string $code, array $overrides = []): CliPairingSession
{
    return CliPairingSession::factory()->create(array_merge([
        'pairing_code_hash' => CliPairingSession::pairingCodeHash($code),
        'poll_token_hash' => CliPairingSession::pollTokenHash('poll-token'),
        'device_label' => 'MacBook',
        'fingerprint_hash' => str_repeat('a', 32),
        'cli_version' => '1.2.3',
        'status' => CliPairingSession::STATUS_PENDING,
        'scopes' => ['translations:write'],
        'user_id' => null,
        'team_id' => null,
        'project_id' => null,
        'expires_at' => now()->addMinutes(5),
    ], $overrides));
}

test('pairing approval issues token, logs activity, and caches payload', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $code = 'ABCDEFGH1234';
    $session = createPairingSession($code);

    $response = $this
        ->actingAs($user)
        ->postJson('/api/cli/pair/decision', [
            'code' => $code,
            'decision' => 'approve',
            'team_id' => $team->public_id,
        ]);

    $response->assertOk();
    $response->assertJsonPath('status', CliPairingSession::STATUS_APPROVED);

    $this->assertDatabaseHas('cli_tokens', [
        'issued_via_pairing_id' => $session->id,
        'user_id' => $user->id,
        'team_id' => $team->id,
    ]);

    $this->assertDatabaseHas('cli_pairing_sessions', [
        'id' => $session->id,
        'team_id' => $team->id,
    ]);

    $token = CliToken::query()
        ->where('issued_via_pairing_id', $session->id)
        ->firstOrFail();

    $this->assertDatabaseHas('cli_token_activities', [
        'cli_token_id' => $token->id,
        'event' => CliTokenActivityEvent::Created->value,
        'context->secret_suffix' => $token->secret_suffix,
    ]);

    $cached = Cache::get("cli_pairing_token:{$session->id}");
    expect($cached)->toBeArray();
    expect($cached['accessToken'] ?? null)->not->toBeNull();
});

test('pairing approval can approve a new pending session when an older approved session has the same code hash', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $code = 'ABCDEFGH1234';

    $oldApprovedSession = CliPairingSession::factory()->create([
        'pairing_code_hash' => CliPairingSession::pairingCodeHash($code),
        'poll_token_hash' => CliPairingSession::pollTokenHash('poll-token'),
        'device_label' => 'MacBook',
        'fingerprint_hash' => str_repeat('a', 32),
        'cli_version' => '1.2.3',
        'status' => CliPairingSession::STATUS_APPROVED,
        'scopes' => ['translations:write'],
        'user_id' => null,
        'team_id' => null,
        'project_id' => null,
        'expires_at' => now()->subMinute(),
    ]);

    $pendingSession = CliPairingSession::factory()->create([
        'pairing_code_hash' => CliPairingSession::pairingCodeHash($code),
        'poll_token_hash' => CliPairingSession::pollTokenHash('poll-token-2'),
        'device_label' => 'MacBook',
        'fingerprint_hash' => str_repeat('a', 32),
        'cli_version' => '1.2.3',
        'status' => CliPairingSession::STATUS_PENDING,
        'scopes' => ['translations:write'],
        'user_id' => null,
        'team_id' => null,
        'project_id' => null,
        'expires_at' => now()->addMinutes(5),
    ]);

    $response = $this
        ->actingAs($user)
        ->postJson('/api/cli/pair/decision', [
            'code' => $code,
            'decision' => 'approve',
            'team_id' => $team->public_id,
        ]);

    $response->assertOk();
    $response->assertJsonPath('status', CliPairingSession::STATUS_APPROVED);

    $pendingSession->refresh();
    $oldApprovedSession->refresh();

    expect($pendingSession->status)->toBe(CliPairingSession::STATUS_APPROVED);
    expect($oldApprovedSession->status)->toBe(CliPairingSession::STATUS_APPROVED);

    $this->assertDatabaseHas('cli_tokens', [
        'issued_via_pairing_id' => $pendingSession->id,
        'user_id' => $user->id,
        'team_id' => $team->id,
    ]);
});

test('pairing approval cache lasts until session expiration', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $code = 'ABCDEFGH1234';
    $session = createPairingSession($code);

    $response = $this
        ->actingAs($user)
        ->postJson('/api/cli/pair/decision', [
            'code' => $code,
            'decision' => 'approve',
            'team_id' => $team->public_id,
        ]);

    $response->assertOk();

    $this->travel(3)->minutes();

    $cached = Cache::get("cli_pairing_token:{$session->id}");
    expect($cached)->toBeArray();
    expect($cached['accessToken'] ?? null)->not->toBeNull();
});

test('pairing denial returns status and reason', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $code = 'ABCDEFGH1234';
    $session = createPairingSession($code);

    $response = $this
        ->actingAs($user)
        ->postJson('/api/cli/pair/decision', [
            'code' => $code,
            'decision' => 'deny',
            'denied_reason' => 'Nope',
        ]);

    $response->assertOk();
    $response->assertJsonPath('status', CliPairingSession::STATUS_DENIED);
    $response->assertJsonPath('denied_reason', 'Nope');

    $session->refresh();
    expect($session->status)->toBe(CliPairingSession::STATUS_DENIED);
});

test('pairing approval rejects non-pending sessions', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $code = 'ABCDEFGH1234';
    $session = CliPairingSession::factory()->create([
        'pairing_code_hash' => CliPairingSession::pairingCodeHash($code),
        'poll_token_hash' => CliPairingSession::pollTokenHash('poll-token'),
        'device_label' => 'MacBook',
        'fingerprint_hash' => str_repeat('a', 32),
        'cli_version' => '1.2.3',
        'status' => CliPairingSession::STATUS_DENIED,
        'scopes' => ['translations:write'],
        'user_id' => null,
        'team_id' => null,
        'project_id' => null,
        'expires_at' => now()->addMinutes(5),
    ]);

    $response = $this
        ->actingAs($user)
        ->postJson('/api/cli/pair/decision', [
            'code' => $code,
            'decision' => 'approve',
            'team_id' => $team->public_id,
        ]);

    $response->assertStatus(409);
    $response->assertJsonPath('status', CliPairingSession::STATUS_DENIED);

    $session->refresh();
    expect($session->status)->toBe(CliPairingSession::STATUS_DENIED);
});

test('pairing approval returns 410 for expired session', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $code = 'ABCDEFGH1234';
    $session = CliPairingSession::factory()->create([
        'pairing_code_hash' => CliPairingSession::pairingCodeHash($code),
        'poll_token_hash' => CliPairingSession::pollTokenHash('poll-token'),
        'device_label' => 'MacBook',
        'fingerprint_hash' => str_repeat('a', 32),
        'cli_version' => '1.2.3',
        'status' => CliPairingSession::STATUS_PENDING,
        'scopes' => ['translations:write'],
        'user_id' => null,
        'team_id' => null,
        'project_id' => null,
        'expires_at' => now()->subMinute(),
    ]);

    $response = $this
        ->actingAs($user)
        ->postJson('/api/cli/pair/decision', [
            'code' => $code,
            'decision' => 'approve',
            'team_id' => $team->public_id,
        ]);

    $response->assertStatus(410);
    $session->refresh();
    expect($session->status)->toBe(CliPairingSession::STATUS_EXPIRED);
});

test('pairing status returns pending for active session', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $code = 'ABCDEFGH1234';
    $session = createPairingSession($code);

    $response = $this
        ->actingAs($user)
        ->getJson("/api/cli/pair/{$code}/status");

    $response->assertOk();
    $response->assertJsonPath('status', CliPairingSession::STATUS_PENDING);
});

test('pairing status returns 404 for expired session', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $code = 'ABCDEFGH1234';
    $session = CliPairingSession::factory()->create([
        'pairing_code_hash' => CliPairingSession::pairingCodeHash($code),
        'poll_token_hash' => CliPairingSession::pollTokenHash('poll-token'),
        'device_label' => 'MacBook',
        'fingerprint_hash' => str_repeat('a', 32),
        'cli_version' => '1.2.3',
        'status' => CliPairingSession::STATUS_PENDING,
        'scopes' => ['translations:write'],
        'user_id' => null,
        'team_id' => null,
        'project_id' => null,
        'expires_at' => now()->subMinute(),
    ]);

    $response = $this
        ->actingAs($user)
        ->getJson("/api/cli/pair/{$code}/status");

    $response->assertNotFound();
    $response->assertJsonPath('message', 'Pairing request not found.');
    $session->refresh();
    expect($session->status)->toBe(CliPairingSession::STATUS_EXPIRED);
});

test('pairing approval requires team id when approving', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $code = 'ABCDEFGH1234';
    $session = createPairingSession($code);

    $response = $this
        ->actingAs($user)
        ->postJson('/api/cli/pair/decision', [
            'code' => $code,
            'decision' => 'approve',
        ]);

    $response->assertStatus(422);
    $response->assertJsonValidationErrors(['team_id']);
});

test('pairing approval rejects invalid team id', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $code = 'ABCDEFGH1234';
    $session = createPairingSession($code);

    $response = $this
        ->actingAs($user)
        ->postJson('/api/cli/pair/decision', [
            'code' => $code,
            'decision' => 'approve',
            'team_id' => 'not-a-valid-team-id',
        ]);

    $response->assertStatus(422);
    $response->assertJsonValidationErrors(['team_id']);
});

test('pairing approval allows team members', function () {
    $team = Team::factory()->create();
    $member = User::factory()->withTeam($team, 'member')->create();
    $code = 'ABCDEFGH1234';
    $session = createPairingSession($code);

    $response = $this
        ->actingAs($member)
        ->postJson('/api/cli/pair/decision', [
            'code' => $code,
            'decision' => 'approve',
            'team_id' => $team->public_id,
        ]);

    $response->assertOk();
    $response->assertJsonPath('status', CliPairingSession::STATUS_APPROVED);

    $this->assertDatabaseHas('cli_tokens', [
        'team_id' => $team->id,
        'user_id' => $member->id,
    ]);
});

test('pairing approval allows team admins', function () {
    $team = Team::factory()->create();
    $admin = User::factory()->withTeam($team, 'admin')->create();
    $code = 'ABCDEFGH1234';
    $session = createPairingSession($code);

    $response = $this
        ->actingAs($admin)
        ->postJson('/api/cli/pair/decision', [
            'code' => $code,
            'decision' => 'approve',
            'team_id' => $team->public_id,
        ]);

    $response->assertOk();
    $response->assertJsonPath('status', CliPairingSession::STATUS_APPROVED);

    $this->assertDatabaseHas('cli_tokens', [
        'team_id' => $team->id,
        'user_id' => $admin->id,
    ]);
});

test('pairing approval returns 403 when user does not belong to selected team', function () {
    $team = Team::factory()->create();
    $outsider = User::factory()->create();
    $code = 'ABCDEFGH1234';
    $session = createPairingSession($code);

    $response = $this
        ->actingAs($outsider)
        ->postJson('/api/cli/pair/decision', [
            'code' => $code,
            'decision' => 'approve',
            'team_id' => $team->public_id,
        ]);

    $response->assertForbidden();
});

test('pairing approval does not create duplicate token', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $code = 'ABCDEFGH1234';
    $session = createPairingSession($code);

    $token = CliToken::factory()->create([
        'type' => CliToken::TYPE_CLI_SESSION,
        'name' => 'Existing token',
        'scopes' => ['translations:write'],
        'token_hash' => hash('sha256', 'existing-token'),
        'secret_suffix' => 'ABC123',
        'user_id' => $user->id,
        'team_id' => null,
        'project_id' => null,
        'issued_via_pairing_id' => $session->id,
        'expires_at' => now()->addDays(30),
    ]);
    $originalHash = $token->token_hash;

    $response = $this
        ->actingAs($user)
        ->postJson('/api/cli/pair/decision', [
            'code' => $code,
            'decision' => 'approve',
            'team_id' => $team->public_id,
        ]);

    $response->assertOk();
    expect(CliToken::query()->where('issued_via_pairing_id', $session->id)->count())->toBe(1);

    $cached = Cache::get("cli_pairing_token:{$session->id}");
    expect($cached)->toBeArray();

    $token->refresh();
    expect($token->token_hash)->not->toBe($originalHash);
    expect($token->team_id)->toBe($team->id);
    expect($token->project_id)->toBeNull();
    expect(hash('sha256', (string) ($cached['accessToken'] ?? '')))->toBe($token->token_hash);

    // No new activity should be logged since token already exists
    $this->assertDatabaseMissing('cli_token_activities', [
        'cli_token_id' => $token->id,
        'event' => CliTokenActivityEvent::Created->value,
    ]);
});

test('pairing approval retries until it generates a unique token hash for a new token', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $code = 'ABCDEFGH1234';
    $session = createPairingSession($code);
    $duplicateBody = str_repeat('a', 40);
    $uniqueBody = str_repeat('b', 40);

    CliToken::factory()->create([
        'type' => CliToken::TYPE_CLI_SESSION,
        'name' => 'Existing token',
        'scopes' => ['translations:write'],
        'token_hash' => hash('sha256', $duplicateBody),
        'secret_suffix' => 'AAAAAA',
        'user_id' => $user->id,
        'team_id' => $team->id,
        'project_id' => null,
        'expires_at' => now()->addDays(30),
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
            ->postJson('/api/cli/pair/decision', [
                'code' => $code,
                'decision' => 'approve',
                'team_id' => $team->public_id,
            ]);

        $response->assertOk();

        $token = CliToken::query()
            ->where('issued_via_pairing_id', $session->id)
            ->firstOrFail();

        expect($token->token_hash)->toBe(hash('sha256', $uniqueBody));

        $cached = Cache::get("cli_pairing_token:{$session->id}");
        expect($cached)->toBeArray();
        expect($cached['accessToken'] ?? null)->toBe($uniqueBody);
    } finally {
        Str::createRandomStringsNormally();
    }
});

test('pairing approval retries until it generates a unique token hash for an existing token', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $code = 'ABCDEFGH1234';
    $session = createPairingSession($code);
    $duplicateBody = str_repeat('c', 40);
    $uniqueBody = str_repeat('d', 40);

    $token = CliToken::factory()->create([
        'type' => CliToken::TYPE_CLI_SESSION,
        'name' => 'Existing token',
        'scopes' => ['translations:write'],
        'token_hash' => hash('sha256', 'existing-token'),
        'secret_suffix' => 'ABC123',
        'user_id' => $user->id,
        'team_id' => null,
        'project_id' => null,
        'issued_via_pairing_id' => $session->id,
        'expires_at' => now()->addDays(30),
    ]);

    CliToken::factory()->create([
        'type' => CliToken::TYPE_CLI_SESSION,
        'name' => 'Colliding token',
        'scopes' => ['translations:write'],
        'token_hash' => hash('sha256', $duplicateBody),
        'secret_suffix' => 'BBBBBB',
        'user_id' => $user->id,
        'team_id' => $team->id,
        'project_id' => null,
        'expires_at' => now()->addDays(30),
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
            ->postJson('/api/cli/pair/decision', [
                'code' => $code,
                'decision' => 'approve',
                'team_id' => $team->public_id,
            ]);

        $response->assertOk();

        $token->refresh();
        expect($token->token_hash)->toBe(hash('sha256', $uniqueBody));

        $cached = Cache::get("cli_pairing_token:{$session->id}");
        expect($cached)->toBeArray();
        expect($cached['accessToken'] ?? null)->toBe($uniqueBody);
    } finally {
        Str::createRandomStringsNormally();
    }
});

test('pairing approval fails after 10 duplicate token hash collisions', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $code = 'ABCDEFGH1234';
    $duplicateBody = str_repeat('e', 40);

    createPairingSession($code);

    CliToken::factory()->create([
        'type' => CliToken::TYPE_CLI_SESSION,
        'name' => 'Colliding token',
        'scopes' => ['translations:write'],
        'token_hash' => hash('sha256', $duplicateBody),
        'secret_suffix' => 'CCCCCC',
        'user_id' => $user->id,
        'team_id' => $team->id,
        'project_id' => null,
        'expires_at' => now()->addDays(30),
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
            ->postJson('/api/cli/pair/decision', [
                'code' => $code,
                'decision' => 'approve',
                'team_id' => $team->public_id,
            ]))->toThrow(
                CliTokenGenerationFailedException::class,
                'Unable to generate a unique CLI token after 10 attempts.',
            );
    } finally {
        Str::createRandomStringsNormally();
    }
});

test('cli pair status rate limiter uses authenticated user id', function () {
    $user = User::factory()->create();
    $code = 'ABCDEFGH1234';

    $request = Request::create("/api/cli/pair/{$code}/status", 'GET');
    $request->setUserResolver(static fn () => $user);
    $request->setRouteResolver(static function () use ($request, $code): Route {
        $route = new Route(['GET'], '/api/cli/pair/{code}/status', static fn () => null);
        $route->bind($request);
        $route->setParameter('code', $code);

        return $route;
    });

    $limiter = app(RateLimiter::class)->limiter('cli-pair.status');

    expect($limiter)->not->toBeNull();
    $limit = $limiter($request);
    expect($limit->key)->toBe("{$code}|{$user->id}");
    expect($limit->maxAttempts)->toBe(120);
});

test('changing the code or fingerprint does not avoid the pairing limits of an address', function (string $name) {
    $limiter = app(RateLimiter::class)->limiter($name);
    $keys = fn (string $value): array => collect($limiter(Request::create('/api/cli/pairings', 'POST', [
        'fingerprint_hash' => $value, 'poll_token' => $value,
    ], server: ['REMOTE_ADDR' => '203.0.113.7'])))->pluck('key')->all();

    expect(array_values(array_intersect($keys('one'), $keys('two'))))->toBe(['ip:203.0.113.7']);
})->with(['cli-pairings.store', 'cli-pairings.show', 'cli-pairings.cancel']);
