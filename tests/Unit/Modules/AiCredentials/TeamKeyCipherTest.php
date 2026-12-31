<?php

use App\Modules\AiCredentials\Exceptions\KeyDecryptionFailedException;
use App\Modules\AiCredentials\Exceptions\KeyVaultUnavailableException;
use App\Modules\AiCredentials\Services\MasterKeyRing;
use App\Modules\AiCredentials\Services\TeamKeyCipher;
use App\Modules\AiCredentials\Support\SecretString;

const CIPHER_CANARY = 'sk-proj-CANARYq9w8e7r6t5y4u3i2o1p0a9s8d7f6g5h4';
const CIPHER_CONTEXT = 'team:7|provider:openai';

function teamKeyCipher(): TeamKeyCipher
{
    return app(TeamKeyCipher::class);
}

/**
 * What an attacker who holds the master key but not the private key can do: open the
 * outer layer and close it again for another context. Written independently of
 * TeamKeyCipher, from the documented envelope format.
 */
function rewrapOuterLayerAs(string $envelope, string $masterKey, string $fromContext, string $toContext): string
{
    [$version, $keyId, $layer, $salt, $nonce, $body] = explode('.', $envelope);
    $decode = fn (string $value): string => sodium_base642bin($value, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    $encode = fn (string $value): string => sodium_bin2base64($value, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    $recordKey = hash_hkdf('sha256', base64_decode($masterKey), 32, 'curlydots/ai-credentials/record/v1', $decode($salt));
    $raw = $decode($body);

    $inner = openssl_decrypt(substr($raw, 0, -16), 'aes-256-gcm', $recordKey, OPENSSL_RAW_DATA, $decode($nonce), substr($raw, -16), "{$version}|{$keyId}|{$layer}|{$fromContext}");
    expect($inner)->not->toBeFalse();

    $tag = '';
    $ciphertext = openssl_encrypt($inner, 'aes-256-gcm', $recordKey, OPENSSL_RAW_DATA, $decode($nonce), $tag, "{$version}|{$keyId}|{$layer}|{$toContext}", 16);

    return implode('.', [$version, $keyId, $layer, $salt, $nonce, $encode($ciphertext.$tag)]);
}

test('a key survives encryption and decryption unchanged', function () {
    useAiCredentialKeys();

    $envelope = teamKeyCipher()->encrypt(new SecretString(CIPHER_CANARY), CIPHER_CONTEXT);

    expect(teamKeyCipher()->decrypt($envelope, CIPHER_CONTEXT)->reveal())->toBe(CIPHER_CANARY);
});

test('the stored form contains neither the key nor any recognizable part of it', function () {
    useAiCredentialKeys();

    $envelope = teamKeyCipher()->encrypt(new SecretString(CIPHER_CANARY), CIPHER_CONTEXT);
    $rawParts = array_map(
        fn (string $part): string => sodium_base642bin($part, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
        array_slice(explode('.', $envelope), 3),
    );

    expect($envelope)->toStartWith('cdk1.')
        ->and($envelope)->not->toContain('CANARY')
        ->and(implode('', $rawParts))->not->toContain('CANARY')
        ->and(implode('', $rawParts))->not->toContain('sk-proj');
});

test('encrypting the same key twice gives unrelated ciphertexts', function () {
    useAiCredentialKeys();

    $first = explode('.', teamKeyCipher()->encrypt(new SecretString(CIPHER_CANARY), CIPHER_CONTEXT));
    $second = explode('.', teamKeyCipher()->encrypt(new SecretString(CIPHER_CANARY), CIPHER_CONTEXT));

    expect($first[3])->not->toBe($second[3])
        ->and($first[4])->not->toBe($second[4])
        ->and($first[5])->not->toBe($second[5]);
});

test('a ciphertext moved to another team or provider does not decrypt', function (string $otherContext) {
    useAiCredentialKeys();

    $envelope = teamKeyCipher()->encrypt(new SecretString(CIPHER_CANARY), CIPHER_CONTEXT);

    expect(fn () => teamKeyCipher()->decrypt($envelope, $otherContext))->toThrow(KeyDecryptionFailedException::class);
})->with([
    'another team' => ['team:8|provider:openai'],
    'another provider' => ['team:7|provider:gemini'],
    'a team whose ID starts with the same digits' => ['team:70|provider:openai'],
]);

test('any altered part of the stored form is rejected', function (int $part) {
    useAiCredentialKeys();

    $parts = explode('.', teamKeyCipher()->encrypt(new SecretString(CIPHER_CANARY), CIPHER_CONTEXT));
    $parts[$part] = match ($part) {
        2 => $parts[2] === 'd' ? 's' : 'd',
        default => substr($parts[$part], 0, -2).($parts[$part][-2] === 'A' ? 'B' : 'A').$parts[$part][-1],
    };

    expect(fn () => teamKeyCipher()->decrypt(implode('.', $parts), CIPHER_CONTEXT))->toThrow(KeyDecryptionFailedException::class);
})->with([
    'layer marker' => 2,
    'salt' => 3,
    'nonce' => 4,
    'ciphertext' => 5,
]);

test('another master key does not decrypt', function () {
    useAiCredentialKeys();
    $envelope = teamKeyCipher()->encrypt(new SecretString(CIPHER_CANARY), CIPHER_CONTEXT);

    useAiCredentialKeys();

    expect(fn () => teamKeyCipher()->decrypt($envelope, CIPHER_CONTEXT))->toThrow(KeyDecryptionFailedException::class);
});

test('after a rotation the previous master key still decrypts, and re-encryption moves the key to the new one', function () {
    $old = useAiCredentialKeys();
    $envelope = teamKeyCipher()->encrypt(new SecretString(CIPHER_CANARY), CIPHER_CONTEXT);

    useAiCredentialKeys();
    config(['ai_credentials.previous_master_keys' => 'unrelated-entry-is-rejected']);
    expect(fn () => teamKeyCipher()->decrypt($envelope, CIPHER_CONTEXT))->toThrow(KeyVaultUnavailableException::class);

    config(['ai_credentials.previous_master_keys' => base64_encode(random_bytes(32)).",\n".$old['master']]);
    expect(teamKeyCipher()->decrypt($envelope, CIPHER_CONTEXT)->reveal())->toBe(CIPHER_CANARY)
        ->and(teamKeyCipher()->isCurrent($envelope))->toBeFalse();

    $reencrypted = teamKeyCipher()->reencrypt($envelope, CIPHER_CONTEXT);
    config(['ai_credentials.previous_master_keys' => null]);

    expect(teamKeyCipher()->isCurrent($reencrypted))->toBeTrue()
        ->and(teamKeyCipher()->decrypt($reencrypted, CIPHER_CONTEXT)->reveal())->toBe(CIPHER_CANARY);
});

test('a process with only the public key can store a key but cannot read it back', function () {
    $keys = useAiCredentialKeys(sealed: true, canDecrypt: false);

    $envelope = teamKeyCipher()->encrypt(new SecretString(CIPHER_CANARY), CIPHER_CONTEXT);

    expect(explode('.', $envelope)[2])->toMatch('/\A[0-9a-f]{16}\z/')
        ->and(fn () => teamKeyCipher()->decrypt($envelope, CIPHER_CONTEXT))->toThrow(KeyVaultUnavailableException::class);

    config(['ai_credentials.sealing.private_key' => $keys['private']]);

    expect(teamKeyCipher()->decrypt($envelope, CIPHER_CONTEXT)->reveal())->toBe(CIPHER_CANARY);
});

test('a sealed key cannot be opened with another private key', function () {
    useAiCredentialKeys(sealed: true);
    $envelope = teamKeyCipher()->encrypt(new SecretString(CIPHER_CANARY), CIPHER_CONTEXT);

    config(['ai_credentials.sealing.private_key' => base64_encode(sodium_crypto_box_keypair())]);

    expect(fn () => teamKeyCipher()->decrypt($envelope, CIPHER_CONTEXT))->toThrow(KeyVaultUnavailableException::class);
});

test('a sealed key relabeled as sealed to another key pair does not decrypt', function () {
    $keys = useAiCredentialKeys(sealed: true);
    $envelope = teamKeyCipher()->encrypt(new SecretString(CIPHER_CANARY), CIPHER_CONTEXT);

    $attacker = sodium_crypto_box_keypair();
    config(['ai_credentials.sealing.previous_private_keys' => base64_encode($attacker)]);
    $attackerId = bin2hex(hash_hkdf('sha256', sodium_crypto_box_publickey($attacker), 8, 'curlydots/ai-credentials/sealing-key-id'));

    $parts = explode('.', $envelope);
    $parts[2] = $attackerId;

    expect(fn () => teamKeyCipher()->decrypt(implode('.', $parts), CIPHER_CONTEXT))->toThrow(KeyDecryptionFailedException::class)
        ->and($keys['private'])->not->toBeNull();
});

test('rotating the sealing key pair reseals stored keys, and the former private key can then be retired', function () {
    $old = useAiCredentialKeys(sealed: true);
    $envelope = teamKeyCipher()->encrypt(new SecretString(CIPHER_CANARY), CIPHER_CONTEXT);

    $newPair = sodium_crypto_box_keypair();
    config([
        'ai_credentials.sealing.public_key' => base64_encode(sodium_crypto_box_publickey($newPair)),
        'ai_credentials.sealing.private_key' => base64_encode($newPair),
        'ai_credentials.sealing.previous_private_keys' => $old['private'],
    ]);

    expect(teamKeyCipher()->isCurrent($envelope))->toBeFalse()
        ->and(teamKeyCipher()->decrypt($envelope, CIPHER_CONTEXT)->reveal())->toBe(CIPHER_CANARY);

    $resealed = teamKeyCipher()->reencrypt($envelope, CIPHER_CONTEXT);

    config(['ai_credentials.sealing.previous_private_keys' => null]);

    expect(teamKeyCipher()->isCurrent($resealed))->toBeTrue()
        ->and(explode('.', $resealed)[2])->not->toBe(explode('.', $envelope)[2])
        ->and(teamKeyCipher()->decrypt($resealed, CIPHER_CONTEXT)->reveal())->toBe(CIPHER_CANARY)
        ->and(fn () => teamKeyCipher()->decrypt($envelope, CIPHER_CONTEXT))->toThrow(KeyVaultUnavailableException::class);
});

test('a key sealed to a former key pair cannot be resealed without that pair\'s private key', function () {
    useAiCredentialKeys(sealed: true, canDecrypt: false);
    $envelope = teamKeyCipher()->encrypt(new SecretString(CIPHER_CANARY), CIPHER_CONTEXT);

    $newPair = sodium_crypto_box_keypair();
    config([
        'ai_credentials.sealing.public_key' => base64_encode(sodium_crypto_box_publickey($newPair)),
        'ai_credentials.sealing.private_key' => base64_encode($newPair),
    ]);

    expect(fn () => teamKeyCipher()->reencrypt($envelope, CIPHER_CONTEXT))->toThrow(KeyVaultUnavailableException::class);
});

test('a private key is recognized as belonging to the configured public key or not', function () {
    useAiCredentialKeys(sealed: true);
    $ring = new MasterKeyRing;

    expect($ring->sealingKeysMatch())->toBeTrue();

    config(['ai_credentials.sealing.private_key' => base64_encode(sodium_crypto_box_keypair())]);
    expect($ring->sealingKeysMatch())->toBeFalse();

    config(['ai_credentials.sealing.private_key' => null]);
    expect($ring->sealingKeysMatch())->toBeFalse()->and($ring->holdsSealingPrivateKey())->toBeFalse();
});

test('someone with the master key but not the private key cannot move a sealed key to their own team', function () {
    $keys = useAiCredentialKeys(sealed: true);
    $victim = teamKeyCipher()->encrypt(new SecretString(CIPHER_CANARY), CIPHER_CONTEXT);

    $transplanted = rewrapOuterLayerAs($victim, $keys['master'], CIPHER_CONTEXT, 'team:666|provider:openai');

    expect(fn () => teamKeyCipher()->decrypt($transplanted, 'team:666|provider:openai'))
        ->toThrow(KeyDecryptionFailedException::class, 'does not belong to this team');
});

test('rotating the master key works without the private key and keeps the sealed layer closed', function () {
    $old = useAiCredentialKeys(sealed: true, canDecrypt: false);
    $envelope = teamKeyCipher()->encrypt(new SecretString(CIPHER_CANARY), CIPHER_CONTEXT);

    config([
        'ai_credentials.master_key' => base64_encode(random_bytes(32)),
        'ai_credentials.previous_master_keys' => $old['master'],
    ]);
    $reencrypted = teamKeyCipher()->reencrypt($envelope, CIPHER_CONTEXT);

    config(['ai_credentials.previous_master_keys' => null, 'ai_credentials.sealing.private_key' => $old['private']]);

    expect(teamKeyCipher()->isCurrent($reencrypted))->toBeTrue()
        ->and(teamKeyCipher()->decrypt($reencrypted, CIPHER_CONTEXT)->reveal())->toBe(CIPHER_CANARY);
});

test('switching sealing on upgrades keys that were stored without it', function () {
    $keys = useAiCredentialKeys();
    $direct = teamKeyCipher()->encrypt(new SecretString(CIPHER_CANARY), CIPHER_CONTEXT);

    $keyPair = sodium_crypto_box_keypair();
    config(['ai_credentials.sealing.public_key' => base64_encode(sodium_crypto_box_publickey($keyPair))]);

    expect(teamKeyCipher()->isCurrent($direct))->toBeFalse();

    $sealed = teamKeyCipher()->reencrypt($direct, CIPHER_CONTEXT);

    expect(explode('.', $sealed)[2])->toMatch('/\A[0-9a-f]{16}\z/')
        ->and(fn () => teamKeyCipher()->decrypt($sealed, CIPHER_CONTEXT))->toThrow(KeyVaultUnavailableException::class);

    config(['ai_credentials.sealing.private_key' => base64_encode($keyPair)]);

    expect(teamKeyCipher()->decrypt($sealed, CIPHER_CONTEXT)->reveal())->toBe(CIPHER_CANARY)
        ->and($keys['master'])->toBe(config('ai_credentials.master_key'));
});

test('without a master key nothing is encrypted, and APP_KEY is never used instead', function () {
    config(['ai_credentials.master_key' => null, 'ai_credentials.master_key_file' => null]);

    expect(teamKeyCipher()->canEncrypt())->toBeFalse()
        ->and(fn () => teamKeyCipher()->encrypt(new SecretString(CIPHER_CANARY), CIPHER_CONTEXT))->toThrow(KeyVaultUnavailableException::class);
});

test('a malformed master key is refused without repeating it', function (string $malformed) {
    config(['ai_credentials.master_key' => $malformed]);

    try {
        teamKeyCipher()->encrypt(new SecretString(CIPHER_CANARY), CIPHER_CONTEXT);
        $this->fail('A malformed master key was accepted.');
    } catch (KeyVaultUnavailableException $exception) {
        expect($exception->getMessage())->not->toContain($malformed);
    }
})->with([
    'too short' => [base64_encode(random_bytes(16))],
    'not base64' => ['this is not base64 at all!!'],
    'a 32 character password instead of 32 random bytes' => ['correct-horse-battery-staple-1234'],
]);

test('the master key can come from a mounted secret file', function () {
    $path = tempnam(sys_get_temp_dir(), 'byok');
    file_put_contents($path, base64_encode(random_bytes(32))."\n");
    useAiCredentialKeys();
    config(['ai_credentials.master_key' => null, 'ai_credentials.master_key_file' => $path]);

    $envelope = teamKeyCipher()->encrypt(new SecretString(CIPHER_CANARY), CIPHER_CONTEXT);
    expect(teamKeyCipher()->decrypt($envelope, CIPHER_CONTEXT)->reveal())->toBe(CIPHER_CANARY);

    unlink($path);
    expect(fn () => teamKeyCipher()->encrypt(new SecretString(CIPHER_CANARY), CIPHER_CONTEXT))->toThrow(KeyVaultUnavailableException::class);
});
