<?php

/*
| Bringing your own key is off unless a deployment opts in, and in production also
| unless every deployment guarantee is met. These tests take one guarantee away at a
| time and check that the feature switches off instead of running in a weaker mode.
*/

use App\Models\Team;
use App\Models\User;
use App\Modules\AiCredentials\Enums\AiKeyProvider;
use App\Modules\AiCredentials\Exceptions\KeyVaultUnavailableException;
use App\Modules\AiCredentials\Models\TeamAiProviderKey;
use App\Modules\AiCredentials\Services\InboundTransport;
use App\Modules\AiCredentials\Services\KeyDeployment;
use App\Modules\AiCredentials\Services\ProviderTransport;
use App\Modules\AiCredentials\Services\TeamAiKeyVault;
use App\Modules\AiCredentials\Services\TeamKeyCipher;
use App\Modules\AiCredentials\Support\SecretString;
use App\Modules\AiUsage\Contracts\AiCredentialResolver;
use App\Modules\AiUsage\Exceptions\AiCredentialsUnavailableException;
use App\Modules\Translations\Jobs\BatchTranslateTranslationKeysJob;
use App\Modules\Translations\Jobs\PollAiTranslationBatchJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

const DEPLOYMENT_KEY = 'canary_deployment_Zx81Kq7Lm2Pw9Tr4Vb6Nc3Hd5Jf0';

/**
 * A production deployment that meets every guarantee, as the given role sees it.
 * Hybrid post-quantum TLS is optional: by default the deployment runs without it,
 * on a TLS library that could not negotiate it. With $hybridTls it is required in
 * both directions and everything it needs is in place.
 *
 * @return array{master: string, public: string|null, private: string|null}
 */
function guaranteedDeployment(string $role, bool $hybridTls = false): array
{
    $keys = useAiCredentialKeys(sealed: true, canDecrypt: $role === KeyDeployment::ROLE_WORKER);
    $attestations = array_keys(KeyDeployment::ATTESTATIONS + ($hybridTls ? KeyDeployment::HYBRID_INBOUND_ATTESTATIONS : []));

    config([
        'app.env' => 'production',
        'app.debug' => false,
        'session.secure' => true,
        'ai_credentials.require_deployment_guarantees' => true,
        'ai_credentials.process_role' => $role,
        'ai_credentials.attestations' => implode(',', $attestations),
        'ai_credentials.worker.queue' => 'ai-keys',
        'ai_credentials.transport.require_post_quantum_outbound' => $hybridTls,
        'ai_credentials.transport.require_post_quantum_inbound' => $hybridTls,
        'ai_credentials.transport.edge_secret' => $hybridTls ? str_repeat('e', 64) : null,
    ]);

    app()->detectEnvironment(fn (): string => 'production');
    tlsLibraryWithPostQuantum($hybridTls);

    return $keys;
}

/**
 * A stored key as an earlier, weaker configuration would have left it: written
 * without sealing, under the current master key.
 */
function withoutAttestation(string $name): void
{
    $all = array_keys(KeyDeployment::ATTESTATIONS + KeyDeployment::HYBRID_INBOUND_ATTESTATIONS);

    config(['ai_credentials.attestations' => implode(',', array_diff($all, [$name]))]);
}

function storeUnsealedKey(Team $team): TeamAiProviderKey
{
    $before = config()->get(['ai_credentials.sealing.public_key', 'ai_credentials.require_deployment_guarantees']);
    $environment = app()->environment();

    config(['ai_credentials.sealing.public_key' => null, 'ai_credentials.require_deployment_guarantees' => false]);
    app()->detectEnvironment(fn (): string => 'testing');

    $envelope = app(TeamKeyCipher::class)->encrypt(new SecretString(DEPLOYMENT_KEY), TeamAiProviderKey::encryptionContextFor($team->id, AiKeyProvider::OpenAI));

    config($before);
    app()->detectEnvironment(fn (): string => $environment);

    return TeamAiProviderKey::factory()->for($team)->create(['provider' => AiKeyProvider::OpenAI, 'encrypted_key' => $envelope]);
}

function tlsLibraryWithPostQuantum(bool $supported): void
{
    app()->instance(ProviderTransport::class, new class($supported) extends ProviderTransport
    {
        public function __construct(private readonly bool $supported) {}

        public function supportsPostQuantum(): bool
        {
            return $this->supported;
        }

        public function tlsLibrary(): string
        {
            return $this->supported ? 'OpenSSL/3.5.0' : 'OpenSSL/3.0.2';
        }
    });
}

test('team keys are switched off unless the deployment opts in', function () {
    useAiCredentialKeys();
    config(['ai_credentials.enabled' => false]);

    expect(file_get_contents(config_path('ai_credentials.php')))->toContain("env('AI_CREDENTIALS_ENABLED', false)")
        ->and(app(KeyDeployment::class)->canStoreKeys())->toBeFalse()
        ->and(app(KeyDeployment::class)->canUseKeys())->toBeFalse()
        ->and(app(TeamAiKeyVault::class)->isAvailable())->toBeFalse();
});

test('a switched-off installation tells the page so and stores nothing', function () {
    useAiCredentialKeys();
    config(['ai_credentials.enabled' => false]);
    Http::preventStrayRequests();

    $team = Team::factory()->create(['slug' => 'acme']);
    $owner = User::factory()->create();
    $team->users()->attach($owner->id, ['role' => 'owner']);

    $this->actingAs($owner)
        ->getJson('/api/teams/acme/ai-provider-key')
        ->assertOk()
        ->assertJsonPath('data.available', false);

    $this->actingAs($owner)
        ->putJson('/api/teams/acme/ai-provider-key', ['provider' => 'openai', 'api_key' => DEPLOYMENT_KEY])
        ->assertStatus(503);

    expect(TeamAiProviderKey::query()->count())->toBe(0);
    Http::assertNothingSent();
});

test('the vault itself refuses to store on a switched-off installation', function () {
    useAiCredentialKeys();
    config(['ai_credentials.enabled' => false]);

    expect(fn () => app(TeamAiKeyVault::class)->store(Team::factory()->create(), null, AiKeyProvider::OpenAI, new SecretString(DEPLOYMENT_KEY)))
        ->toThrow(KeyVaultUnavailableException::class)
        ->and(TeamAiProviderKey::query()->count())->toBe(0);
});

test('a production deployment that meets every guarantee stores keys on web processes and uses them on workers only', function () {
    guaranteedDeployment(KeyDeployment::ROLE_WEB);

    expect(app(KeyDeployment::class)->failures())->toBe([])
        ->and(app(KeyDeployment::class)->canStoreKeys())->toBeTrue()
        ->and(app(KeyDeployment::class)->canUseKeys())->toBeFalse();

    guaranteedDeployment(KeyDeployment::ROLE_WORKER);

    expect(app(KeyDeployment::class)->failures())->toBe([])
        ->and(app(KeyDeployment::class)->canUseKeys())->toBeTrue();
});

test('one missing guarantee switches team keys off in production', function (Closure $remove, string $named) {
    guaranteedDeployment(KeyDeployment::ROLE_WORKER);
    $remove();

    $deployment = app(KeyDeployment::class);

    expect($deployment->canStoreKeys())->toBeFalse()
        ->and($deployment->canUseKeys())->toBeFalse()
        ->and(implode("\n", $deployment->failures()))->toContain($named);
})->with([
    'not enabled' => [fn () => config(['ai_credentials.enabled' => false]), 'Enabled'],
    'no master key' => [fn () => config(['ai_credentials.master_key' => null]), 'Master key'],
    'malformed master key' => [fn () => config(['ai_credentials.master_key' => 'not-a-key']), 'Master key'],
    'debug mode' => [fn () => config(['app.debug' => true]), 'Debug mode'],
    'unknown role' => [fn () => config(['ai_credentials.process_role' => 'everything']), 'Process role'],
    'no sealing' => [fn () => config(['ai_credentials.sealing.public_key' => null]), 'Sealing public key'],
    'worker without the private key' => [fn () => config(['ai_credentials.sealing.private_key' => null]), 'Sealing private key'],
    'worker whose private key belongs to another public key' => [fn () => config(['ai_credentials.sealing.private_key' => base64_encode(sodium_crypto_box_keypair())]), 'Sealing private key'],
    'no worker queue' => [fn () => config(['ai_credentials.worker.queue' => null]), 'Worker queue'],
    'workers share the default queue' => [fn () => config(['ai_credentials.worker.queue' => 'default']), 'Worker queue'],
    'a queue list that includes the default queue' => [fn () => config(['ai_credentials.worker.queue' => 'default,ai-keys']), 'Worker queue'],
    'a queue list of two dedicated queues' => [fn () => config(['ai_credentials.worker.queue' => 'ai-keys,ai-keys-2']), 'Worker queue'],
    'a queue name with a space' => [fn () => config(['ai_credentials.worker.queue' => 'ai keys']), 'Worker queue'],
    'workers share the benchmark queue' => [fn () => config(['ai_credentials.worker.queue' => 'Benchmarks', 'benchmarks.queue' => 'benchmarks']), 'Worker queue'],
    'workers share the queue connection\'s own queue' => [fn () => config(['ai_credentials.worker.queue' => 'app-jobs', 'queue.connections.redis.queue' => 'app-jobs']), 'Worker queue'],
    'mock external services' => [fn () => config(['app.env' => 'staging', 'external_services.mode' => 'mock']), 'External services'],
    'a stored key that is not sealed' => [fn () => storeUnsealedKey(Team::factory()->create()), 'Stored keys'],
    'a stored key under a master key that is gone' => [function () {
        app(TeamAiKeyVault::class)->store(Team::factory()->create(), null, AiKeyProvider::OpenAI, new SecretString(DEPLOYMENT_KEY));
        config(['ai_credentials.master_key' => base64_encode(random_bytes(32))]);
    }, 'Stored keys'],
    'a stored key sealed to a private key the worker no longer holds' => [function () {
        app(TeamAiKeyVault::class)->store(Team::factory()->create(), null, AiKeyProvider::OpenAI, new SecretString(DEPLOYMENT_KEY));
        $keyPair = sodium_crypto_box_keypair();
        config(['ai_credentials.sealing.public_key' => base64_encode(sodium_crypto_box_publickey($keyPair)), 'ai_credentials.sealing.private_key' => base64_encode($keyPair)]);
    }, 'Stored keys'],
    'a stored key in an unknown format' => [fn () => TeamAiProviderKey::factory()->for(Team::factory())->create(['encrypted_key' => 'plaintext-from-somewhere']), 'Stored keys'],
    'workers not attested as isolated' => [fn () => withoutAttestation('isolated-workers'), 'isolated-workers'],
    'HTTPS-only ingress not attested' => [fn () => withoutAttestation('https-only-ingress'), 'https-only-ingress'],
    'body capture not attested' => [fn () => withoutAttestation('no-body-capture'), 'no-body-capture'],
    'restore not attested' => [fn () => withoutAttestation('restore-tested'), 'restore-tested'],
]);

test('a ready production deployment accepts no key over plain HTTP, with or without hybrid TLS', function (bool $hybridTls) {
    guaranteedDeployment(KeyDeployment::ROLE_WEB, $hybridTls);
    $headers = ['HTTP_X_EDGE_AUTHENTICATION' => str_repeat('e', 64), 'HTTP_X_TLS_KEY_EXCHANGE_GROUP' => 'X25519MLKEM768'];
    $request = fn (string $scheme): HttpRequest => HttpRequest::create("{$scheme}://example.invalid/api/teams/x/ai-provider-key", 'PUT', server: $headers);

    expect(app(KeyDeployment::class)->canStoreKeys())->toBeTrue()
        ->and(app(InboundTransport::class)->accepts($request('http')))->toBeFalse()
        ->and(app(InboundTransport::class)->accepts($request('https')))->toBeTrue();
})->with(['verified HTTPS, the default' => [false], 'hybrid TLS required' => [true]]);

test('a web deployment whose session cookies may travel over plain HTTP gets no team keys', function (mixed $secure) {
    guaranteedDeployment(KeyDeployment::ROLE_WEB);
    config(['session.secure' => $secure]);

    expect(app(KeyDeployment::class)->canStoreKeys())->toBeFalse()
        ->and(implode("\n", app(KeyDeployment::class)->failures()))->toContain('Session cookies');
})->with(['not configured' => [null], 'switched off' => [false]]);

test('production needs no hybrid post-quantum TLS unless an operator asks for it', function () {
    guaranteedDeployment(KeyDeployment::ROLE_WORKER);

    $config = require config_path('ai_credentials.php');

    expect($config['transport']['require_post_quantum_outbound'])->toBeFalse()
        ->and($config['transport']['require_post_quantum_inbound'])->toBeFalse()
        ->and(app(ProviderTransport::class)->supportsPostQuantum())->toBeFalse()
        ->and(config('ai_credentials.transport.edge_secret'))->toBeNull()
        ->and(config('ai_credentials.attestations'))->not->toContain('hybrid-tls-to-origin')
        ->and(app(KeyDeployment::class)->failures())->toBe([])
        ->and(app(KeyDeployment::class)->canUseKeys())->toBeTrue()
        ->and(app(ProviderTransport::class)->clientOptions())->toBe(['allow_redirects' => false, 'verify' => true]);
});

test('hybrid post-quantum TLS, once switched on, is enforced: one missing piece switches team keys off', function (Closure $remove, string $named) {
    guaranteedDeployment(KeyDeployment::ROLE_WORKER, hybridTls: true);

    expect(app(KeyDeployment::class)->failures())->toBe([]);

    $remove();

    $deployment = app(KeyDeployment::class);

    expect($deployment->canStoreKeys())->toBeFalse()
        ->and($deployment->canUseKeys())->toBeFalse()
        ->and(implode("\n", $deployment->failures()))->toContain($named);
})->with([
    'TLS library without ML-KEM' => [fn () => tlsLibraryWithPostQuantum(false), 'Outbound hybrid TLS'],
    'no edge secret' => [fn () => config(['ai_credentials.transport.edge_secret' => null]), 'Edge secret'],
    'guessable edge secret' => [fn () => config(['ai_credentials.transport.edge_secret' => 'short']), 'Edge secret'],
    'origin hop not attested' => [fn () => withoutAttestation('hybrid-tls-to-origin'), 'hybrid-tls-to-origin'],
]);

test('only outbound or only inbound hybrid TLS can be required, each with its own checks', function () {
    guaranteedDeployment(KeyDeployment::ROLE_WORKER);
    config(['ai_credentials.transport.require_post_quantum_outbound' => true]);

    expect(implode("\n", app(KeyDeployment::class)->failures()))->toContain('Outbound hybrid TLS')->not->toContain('Edge secret');

    guaranteedDeployment(KeyDeployment::ROLE_WORKER);
    config(['ai_credentials.transport.require_post_quantum_inbound' => true]);

    expect(implode("\n", app(KeyDeployment::class)->failures()))
        ->toContain('Edge secret')
        ->toContain('hybrid-tls-to-origin')
        ->not->toContain('Outbound hybrid TLS');
});

test('a web process that holds the private key switches team keys off', function () {
    $keys = guaranteedDeployment(KeyDeployment::ROLE_WEB);
    config(['ai_credentials.sealing.private_key' => $keys['private']]);

    expect(app(KeyDeployment::class)->canStoreKeys())->toBeFalse()
        ->and(implode("\n", app(KeyDeployment::class)->failures()))->toContain('Only workers may hold it');
});

test('production cannot switch the guarantees off', function () {
    useAiCredentialKeys();
    config(['ai_credentials.require_deployment_guarantees' => false]);
    $this->app->detectEnvironment(fn (): string => 'production');

    expect(app(KeyDeployment::class)->requiresGuarantees())->toBeTrue()
        ->and(app(KeyDeployment::class)->canStoreKeys())->toBeFalse();
});

test('outside production the guarantees can be switched off for development', function () {
    useAiCredentialKeys();

    expect(app(KeyDeployment::class)->requiresGuarantees())->toBeFalse()
        ->and(app(KeyDeployment::class)->canStoreKeys())->toBeTrue()
        ->and(app(KeyDeployment::class)->canUseKeys())->toBeTrue();

    config(['ai_credentials.require_deployment_guarantees' => true]);

    expect(app(KeyDeployment::class)->canStoreKeys())->toBeFalse();
});

test('a web process stores a sealed key and can never read it back; a worker can', function () {
    $keys = guaranteedDeployment(KeyDeployment::ROLE_WEB);
    $team = Team::factory()->create();

    $stored = app(TeamAiKeyVault::class)->store($team, null, AiKeyProvider::OpenAI, new SecretString(DEPLOYMENT_KEY));

    expect(fn () => app(TeamAiKeyVault::class)->reveal($stored))->toThrow(KeyVaultUnavailableException::class);

    // Even a web process that got hold of the private key is refused by its role.
    config(['ai_credentials.sealing.private_key' => $keys['private']]);
    expect(fn () => app(TeamAiKeyVault::class)->reveal($stored))->toThrow(KeyVaultUnavailableException::class);

    config(['ai_credentials.process_role' => KeyDeployment::ROLE_WORKER]);
    expect(app(TeamAiKeyVault::class)->reveal($stored)->reveal())->toBe(DEPLOYMENT_KEY);
});

test('a team whose key cannot be used here is stopped, and never moved to the platform key', function (Closure $breakDeployment) {
    guaranteedDeployment(KeyDeployment::ROLE_WORKER);
    config(['ai_translation.provider' => 'openai', 'prism.providers.openai.api_key' => 'sk-platform-key-that-must-not-be-used-0000']);
    $team = Team::factory()->create();
    app(TeamAiKeyVault::class)->store($team, null, AiKeyProvider::OpenAI, new SecretString(DEPLOYMENT_KEY));

    $breakDeployment();

    try {
        app(AiCredentialResolver::class)->forTeam($team->id);
        $this->fail('The team got credentials.');
    } catch (AiCredentialsUnavailableException $exception) {
        expect($exception->errorCode)->toBe('key_undecryptable');
    }
})->with([
    'feature switched off after keys were stored' => [fn () => config(['ai_credentials.enabled' => false])],
    'job picked up by a web-role process' => [fn () => config(['ai_credentials.process_role' => KeyDeployment::ROLE_WEB, 'ai_credentials.sealing.private_key' => null])],
    'an attestation was withdrawn' => [fn () => config(['ai_credentials.attestations' => 'isolated-workers'])],
    'the worker queue became a list' => [fn () => config(['ai_credentials.worker.queue' => 'default,ai-keys'])],
    'external services switched to the mock' => [fn () => config(['app.env' => 'staging', 'external_services.mode' => 'mock'])],
    'another stored key turned out to be unsealed' => [fn () => storeUnsealedKey(Team::factory()->create())],
]);

test('the maintenance commands refuse a process that may not use keys, and the sealing of a stored key is never removed', function () {
    $keys = guaranteedDeployment(KeyDeployment::ROLE_WORKER);
    $stored = app(TeamAiKeyVault::class)->store(Team::factory()->create(), null, AiKeyProvider::OpenAI, new SecretString(DEPLOYMENT_KEY));
    $sealed = $stored->encrypted_key;

    // A web process that lost the sealing public key while the private key is still mounted.
    config(['ai_credentials.process_role' => KeyDeployment::ROLE_WEB, 'ai_credentials.sealing.public_key' => null]);

    expect(app(KeyDeployment::class)->canUseKeys())->toBeFalse()
        ->and(app(KeyDeployment::class)->canMaintainKeys())->toBeFalse();

    expect(app(KeyDeployment::class)->canVerifyStoredKeys())->toBeFalse();

    $this->artisan('ai-credentials:verify-stored')
        ->expectsOutputToContain('may not open stored team AI provider keys, so nothing was verified')
        ->assertFailed();

    $this->artisan('ai-credentials:reencrypt')
        ->expectsOutputToContain('may not open stored team AI provider keys, so nothing was changed')
        ->assertFailed();

    expect($stored->refresh()->encrypted_key)->toBe($sealed)
        ->and(TeamKeyCipher::keyIds($sealed)['sealing'])->not->toBeNull();

    // Whoever calls the cipher directly is refused as well.
    expect(fn () => app(TeamKeyCipher::class)->reencrypt($sealed, $stored->encryptionContext()))->toThrow(KeyVaultUnavailableException::class)
        ->and(fn () => app(TeamKeyCipher::class)->encrypt(new SecretString(DEPLOYMENT_KEY), $stored->encryptionContext()))->toThrow(KeyVaultUnavailableException::class);

    // So a web process with the master key and the public key still cannot open it.
    config(['ai_credentials.sealing.public_key' => $keys['public'], 'ai_credentials.sealing.private_key' => null]);

    expect(app(KeyDeployment::class)->failures())->toBe([])
        ->and(fn () => app(TeamKeyCipher::class)->decrypt($stored->encrypted_key, $stored->encryptionContext()))->toThrow(KeyVaultUnavailableException::class);
});

test('the maintenance commands need a worker in production', function (string $command) {
    guaranteedDeployment(KeyDeployment::ROLE_WORKER);
    app(TeamAiKeyVault::class)->store(Team::factory()->create(), null, AiKeyProvider::OpenAI, new SecretString(DEPLOYMENT_KEY));

    $this->artisan($command)->assertSuccessful();

    guaranteedDeployment(KeyDeployment::ROLE_WEB);

    $this->artisan($command)->expectsOutputToContain('Run this on a worker')->assertFailed();
})->with(['ai-credentials:verify-stored', 'ai-credentials:reencrypt']);

test('a restored backup is verified before anything is attested, by a worker with the key material and nothing else', function () {
    $keys = guaranteedDeployment(KeyDeployment::ROLE_WORKER);
    app(TeamAiKeyVault::class)->store(Team::factory()->create(), null, AiKeyProvider::OpenAI, new SecretString(DEPLOYMENT_KEY));

    // The restore environment: no attestations yet, no worker queue, mocked services.
    config([
        'app.env' => 'staging',
        'external_services.mode' => 'mock',
        'ai_credentials.attestations' => null,
        'ai_credentials.worker.queue' => null,
    ]);

    expect(app(KeyDeployment::class)->canUseKeys())->toBeFalse()
        ->and(app(KeyDeployment::class)->canMaintainKeys())->toBeFalse()
        ->and(app(KeyDeployment::class)->canVerifyStoredKeys())->toBeTrue();

    $this->artisan('ai-credentials:verify-stored')
        ->expectsOutputToContain('1 stored key(s) open with the key material of this process.')
        ->doesntExpectOutputToContain(DEPLOYMENT_KEY)
        ->assertSuccessful();

    // Rewriting stored keys still needs the whole deployment.
    $this->artisan('ai-credentials:reencrypt')->expectsOutputToContain('nothing was changed')->assertFailed();

    // Verification itself still needs a worker with the matched key pair.
    config(['ai_credentials.sealing.private_key' => base64_encode(sodium_crypto_box_keypair())]);
    $this->artisan('ai-credentials:verify-stored')->expectsOutputToContain('nothing was verified')->assertFailed();

    config(['ai_credentials.sealing.private_key' => $keys['private'], 'ai_credentials.process_role' => KeyDeployment::ROLE_WEB]);
    $this->artisan('ai-credentials:verify-stored')->expectsOutputToContain('nothing was verified')->assertFailed();
});

test('a key that was stored without sealing switches team keys off until a worker has sealed it', function () {
    $keys = guaranteedDeployment(KeyDeployment::ROLE_WORKER);
    $stored = storeUnsealedKey(Team::factory()->create());

    // Web processes see it too, and may not repair it.
    config(['ai_credentials.process_role' => KeyDeployment::ROLE_WEB, 'ai_credentials.sealing.private_key' => null]);

    expect(app(KeyDeployment::class)->failures())->toBe(['Stored keys: A stored key is not sealed. Run ai-credentials:reencrypt on a worker.'])
        ->and(app(KeyDeployment::class)->canMaintainKeys())->toBeFalse();

    config(['ai_credentials.process_role' => KeyDeployment::ROLE_WORKER, 'ai_credentials.sealing.private_key' => $keys['private']]);

    expect(TeamKeyCipher::keyIds($stored->encrypted_key)['sealing'])->toBeNull()
        ->and(app(KeyDeployment::class)->failures())->toBe(['Stored keys: A stored key is not sealed. Run ai-credentials:reencrypt on a worker.'])
        ->and(app(KeyDeployment::class)->canStoreKeys())->toBeFalse()
        ->and(app(KeyDeployment::class)->canUseKeys())->toBeFalse()
        ->and(app(KeyDeployment::class)->canMaintainKeys())->toBeTrue();

    $this->artisan('ai-credentials:reencrypt')->expectsOutputToContain('Re-encrypted 1 stored key(s).')->assertSuccessful();

    expect(TeamKeyCipher::keyIds($stored->refresh()->encrypted_key)['sealing'])->not->toBeNull()
        ->and(app(KeyDeployment::class)->failures())->toBe([])
        ->and(app(TeamAiKeyVault::class)->reveal($stored)->reveal())->toBe(DEPLOYMENT_KEY);
});

test('vault web checks do not contact providers and refuse local key material', function () {
    useAiCredentialKeys();
    config(['ai_credentials.vault.enabled' => true, 'ai_credentials.worker.queue' => 'ai-vault', 'queue.default' => 'redis']);
    Http::fake();
    $this->artisan('ai-credentials:check')->expectsOutputToContain('[fail] Vault isolation')->assertFailed();
    Http::assertNothingSent();
});

test('legacy storage cannot replace or delete an isolated vault reference', function () {
    useAiCredentialKeys();
    $stored = TeamAiProviderKey::factory()->create(['encrypted_key' => null]);
    $vault = app(TeamAiKeyVault::class);
    expect(fn () => $vault->store($stored->team, null, AiKeyProvider::OpenAI, new SecretString(DEPLOYMENT_KEY)))->toThrow(KeyVaultUnavailableException::class)
        ->and(fn () => $vault->remove($stored->team, null))->toThrow(KeyVaultUnavailableException::class);
    $this->assertModelExists($stored);
});

test('the check command passes on a complete deployment and fails, naming the gap, on an incomplete one', function (bool $hybridTls, string $how) {
    guaranteedDeployment(KeyDeployment::ROLE_WORKER, $hybridTls);
    Http::fake(['*' => Http::response('', 401)]);

    $this->artisan('ai-credentials:check')
        ->expectsOutputToContain("api.openai.com: {$how} negotiated")
        ->expectsOutputToContain('routine metadata such as User-Agent. Never record request bodies, raw header dumps, cookies, Authorization or key-bearing headers')
        ->expectsOutputToContain('This process may store and use team AI provider keys.')
        ->assertSuccessful();

    Http::assertSentCount(3);
    Http::assertSent(fn (Request $request): bool => ! $request->hasHeader('Authorization')
        && ! $request->hasHeader('x-api-key')
        && ! $request->hasHeader('x-goog-api-key'));

    config(['ai_credentials.sealing.private_key' => null]);

    $this->artisan('ai-credentials:check', ['--skip-handshake' => true])
        ->expectsOutputToContain('[fail] Sealing private key')
        ->expectsOutputToContain('Team AI provider keys stay switched off in this process.')
        ->assertFailed();
})->with([
    'verified HTTPS, the default' => [false, 'verified HTTPS'],
    'hybrid TLS required' => [true, 'TLS 1.3 with X25519MLKEM768'],
]);

test('the check command with skipped handshakes never reports a production deployment as ready', function () {
    guaranteedDeployment(KeyDeployment::ROLE_WORKER);
    Http::preventStrayRequests();

    $this->artisan('ai-credentials:check', ['--skip-handshake' => true])
        ->expectsOutputToContain('does not show that the deployment is ready')
        ->doesntExpectOutputToContain('This process may store and use team AI provider keys.')
        ->assertExitCode(2);
});

test('the check command fails when a provider cannot be reached the way a team key would travel', function () {
    guaranteedDeployment(KeyDeployment::ROLE_WORKER, hybridTls: true);
    Http::fake(fn () => throw new ConnectionException('cURL error 35: no shared group'));

    $this->artisan('ai-credentials:check')
        ->expectsOutputToContain('[fail] api.anthropic.com: no connection over TLS 1.3 with X25519MLKEM768')
        ->expectsOutputToContain('Team AI provider keys stay switched off in this process.')
        ->assertFailed();
});

test('the check command fails on an installation that has not enabled team keys', function () {
    config(['ai_credentials.enabled' => false, 'ai_credentials.master_key' => null, 'ai_credentials.master_key_file' => null]);

    $this->artisan('ai-credentials:check', ['--skip-handshake' => true])
        ->expectsOutputToContain('[fail] Enabled')
        ->assertFailed();
});

test('jobs that may need a team key run on the worker queue, and only a worker-role Horizon consumes it', function () {
    config(['ai_credentials.worker.queue' => 'ai-keys']);

    expect((new BatchTranslateTranslationKeysJob([1], 'de', 'en'))->queue)->toBe('ai-keys')
        ->and((new PollAiTranslationBatchJob(1))->queue)->toBe('ai-keys');

    $horizon = fn (): array => require config_path('horizon.php');

    config(['ai_credentials.process_role' => 'web']);
    $general = $horizon();

    config(['ai_credentials.process_role' => 'worker']);
    $worker = $horizon();

    $queuesOf = fn (array $config): array => collect($config['defaults'])->pluck('queue')->flatten()->all();

    expect($queuesOf($general))->not->toContain('ai-keys')
        ->and($queuesOf($worker))->toBe(['ai-keys'])
        ->and(array_keys($worker['environments']['production']))->toBe(['supervisor-ai-keys']);

    // A key worker whose queue setting is missing, malformed or shared with other
    // jobs runs nothing, rather than those jobs: Horizon would split a list at the
    // commas, and the default and benchmark queues carry everything else.
    config(['queue.connections.redis.queue' => 'app-jobs']);

    foreach ([null, 'default,ai-keys', 'ai keys', 'default', 'Default', 'benchmarks', 'app-jobs'] as $queue) {
        config(['ai_credentials.worker.queue' => $queue]);

        expect($horizon()['defaults'])->toBe([])
            ->and($horizon()['environments'])->toBe([])
            ->and(KeyDeployment::isDedicatedQueue((string) $queue))->toBeFalse();
    }

    config(['ai_credentials.worker.queue' => null, 'ai_credentials.process_role' => 'web']);

    expect((new PollAiTranslationBatchJob(1))->queue)->toBeNull()
        ->and(array_keys($horizon()['defaults']))->toBe(['supervisor-1', 'supervisor-translation-sync', 'supervisor-benchmarks']);
});
