<?php

use App\Models\Team;
use App\Models\User;
use App\Modules\AiCredentials\Enums\AiKeyProvider;
use App\Modules\AiCredentials\Enums\TeamAiProviderKeyStatus;
use App\Modules\AiCredentials\Models\TeamAiProviderKey;
use App\Modules\AiCredentials\Services\KeyDeployment;
use App\Modules\AiCredentials\Services\TeamAiKeyVault;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

const API_CANARY = 'sk-proj-CANARYz1x2c3v4b5n6m7a8s9d0f1g2h3j4k5l6';

beforeEach(function () {
    useAiCredentialKeys();
    Http::preventStrayRequests();

    $this->team = Team::factory()->create(['slug' => 'acme']);
    $this->owner = User::factory()->create(['name' => 'Olive Owner']);
    $this->team->users()->attach($this->owner->id, ['role' => 'owner']);
});

function memberOf(Team $team, string $role): User
{
    $user = User::factory()->create();
    $team->users()->attach($user->id, ['role' => $role]);

    return $user;
}

test('a team without its own key reports that, and which providers it can bring a key for', function () {
    $this->actingAs($this->owner)
        ->getJson('/api/teams/acme/ai-provider-key')
        ->assertOk()
        ->assertExactJson([
            'data' => [
                'available' => true,
                'can_manage' => true,
                'entitled' => true,
                'encrypted_connection' => true,
                'post_quantum_connection' => null,
                'post_quantum_connection_required' => false,
                'vault_public_key' => null,
                'vault_team_id' => (string) $this->team->id,
                'vault_operation' => null,
                'key' => null,
                'providers' => [
                    ['id' => 'openai', 'label' => 'OpenAI'],
                    ['id' => 'anthropic', 'label' => 'Anthropic'],
                    ['id' => 'gemini', 'label' => 'Google Gemini'],
                ],
            ],
            'message' => null,
        ]);
});

test('the owner stores a key and gets back only a description of it', function () {
    $response = $this->actingAs($this->owner)
        ->putJson('/api/teams/acme/ai-provider-key', ['provider' => 'anthropic', 'api_key' => API_CANARY])
        ->assertOk()
        ->assertJsonPath('data.key.provider', 'anthropic')
        ->assertJsonPath('data.key.provider_label', 'Anthropic')
        ->assertJsonPath('data.key.key_hint', 'k5l6')
        ->assertJsonPath('data.key.status', 'active')
        ->assertJsonPath('data.key.added_by', 'Olive Owner')
        ->assertJsonPath('data.key.last_used_at', null);

    expect($response->getContent())->not->toContain('CANARY')->not->toContain('cdk1.');

    $stored = TeamAiProviderKey::query()->sole();

    expect($stored->team_id)->toBe($this->team->id)
        ->and($stored->provider)->toBe(AiKeyProvider::Anthropic)
        ->and($stored->created_by_user_id)->toBe($this->owner->id)
        ->and($stored->encrypted_key)->toStartWith('cdk1.')->not->toContain('CANARY')
        ->and(app(TeamAiKeyVault::class)->reveal($stored)->reveal())->toBe(API_CANARY);
});

test('reading the settings later never returns the key, to any role', function (string $role) {
    TeamAiProviderKey::factory()->for($this->team)->withKey(API_CANARY)->create();

    $response = $this->actingAs(memberOf($this->team, $role), 'sanctum')
        ->getJson('/api/teams/acme/ai-provider-key')
        ->assertOk()
        ->assertJsonPath('data.key.key_hint', 'k5l6')
        ->assertJsonPath('data.can_manage', $role === 'owner');

    expect($response->getContent())->not->toContain('CANARY')->not->toContain('cdk1.');
    expect(array_keys($response->json('data.key')))->toEqualCanonicalizing([
        'provider', 'provider_label', 'model', 'default_model', 'key_hint', 'status', 'added_by', 'added_at', 'last_used_at', 'rejected_at',
    ]);
})->with(['owner', 'admin', 'member']);

test('only the owner can store or remove the key', function (string $role) {
    $existing = TeamAiProviderKey::factory()->for($this->team)->create();
    $user = memberOf($this->team, $role);

    $this->actingAs($user)
        ->putJson('/api/teams/acme/ai-provider-key', ['provider' => 'openai', 'api_key' => API_CANARY])
        ->assertForbidden();
    $this->actingAs($user)
        ->deleteJson('/api/teams/acme/ai-provider-key')
        ->assertForbidden();

    expect(TeamAiProviderKey::query()->sole()->encrypted_key)->toBe($existing->encrypted_key);
})->with(['admin', 'member']);

test('people outside the team and signed-out visitors get nothing', function () {
    TeamAiProviderKey::factory()->for($this->team)->create();
    $outsider = User::factory()->create();
    $ownerOfAnotherTeam = memberOf(Team::factory()->create(), 'owner');

    $this->getJson('/api/teams/acme/ai-provider-key')->assertUnauthorized();
    $this->putJson('/api/teams/acme/ai-provider-key', ['provider' => 'openai', 'api_key' => API_CANARY])->assertUnauthorized();
    $this->deleteJson('/api/teams/acme/ai-provider-key')->assertUnauthorized();

    foreach ([$outsider, $ownerOfAnotherTeam] as $user) {
        $this->actingAs($user)->getJson('/api/teams/acme/ai-provider-key')->assertForbidden();
        $this->actingAs($user)
            ->putJson('/api/teams/acme/ai-provider-key', ['provider' => 'openai', 'api_key' => API_CANARY])
            ->assertForbidden();
        $this->actingAs($user)->deleteJson('/api/teams/acme/ai-provider-key')->assertForbidden();
    }

    expect(TeamAiProviderKey::query()->count())->toBe(1);
});

test('storing a second key replaces the first, also across providers', function () {
    $this->actingAs($this->owner)
        ->putJson('/api/teams/acme/ai-provider-key', ['provider' => 'openai', 'api_key' => 'sk-proj-first-key-aaaaaaaaaaaaaaaaaaaaaaaaaaaa'])
        ->assertOk();
    $this->actingAs($this->owner)
        ->putJson('/api/teams/acme/ai-provider-key', ['provider' => 'gemini', 'api_key' => 'AIzaSy-second-key-bbbbbbbbbbbbbbbbbbbbbbbb'])
        ->assertOk()
        ->assertJsonPath('data.key.provider', 'gemini')
        ->assertJsonPath('data.key.key_hint', 'bbbb');

    $stored = TeamAiProviderKey::query()->sole();

    expect($stored->provider)->toBe(AiKeyProvider::Gemini)
        ->and(app(TeamAiKeyVault::class)->reveal($stored)->reveal())->toBe('AIzaSy-second-key-bbbbbbbbbbbbbbbbbbbbbbbb');
});

test('replacing a rejected key makes the team usable again', function () {
    TeamAiProviderKey::factory()->for($this->team)->rejected()->create();

    $this->actingAs($this->owner)
        ->putJson('/api/teams/acme/ai-provider-key', ['provider' => 'openai', 'api_key' => API_CANARY])
        ->assertOk()
        ->assertJsonPath('data.key.status', 'active')
        ->assertJsonPath('data.key.rejected_at', null);

    expect(TeamAiProviderKey::query()->sole()->status)->toBe(TeamAiProviderKeyStatus::Active);
});

test('the owner removes the key and the ciphertext is gone from the database', function () {
    TeamAiProviderKey::factory()->for($this->team)->create();

    $this->actingAs($this->owner)
        ->deleteJson('/api/teams/acme/ai-provider-key')
        ->assertOk()
        ->assertJsonPath('data.key', null)
        ->assertJsonPath('message', 'The key was removed.');

    expect(TeamAiProviderKey::query()->count())->toBe(0);

    $this->actingAs($this->owner)
        ->deleteJson('/api/teams/acme/ai-provider-key')
        ->assertOk()
        ->assertJsonPath('message', 'There was no key to remove.');
});

test('deleting the team deletes its key', function () {
    TeamAiProviderKey::factory()->for($this->team)->create();

    $this->team->delete();

    expect(TeamAiProviderKey::query()->count())->toBe(0);
});

test('a key the provider does not accept is not stored', function () {
    $this->actingAs($this->owner)
        ->putJson('/api/teams/acme/ai-provider-key', ['provider' => 'openai', 'api_key' => 'sk-proj-invalid-CANARY-aaaaaaaaaaaaaaaaaaaa'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['api_key' => 'OpenAI does not accept this key'])
        ->assertDontSee('CANARY');

    expect(TeamAiProviderKey::query()->count())->toBe(0);
});

test('input that cannot be a key is refused before anything is sent to a provider', function (array $payload, string $field) {
    $response = $this->actingAs($this->owner)
        ->putJson('/api/teams/acme/ai-provider-key', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);

    expect($response->getContent())->not->toContain('CANARY');
    expect(TeamAiProviderKey::query()->count())->toBe(0);
})->with([
    'missing key' => [['provider' => 'openai'], 'api_key'],
    'too short' => [['provider' => 'openai', 'api_key' => 'sk-CANARY'], 'api_key'],
    'too long' => [['provider' => 'openai', 'api_key' => 'sk-CANARY'.str_repeat('a', 520)], 'api_key'],
    'a line break that would inject a header' => [['provider' => 'openai', 'api_key' => "sk-proj-CANARYaaaaaaaaaaaaaaaa\r\nX-Injected: 1"], 'api_key'],
    'spaces' => [['provider' => 'openai', 'api_key' => 'sk-proj-CANARY aaaaaaaaaaaaaaaaaaaa'], 'api_key'],
    'non-ASCII characters' => [['provider' => 'openai', 'api_key' => 'sk-proj-CANARYäaaaaaaaaaaaaaaaaaaa'], 'api_key'],
    'not a string' => [['provider' => 'openai', 'api_key' => ['sk-proj-CANARYaaaaaaaaaaaaaaaaaaaa']], 'api_key'],
    'a provider teams cannot bring keys for' => [['provider' => 'mistral', 'api_key' => API_CANARY], 'provider'],
    'missing provider' => [['api_key' => API_CANARY], 'provider'],
]);

test('whitespace around a pasted key is dropped before it is stored', function () {
    $this->actingAs($this->owner)
        ->putJson('/api/teams/acme/ai-provider-key', ['provider' => 'openai', 'api_key' => '  '.API_CANARY."\r\n"])
        ->assertOk();

    expect(app(TeamAiKeyVault::class)->reveal(TeamAiProviderKey::query()->sole())->reveal())->toBe(API_CANARY);
});

test('an installation without a master key cannot store team keys', function () {
    config(['ai_credentials.master_key' => null]);

    $this->actingAs($this->owner)
        ->getJson('/api/teams/acme/ai-provider-key')
        ->assertOk()
        ->assertJsonPath('data.available', false);

    $this->actingAs($this->owner)
        ->putJson('/api/teams/acme/ai-provider-key', ['provider' => 'openai', 'api_key' => API_CANARY])
        ->assertStatus(503)
        ->assertDontSee('CANARY');

    expect(TeamAiProviderKey::query()->count())->toBe(0);
});

test('a web process that can only seal keys still stores them', function () {
    useAiCredentialKeys(sealed: true, canDecrypt: false);

    $this->actingAs($this->owner)
        ->putJson('/api/teams/acme/ai-provider-key', ['provider' => 'openai', 'api_key' => API_CANARY])
        ->assertOk()
        ->assertJsonPath('data.key.key_hint', 'k5l6');

    expect(explode('.', TeamAiProviderKey::query()->sole()->encrypted_key)[2])->toMatch('/\A[0-9a-f]{16}\z/');
});

test('the settings report whether the connection used post-quantum key exchange', function (?string $group, ?bool $expected) {
    $headers = $group === null ? [] : ['X-TLS-Key-Exchange-Group' => $group];

    $this->actingAs($this->owner)
        ->getJson('/api/teams/acme/ai-provider-key', $headers)
        ->assertOk()
        ->assertJsonPath('data.post_quantum_connection', $expected);
})->with([
    'hybrid ML-KEM' => ['X25519MLKEM768', true],
    'hybrid ML-KEM, other spelling' => ['x25519mlkem768', true],
    'classical X25519' => ['X25519', false],
    'classical P-256' => ['P-256', false],
    'the withdrawn Kyber draft' => ['X25519Kyber768Draft00', false],
    'no report from the proxy' => [null, null],
]);

test('when post-quantum connections are required, a key from any other connection is not stored', function (?string $group) {
    config(['ai_credentials.transport.require_post_quantum_inbound' => true]);
    $headers = $group === null ? [] : ['X-TLS-Key-Exchange-Group' => $group];

    $this->actingAs($this->owner)
        ->putJson('/api/teams/acme/ai-provider-key', ['provider' => 'openai', 'api_key' => API_CANARY], $headers)
        ->assertForbidden()
        ->assertDontSee('CANARY');

    expect(TeamAiProviderKey::query()->count())->toBe(0);
})->with([
    'classical' => ['X25519'],
    'unknown' => [null],
]);

test('when post-quantum connections are required, a key from such a connection is stored', function () {
    config(['ai_credentials.transport.require_post_quantum_inbound' => true]);

    $this->actingAs($this->owner)
        ->putJson('/api/teams/acme/ai-provider-key', ['provider' => 'openai', 'api_key' => API_CANARY], ['X-TLS-Key-Exchange-Group' => 'X25519MLKEM768'])
        ->assertOk()
        ->assertJsonPath('data.post_quantum_connection', true)
        ->assertJsonPath('data.post_quantum_connection_required', true);

    expect(TeamAiProviderKey::query()->count())->toBe(1);
});

test('where the guarantees are required, a key is accepted over HTTPS only', function (string $url, array $headers, ?string $trustedProxies, bool $accepted) {
    config([
        'ai_credentials.require_deployment_guarantees' => true,
        'ai_credentials.attestations' => implode(',', array_keys(KeyDeployment::ATTESTATIONS)),
        'ai_credentials.worker.queue' => 'ai-keys',
        'ai_credentials.sealing.public_key' => base64_encode(sodium_crypto_box_publickey(sodium_crypto_box_keypair())),
        'app.debug' => false,
        'session.secure' => true,
        'external_services.mode' => 'live',
        'trustedproxy.proxies' => $trustedProxies,
    ]);
    Http::fake(['api.openai.com/*' => Http::response(['data' => []], 200)]);

    expect(app(KeyDeployment::class)->failures())->toBe([]);

    $response = $this->actingAs($this->owner)
        ->putJson($url, ['provider' => 'openai', 'api_key' => API_CANARY], $headers)
        ->assertStatus($accepted ? 200 : 403);

    expect(TeamAiProviderKey::query()->count())->toBe($accepted ? 1 : 0)
        ->and($response->getContent())->not->toContain(API_CANARY);

    $this->actingAs($this->owner)
        ->getJson($url, $headers)
        ->assertOk()
        ->assertJsonPath('data.encrypted_connection', $accepted);

    if (! $accepted) {
        expect($response->json('message'))->toContain('not encrypted');
        Http::assertNothingSent();
    }
})->with([
    'HTTPS' => ['https://localhost/api/teams/acme/ai-provider-key', [], null, true],
    'plain HTTP' => ['http://localhost/api/teams/acme/ai-provider-key', [], null, false],
    'plain HTTP that claims to be forwarded HTTPS, from an untrusted address' => ['http://localhost/api/teams/acme/ai-provider-key', ['X-Forwarded-Proto' => 'https'], null, false],
    'forwarded HTTPS from the trusted proxy' => ['http://localhost/api/teams/acme/ai-provider-key', ['X-Forwarded-Proto' => 'https'], '*', true],
    'forwarded plain HTTP from the trusted proxy' => ['http://localhost/api/teams/acme/ai-provider-key', ['X-Forwarded-Proto' => 'http'], '*', false],
]);

test('local development, where the guarantees are off, may store keys over plain HTTP', function () {
    $this->actingAs($this->owner)
        ->putJson('http://localhost/api/teams/acme/ai-provider-key', ['provider' => 'openai', 'api_key' => API_CANARY])
        ->assertOk()
        ->assertJsonPath('data.encrypted_connection', true);
});

test('without an edge secret a production deployment believes no key exchange header, which anyone could have sent', function () {
    config(['ai_credentials.transport.edge_secret' => null]);
    $this->app->detectEnvironment(fn (): string => 'production');

    $this->actingAs($this->owner)
        ->withHeaders(['X-TLS-Key-Exchange-Group' => 'X25519MLKEM768'])
        ->getJson('/api/teams/acme/ai-provider-key')
        ->assertOk()
        ->assertJsonPath('data.post_quantum_connection', null)
        ->assertJsonPath('data.post_quantum_connection_required', false);
});

test('storing keys is rate limited', function () {
    foreach (range(1, 10) as $attempt) {
        $this->actingAs($this->owner)
            ->putJson('/api/teams/acme/ai-provider-key', ['provider' => 'openai', 'api_key' => 'sk-proj-invalid-aaaaaaaaaaaaaaaaaaaaaaaa'])
            ->assertUnprocessable();
    }

    $this->actingAs($this->owner)
        ->putJson('/api/teams/acme/ai-provider-key', ['provider' => 'openai', 'api_key' => API_CANARY])
        ->assertTooManyRequests();
});

test('a personal access token cannot store, replace or remove the key, whatever its abilities are', function (array $abilities) {
    TeamAiProviderKey::factory()->for($this->team)->forProvider(AiKeyProvider::Anthropic)->create();
    $before = TeamAiProviderKey::query()->sole();
    $token = $this->owner->createToken('cli', $abilities)->plainTextToken;

    $this->withToken($token)
        ->putJson('/api/teams/acme/ai-provider-key', ['provider' => 'openai', 'api_key' => API_CANARY])
        ->assertForbidden()
        ->assertJsonPath('message', 'Sign in to CurlyDots in a browser to do this. API tokens cannot do this.');

    $this->withToken($token)
        ->deleteJson('/api/teams/acme/ai-provider-key')
        ->assertForbidden();

    $after = TeamAiProviderKey::query()->sole();

    expect($after->version)->toBe($before->version)
        ->and($after->provider)->toBe(AiKeyProvider::Anthropic)
        ->and($after->encrypted_key)->toBe($before->encrypted_key);

    Http::assertNothingSent();
})->with([
    'read-only MCP token' => [['mcp:read']],
    'MCP write token' => [['mcp:read', 'mcp:write']],
    'token with every ability' => [['*']],
    'token without abilities' => [[]],
]);

test('a personal access token can still read the description of the key, which never includes the key', function () {
    TeamAiProviderKey::factory()->for($this->team)->withKey(API_CANARY)->create();
    $token = $this->owner->createToken('cli', ['mcp:read'])->plainTextToken;

    $response = $this->withToken($token)
        ->getJson('/api/teams/acme/ai-provider-key')
        ->assertOk()
        ->assertJsonPath('data.key.key_hint', 'k5l6');

    expect($response->getContent())->not->toContain(API_CANARY);
});

test('the key exchange header counts only when the request carries the edge secret', function (array $headers, ?bool $reported, int $status) {
    config([
        'ai_credentials.transport.require_post_quantum_inbound' => true,
        'ai_credentials.transport.edge_secret' => 'edge-secret-0123456789abcdef0123456789abcdef',
    ]);

    $this->actingAs($this->owner)
        ->withHeaders($headers)
        ->getJson('/api/teams/acme/ai-provider-key')
        ->assertOk()
        ->assertJsonPath('data.post_quantum_connection', $reported);

    $this->actingAs($this->owner)
        ->withHeaders($headers)
        ->putJson('/api/teams/acme/ai-provider-key', ['provider' => 'openai', 'api_key' => API_CANARY])
        ->assertStatus($status);

    expect(TeamAiProviderKey::query()->count())->toBe($status === 200 ? 1 : 0);
})->with([
    'header sent by anyone, without the secret' => [['X-TLS-Key-Exchange-Group' => 'X25519MLKEM768'], null, 403],
    'header with a wrong secret' => [['X-TLS-Key-Exchange-Group' => 'X25519MLKEM768', 'X-Edge-Authentication' => 'guess'], null, 403],
    'edge reports a classical key exchange' => [['X-TLS-Key-Exchange-Group' => 'X25519', 'X-Edge-Authentication' => 'edge-secret-0123456789abcdef0123456789abcdef'], false, 403],
    'edge reports a hybrid key exchange' => [['X-TLS-Key-Exchange-Group' => 'X25519MLKEM768', 'X-Edge-Authentication' => 'edge-secret-0123456789abcdef0123456789abcdef'], true, 200],
]);
