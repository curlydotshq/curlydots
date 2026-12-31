<?php

namespace App\Modules\AiCredentials\Services;

use App\Modules\AiCredentials\Exceptions\KeyDecryptionFailedException;
use App\Modules\AiCredentials\Exceptions\KeyVaultUnavailableException;
use App\Modules\AiCredentials\Support\SecretString;
use SensitiveParameter;

/**
 * Encrypts team keys for the database.
 *
 * Outer layer: AES-256-GCM under a per-record key derived with HKDF-SHA256 from the
 * 256-bit master key. It uses symmetric primitives only, so it holds against quantum
 * attackers, and it authenticates the context (team and provider), so a ciphertext
 * copied to another row does not decrypt.
 *
 * Inner layer: an X25519 sealed box. Processes with only the public key can store
 * keys but never read them back. This layer is classical, not post-quantum; it
 * separates processes from each other. The outer layer is what protects a stolen
 * database. Without a sealing public key the inner layer is left out, which this
 * class refuses wherever the deployment guarantees are required (production always).
 * A sealed key is never rewritten without sealing.
 *
 * Envelope: cdk1.<master key id>.<sealing key id or ->.<salt>.<nonce>.<ciphertext and tag>
 */
class TeamKeyCipher
{
    /** The envelope up to and including the sealing key ID: enough to tell how a stored key is protected. */
    public const HEADER_LENGTH = 38;

    private const VERSION = 'cdk1';

    private const UNSEALED = '-';

    private const RECORD_KEY_INFO = 'curlydots/ai-credentials/record/v1';

    private const SALT_BYTES = 32;

    private const NONCE_BYTES = 12;

    private const TAG_BYTES = 16;

    public function __construct(private readonly MasterKeyRing $keys) {}

    /**
     * The master key ID and the sealing key ID (null when unsealed) an envelope, or
     * its first HEADER_LENGTH characters, names. Null for anything else.
     *
     * @return array{master: string, sealing: string|null}|null
     */
    public static function keyIds(string $envelope): ?array
    {
        if (preg_match('/\A'.self::VERSION.'\.([0-9a-f]{16})\.(-|[0-9a-f]{16})(?:\.|\z)/', $envelope, $matches) !== 1) {
            return null;
        }

        return ['master' => $matches[1], 'sealing' => $matches[2] === self::UNSEALED ? null : $matches[2]];
    }

    public function canEncrypt(): bool
    {
        return $this->keys->isConfigured();
    }

    /**
     * @throws KeyVaultUnavailableException where sealing is required and no sealing
     *                                      public key is configured: a key is never
     *                                      written with less protection than the
     *                                      deployment promises
     */
    public function encrypt(SecretString $secret, string $context): string
    {
        $publicKey = $this->keys->sealingPublicKey();

        if ($publicKey === null && $this->sealingRequired()) {
            throw new KeyVaultUnavailableException('No sealing public key is configured, so a team AI provider key cannot be stored sealed.');
        }

        $payload = pack('n', strlen($context)).$context.$secret->reveal();

        $envelope = $publicKey === null
            ? $this->wrap($payload, self::UNSEALED, $context)
            : $this->wrap(sodium_crypto_box_seal($payload, $publicKey['key']), $publicKey['id'], $context);

        sodium_memzero($payload);

        return $envelope;
    }

    /**
     * Whether the stored key is protected the way this process would protect a new
     * one: current master key, and sealed to the current sealing key.
     */
    public function isCurrent(string $envelope): bool
    {
        $parts = explode('.', $envelope);

        return hash_equals($this->keys->current()['id'], $parts[1] ?? '')
            && hash_equals($this->currentSealingKeyId(), $parts[2] ?? '');
    }

    public function decrypt(string $envelope, string $context): SecretString
    {
        [$sealingKeyId, $inner] = $this->unwrap($envelope, $context);

        if ($sealingKeyId !== self::UNSEALED) {
            $keyPair = $this->keys->findSealingKeyPair($sealingKeyId)
                ?? throw new KeyVaultUnavailableException('This process does not hold the private key a stored team AI provider key was sealed to.');

            $inner = sodium_crypto_box_seal_open($inner, $keyPair);

            if ($inner === false) {
                throw new KeyDecryptionFailedException('A stored team AI provider key could not be decrypted.');
            }
        }

        $contextLength = strlen($inner) >= 2 ? (ord($inner[0]) << 8) | ord($inner[1]) : null;

        if ($contextLength === null || ! hash_equals($context, substr($inner, 2, $contextLength))) {
            throw new KeyDecryptionFailedException('A stored team AI provider key does not belong to this team and provider.');
        }

        $secret = new SecretString(substr($inner, 2 + $contextLength));
        sodium_memzero($inner);

        return $secret;
    }

    /**
     * Brings a stored key up to date after the master key or the sealing key pair was
     * rotated, or after sealing was switched on. A key already sealed to the current
     * sealing key keeps its inner layer closed, so rotating only the master key works
     * in processes without the private key. Everything else is opened and sealed
     * again, which needs the private key the stored key was sealed to.
     *
     * @throws KeyVaultUnavailableException when the stored key is sealed and this
     *                                      process has no sealing public key: a
     *                                      sealed key never becomes an unsealed one
     */
    public function reencrypt(string $envelope, string $context): string
    {
        [$sealingKeyId, $inner] = $this->unwrap($envelope, $context);

        if ($sealingKeyId !== self::UNSEALED && $this->keys->sealingPublicKey() === null) {
            sodium_memzero($inner);

            throw new KeyVaultUnavailableException('This stored team AI provider key is sealed and this process has no sealing public key. Re-encrypting it here would remove the sealing.');
        }

        if ($sealingKeyId !== self::UNSEALED && hash_equals($this->currentSealingKeyId(), $sealingKeyId)) {
            return $this->wrap($inner, $sealingKeyId, $context);
        }

        sodium_memzero($inner);

        return $this->encrypt($this->decrypt($envelope, $context), $context);
    }

    /**
     * The same rule KeyDeployment applies: production always, elsewhere unless
     * switched off. Kept here as well so that no caller can write an unsealed key
     * by going around the deployment checks.
     */
    private function sealingRequired(): bool
    {
        return app()->isProduction() || (bool) config('ai_credentials.require_deployment_guarantees', true);
    }

    private function currentSealingKeyId(): string
    {
        return $this->keys->sealingPublicKey()['id'] ?? self::UNSEALED;
    }

    private function wrap(#[SensitiveParameter] string $inner, string $sealingKeyId, string $context): string
    {
        ['id' => $keyId, 'key' => $masterKey] = $this->keys->current();

        $salt = random_bytes(self::SALT_BYTES);
        $nonce = random_bytes(self::NONCE_BYTES);
        $recordKey = hash_hkdf('sha256', $masterKey, 32, self::RECORD_KEY_INFO, $salt);
        $tag = '';

        $ciphertext = openssl_encrypt(
            $inner,
            'aes-256-gcm',
            $recordKey,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            $this->associatedData($keyId, $sealingKeyId, $context),
            self::TAG_BYTES,
        );

        sodium_memzero($recordKey);
        sodium_memzero($masterKey);

        if ($ciphertext === false) {
            throw new KeyVaultUnavailableException('Encrypting a team AI provider key failed.');
        }

        return implode('.', [
            self::VERSION,
            $keyId,
            $sealingKeyId,
            sodium_bin2base64($salt, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
            sodium_bin2base64($nonce, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
            sodium_bin2base64($ciphertext.$tag, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
        ]);
    }

    /**
     * @return array{0: string, 1: string} the sealing key ID (or the unsealed marker) and the inner payload
     */
    private function unwrap(string $envelope, string $context): array
    {
        $parts = explode('.', $envelope);

        if (count($parts) !== 6 || $parts[0] !== self::VERSION || preg_match('/\A(?:-|[0-9a-f]{16})\z/', $parts[2]) !== 1) {
            throw new KeyDecryptionFailedException('A stored team AI provider key has an unknown format.');
        }

        [, $keyId, $sealingKeyId] = $parts;

        try {
            $salt = sodium_base642bin($parts[3], SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
            $nonce = sodium_base642bin($parts[4], SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
            $body = sodium_base642bin($parts[5], SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (\SodiumException) {
            throw new KeyDecryptionFailedException('A stored team AI provider key has an unknown format.');
        }

        if (strlen($salt) !== self::SALT_BYTES || strlen($nonce) !== self::NONCE_BYTES || strlen($body) <= self::TAG_BYTES) {
            throw new KeyDecryptionFailedException('A stored team AI provider key has an unknown format.');
        }

        $masterKey = $this->keys->find($keyId)
            ?? throw new KeyDecryptionFailedException('A stored team AI provider key was encrypted with a master key that is not configured.');

        $recordKey = hash_hkdf('sha256', $masterKey, 32, self::RECORD_KEY_INFO, $salt);

        $inner = openssl_decrypt(
            substr($body, 0, -self::TAG_BYTES),
            'aes-256-gcm',
            $recordKey,
            OPENSSL_RAW_DATA,
            $nonce,
            substr($body, -self::TAG_BYTES),
            $this->associatedData($keyId, $sealingKeyId, $context),
        );

        sodium_memzero($recordKey);
        sodium_memzero($masterKey);

        if ($inner === false) {
            throw new KeyDecryptionFailedException('A stored team AI provider key could not be decrypted.');
        }

        return [$sealingKeyId, $inner];
    }

    private function associatedData(string $keyId, string $sealingKeyId, string $context): string
    {
        return implode('|', [self::VERSION, $keyId, $sealingKeyId, $context]);
    }
}
