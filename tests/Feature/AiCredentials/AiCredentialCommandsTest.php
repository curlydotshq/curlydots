<?php

use App\Modules\AiCredentials\Models\TeamAiProviderKey;
use App\Modules\AiCredentials\Services\MasterKeyRing;
use App\Modules\AiCredentials\Services\TeamAiKeyVault;
use App\Modules\AiCredentials\Services\TeamKeyCipher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;

uses(RefreshDatabase::class);

function generatedKeyDirectory(): string
{
    return sys_get_temp_dir().'/ai-credential-keys-'.bin2hex(random_bytes(6));
}

test('generated keys are written to owner-only files, printed nowhere, and work together', function () {
    $directory = generatedKeyDirectory();

    Artisan::call('ai-credentials:generate-keys', ['directory' => $directory]);
    $output = Artisan::output();

    $files = ['master.key', 'sealing-public.key', 'sealing-private.key', 'edge-secret'];
    $contents = [];

    foreach ($files as $file) {
        $contents[$file] = trim((string) file_get_contents("{$directory}/{$file}"));

        expect(substr(sprintf('%o', fileperms("{$directory}/{$file}")), -3))->toBe('600')
            ->and($output)->not->toContain($contents[$file]);
    }

    expect(strlen(base64_decode($contents['master.key'], true)))->toBe(32)
        ->and(strlen(base64_decode($contents['sealing-public.key'], true)))->toBe(32)
        ->and(strlen(base64_decode($contents['sealing-private.key'], true)))->toBe(64)
        ->and(strlen($contents['edge-secret']))->toBe(64)
        ->and($output)->not->toMatch('/[A-Za-z0-9+\/]{40,}={0,2}/');

    useAiCredentialKeys();
    config([
        'ai_credentials.master_key' => null,
        'ai_credentials.master_key_file' => "{$directory}/master.key",
        'ai_credentials.sealing.public_key' => $contents['sealing-public.key'],
        'ai_credentials.sealing.private_key_file' => "{$directory}/sealing-private.key",
    ]);

    $stored = TeamAiProviderKey::factory()->withKey('sk-proj-generated-keys-roundtrip-000000')->create();

    expect(app(MasterKeyRing::class)->sealingKeysMatch())->toBeTrue()
        ->and(app(TeamAiKeyVault::class)->reveal($stored)->reveal())->toBe('sk-proj-generated-keys-roundtrip-000000');

    array_map(fn (string $file) => unlink("{$directory}/{$file}"), $files);
    rmdir($directory);
});

test('key generation never overwrites existing key files', function () {
    $directory = generatedKeyDirectory();
    mkdir($directory, 0700);
    file_put_contents("{$directory}/sealing-private.key", 'the key every stored team key is sealed to');

    $this->artisan('ai-credentials:generate-keys', ['directory' => $directory])
        ->expectsOutputToContain('already exists')
        ->assertFailed();

    expect(file_get_contents("{$directory}/sealing-private.key"))->toBe('the key every stored team key is sealed to')
        ->and(file_exists("{$directory}/master.key"))->toBeFalse();

    unlink("{$directory}/sealing-private.key");
    rmdir($directory);
});

test('re-encryption moves every stored key to the new master key and leaves current ones alone', function () {
    $old = useAiCredentialKeys();
    $first = TeamAiProviderKey::factory()->withKey('sk-proj-first-team-key-00000000000000')->create();
    $second = TeamAiProviderKey::factory()->withKey('sk-proj-second-team-key-0000000000000')->create();

    config(['ai_credentials.master_key' => base64_encode(random_bytes(32)), 'ai_credentials.previous_master_keys' => $old['master']]);
    $alreadyCurrent = TeamAiProviderKey::factory()->withKey('sk-proj-third-team-key-00000000000000')->create();

    $this->artisan('ai-credentials:reencrypt')->expectsOutputToContain('Re-encrypted 2 stored key(s).')->assertSuccessful();

    config(['ai_credentials.previous_master_keys' => null]);

    expect(app(TeamAiKeyVault::class)->reveal($first->refresh())->reveal())->toBe('sk-proj-first-team-key-00000000000000')
        ->and(app(TeamAiKeyVault::class)->reveal($second->refresh())->reveal())->toBe('sk-proj-second-team-key-0000000000000')
        ->and($alreadyCurrent->refresh()->encrypted_key)->toBe($alreadyCurrent->encrypted_key)
        ->and(app(TeamKeyCipher::class)->isCurrent($first->encrypted_key))->toBeTrue();
});

test('re-encryption fails loudly when a stored key needs a master key that is not configured', function () {
    useAiCredentialKeys();
    TeamAiProviderKey::factory()->create();

    useAiCredentialKeys();

    $this->artisan('ai-credentials:reencrypt')
        ->expectsOutputToContain('1 stored key(s) could not be re-encrypted')
        ->assertFailed();
});

test('after a sealing key rotation, re-encryption on a worker reseals every stored key and verification confirms the former private key can be retired', function () {
    $old = useAiCredentialKeys(sealed: true);
    $first = TeamAiProviderKey::factory()->withKey('sk-proj-first-team-key-00000000000000')->create();
    $second = TeamAiProviderKey::factory()->withKey('sk-proj-second-team-key-0000000000000')->create();

    $newPair = sodium_crypto_box_keypair();
    config([
        'ai_credentials.sealing.public_key' => base64_encode(sodium_crypto_box_publickey($newPair)),
        'ai_credentials.sealing.private_key' => base64_encode($newPair),
        'ai_credentials.sealing.previous_private_keys' => $old['private'],
    ]);

    $this->artisan('ai-credentials:verify-stored')
        ->expectsOutputToContain('2 stored key(s) open')
        ->expectsOutputToContain('2 of them still use a former master key or sealing key')
        ->assertExitCode(2);

    $this->artisan('ai-credentials:reencrypt')->expectsOutputToContain('Re-encrypted 2 stored key(s).')->assertSuccessful();

    config(['ai_credentials.sealing.previous_private_keys' => null]);

    $this->artisan('ai-credentials:verify-stored')
        ->expectsOutputToContain('2 stored key(s) open')
        ->assertSuccessful();

    expect(app(TeamAiKeyVault::class)->reveal($first->refresh())->reveal())->toBe('sk-proj-first-team-key-00000000000000')
        ->and(app(TeamAiKeyVault::class)->reveal($second->refresh())->reveal())->toBe('sk-proj-second-team-key-0000000000000');
});

test('re-encryption without the former sealing private key changes nothing and says so', function () {
    useAiCredentialKeys(sealed: true);
    $stored = TeamAiProviderKey::factory()->create();

    $newPair = sodium_crypto_box_keypair();
    config([
        'ai_credentials.sealing.public_key' => base64_encode(sodium_crypto_box_publickey($newPair)),
        'ai_credentials.sealing.private_key' => base64_encode($newPair),
    ]);

    $this->artisan('ai-credentials:reencrypt')
        ->expectsOutputToContain('1 stored key(s) could not be re-encrypted')
        ->assertFailed();

    expect($stored->refresh()->encrypted_key)->toBe($stored->encrypted_key);
});

test('a sealed key is never rewritten without sealing, also where the deployment guarantees are off', function () {
    useAiCredentialKeys(sealed: true);
    $stored = TeamAiProviderKey::factory()->create();

    config(['ai_credentials.sealing.public_key' => null]);

    $this->artisan('ai-credentials:reencrypt')
        ->expectsOutputToContain('would remove the sealing')
        ->expectsOutputToContain('1 stored key(s) could not be re-encrypted')
        ->assertFailed();

    expect($stored->refresh()->encrypted_key)->toBe($stored->encrypted_key)
        ->and(TeamKeyCipher::keyIds($stored->encrypted_key)['sealing'])->not->toBeNull();
});

test('verification of a restored backup fails when the key material does not open the stored keys, and prints no key', function () {
    useAiCredentialKeys(sealed: true);
    TeamAiProviderKey::factory()->withKey('sk-proj-restored-backup-key-0000000000')->create();
    TeamAiProviderKey::factory()->withKey('sk-proj-restored-backup-key-1111111111')->create();

    Artisan::call('ai-credentials:verify-stored');
    expect(Artisan::output())->toContain('2 stored key(s) open')->not->toContain('sk-proj-restored');

    // The restore environment was given the wrong sealing private key.
    config(['ai_credentials.sealing.private_key' => base64_encode(sodium_crypto_box_keypair())]);

    $this->artisan('ai-credentials:verify-stored')
        ->expectsOutputToContain('2 stored key(s) do not open. Do not retire any key material.')
        ->assertFailed();
});
