<?php

use App\Modules\CliAuth\Exceptions\CliPairingCodeGenerationFailedException;
use App\Modules\CliAuth\Models\CliPairingSession;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

function createStoredPairingSession(string $code, string $pollToken, array $overrides = []): CliPairingSession
{
    return CliPairingSession::factory()->create(array_merge([
        'pairing_code_hash' => CliPairingSession::pairingCodeHash($code),
        'poll_token_hash' => CliPairingSession::pollTokenHash($pollToken),
        'device_label' => 'MacBook',
        'fingerprint_hash' => str_repeat('a', 32),
        'cli_version' => '1.2.3',
        'status' => CliPairingSession::STATUS_PENDING,
        'scopes' => ['translations:write'],
        'user_id' => null,
        'project_id' => null,
        'expires_at' => now()->addMinutes(5),
    ], $overrides));
}

test('cli pairing create returns payload and stores hashes', function () {
    $response = $this->postJson('/api/cli/pairings', [
        'device_label' => 'MacBook',
        'fingerprint_hash' => str_repeat('a', 32),
        'cli_version' => '1.2.3',
    ]);

    $response->assertCreated();
    $response->assertJsonStructure([
        'code',
        'verification_url',
        'expires_at',
        'device_label',
        'poll_token',
    ]);

    $session = CliPairingSession::query()->firstOrFail();

    expect($session->pairing_code_hash)->toBe(
        CliPairingSession::pairingCodeHash($response->json('code'))
    );
    expect($session->poll_token_hash)->toBe(
        CliPairingSession::pollTokenHash($response->json('poll_token'))
    );
    expect($session->device_label)->toBe('MacBook');
    expect($session->fingerprint_hash)->toBe(str_repeat('a', 32));
    expect($session->cli_version)->toBe('1.2.3');
    expect($session->scopes)->toBe(['translations:write']);
});

test('cli pairing create retries until it generates a unique pending code', function () {
    createStoredPairingSession('ABCDEFGH1234', 'existing-poll-token', [
        'device_label' => 'Existing MacBook',
        'fingerprint_hash' => str_repeat('z', 32),
    ]);

    $pairingCodeAttempts = 0;

    Str::createRandomStringsUsing(function (int $length) use (&$pairingCodeAttempts): string {
        if ($length === 64) {
            return str_repeat('p', 64);
        }

        if ($length === CliPairingSession::PAIRING_CODE_LENGTH) {
            $pairingCodeAttempts++;

            return $pairingCodeAttempts === 1 ? 'ABCDEFGH1234' : 'HGFEDCBA4321';
        }

        return str_repeat('x', $length);
    });

    try {
        $response = $this->postJson('/api/cli/pairings', [
            'device_label' => 'MacBook',
            'fingerprint_hash' => str_repeat('a', 32),
            'cli_version' => '1.2.3',
        ]);

        $response->assertCreated();
        $response->assertJsonPath('code', 'HGFEDCBA4321');
        $response->assertJsonPath('poll_token', str_repeat('p', 64));

        expect(CliPairingSession::query()->count())->toBe(2);

        $newSession = CliPairingSession::query()->latest('id')->firstOrFail();

        expect($newSession->pairing_code_hash)->toBe(CliPairingSession::pairingCodeHash('HGFEDCBA4321'));
        expect($newSession->poll_token_hash)->toBe(CliPairingSession::pollTokenHash(str_repeat('p', 64)));
    } finally {
        Str::createRandomStringsNormally();
    }
});

test('cli pairing create fails after 50 duplicate pending code collisions', function () {
    createStoredPairingSession('ABCDEFGH1234', 'existing-poll-token', [
        'device_label' => 'Existing MacBook',
        'fingerprint_hash' => str_repeat('z', 32),
    ]);

    Str::createRandomStringsUsing(function (int $length): string {
        if ($length === 64) {
            return str_repeat('p', 64);
        }

        if ($length === CliPairingSession::PAIRING_CODE_LENGTH) {
            return 'ABCDEFGH1234';
        }

        return str_repeat('x', $length);
    });

    try {
        $this->withoutExceptionHandling();

        expect(fn () => $this->postJson('/api/cli/pairings', [
            'device_label' => 'MacBook',
            'fingerprint_hash' => str_repeat('a', 32),
            'cli_version' => '1.2.3',
        ]))->toThrow(CliPairingCodeGenerationFailedException::class, 'Unable to generate a unique CLI pairing code after 50 attempts.');
    } finally {
        Str::createRandomStringsNormally();
    }
});

test('cli pairing only allows one pending session for the same code hash', function () {
    $code = 'ABCDEFGH1234';

    createStoredPairingSession($code, 'poll-token-1');

    expect(fn () => createStoredPairingSession($code, 'poll-token-2', [
        'fingerprint_hash' => str_repeat('b', 32),
    ]))->toThrow(QueryException::class);
});

test('cli pairing create rejects team hint payload', function () {
    $response = $this->postJson('/api/cli/pairings', [
        'device_label' => 'MacBook',
        'fingerprint_hash' => str_repeat('a', 32),
        'cli_version' => '1.2.3',
    ]);

    $response->assertCreated();
});

test('cli pairing show returns 404 for invalid code', function () {
    $code = 'ABCDEFGH1234';
    $pollToken = 'poll-token';

    createStoredPairingSession('ZZZZZZZZ9999', $pollToken);

    $response = $this
        ->withHeader('X-Curlydots-Poll-Token', $pollToken)
        ->getJson("/api/cli/pairings/{$code}");

    $response->assertNotFound();
    $response->assertJsonPath('message', 'Pairing session not found.');
});

test('cli pairing show returns 404 for invalid poll token', function () {
    $code = 'ABCDEFGH1234';

    createStoredPairingSession($code, 'valid-token');

    $response = $this
        ->withHeader('X-Curlydots-Poll-Token', 'wrong-token')
        ->getJson("/api/cli/pairings/{$code}");

    $response->assertNotFound();
    $response->assertJsonPath('message', 'Pairing session not found.');
});

test('cli pairing show returns 404 for expired session', function () {
    $code = 'ABCDEFGH1234';
    $pollToken = 'poll-token';

    createStoredPairingSession($code, $pollToken, [
        'expires_at' => now()->subMinute(),
    ]);

    $response = $this
        ->withHeader('X-Curlydots-Poll-Token', $pollToken)
        ->getJson("/api/cli/pairings/{$code}");

    $response->assertNotFound();
    $response->assertJsonPath('message', 'Pairing session not found.');
});

test('cli pairing show returns approved payload and headers', function () {
    $code = 'ABCDEFGH1234';
    $pollToken = 'poll-token';

    $session = createStoredPairingSession($code, $pollToken, [
        'status' => CliPairingSession::STATUS_APPROVED,
    ]);

    Cache::put("cli_pairing_token:{$session->id}", [
        'accessToken' => 'token',
        'expiresAt' => now()->addDays(30)->toIso8601String(),
        'scope' => ['translations:write'],
    ], now()->addMinutes(10));

    $response = $this
        ->withHeader('X-Curlydots-Poll-Token', $pollToken)
        ->getJson("/api/cli/pairings/{$code}");

    $response->assertOk();
    $response->assertJsonPath('status', CliPairingSession::STATUS_APPROVED);
    $response->assertJsonPath('token_payload.accessToken', 'token');
});

test('cli pairing cancel marks pending session as denied', function () {
    $code = 'ABCDEFGH1234';
    $pollToken = 'poll-token';

    createStoredPairingSession($code, $pollToken);

    $response = $this
        ->withHeader('X-Curlydots-Poll-Token', $pollToken)
        ->postJson("/api/cli/pairings/{$code}/cancel");

    $response->assertOk();
    $response->assertJsonPath('status', CliPairingSession::STATUS_DENIED);
    $response->assertJsonPath('denied_reason', 'Cancelled by CLI.');

    $session = CliPairingSession::query()->firstOrFail();
    expect($session->status)->toBe(CliPairingSession::STATUS_DENIED);
    expect($session->denied_reason)->toBe('Cancelled by CLI.');
});

test('cli pairing cancel returns 404 for invalid poll token', function () {
    $code = 'ABCDEFGH1234';

    createStoredPairingSession($code, 'valid-token');

    $response = $this
        ->withHeader('X-Curlydots-Poll-Token', 'wrong-token')
        ->postJson("/api/cli/pairings/{$code}/cancel");

    $response->assertNotFound();
    $response->assertJsonPath('message', 'Pairing session not found.');
});

test('cli pairing cancel returns 404 for expired session', function () {
    $code = 'ABCDEFGH1234';
    $pollToken = 'poll-token';

    createStoredPairingSession($code, $pollToken, [
        'expires_at' => now()->subMinute(),
    ]);

    $response = $this
        ->withHeader('X-Curlydots-Poll-Token', $pollToken)
        ->postJson("/api/cli/pairings/{$code}/cancel");

    $response->assertNotFound();
    $response->assertJsonPath('message', 'Pairing session not found.');
});
