<?php

namespace App\Modules\AiCredentials\Services;

use App\Modules\AiCredentials\Exceptions\KeyVaultUnavailableException;

/**
 * Reads the keys that protect stored team keys from config or mounted secret files.
 * Nothing is cached, and no error message ever contains key material.
 */
class MasterKeyRing
{
    private const MASTER_KEY_BYTES = 32;

    public function isConfigured(): bool
    {
        return $this->read('master_key') !== null;
    }

    /**
     * @return array{id: string, key: string}
     */
    public function current(): array
    {
        $encoded = $this->read('master_key')
            ?? throw new KeyVaultUnavailableException('No master key for team AI provider keys is configured.');

        $key = $this->decode($encoded, self::MASTER_KEY_BYTES, 'master key');

        return ['id' => $this->identify($key), 'key' => $key];
    }

    /**
     * The current or a former master key with the given ID.
     */
    public function find(string $id): ?string
    {
        $candidates = [$this->current()['key']];

        foreach ($this->list('previous_master_keys') as $encoded) {
            $candidates[] = $this->decode($encoded, self::MASTER_KEY_BYTES, 'previous master key');
        }

        foreach ($candidates as $key) {
            if (hash_equals($this->identify($key), $id)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * The public key new team keys are sealed to, with the ID stored next to every
     * key sealed to it.
     *
     * @return array{id: string, key: string}|null
     */
    public function sealingPublicKey(): ?array
    {
        $encoded = $this->value('sealing.public_key');

        if ($encoded === null) {
            return null;
        }

        $key = $this->decode($encoded, SODIUM_CRYPTO_BOX_PUBLICKEYBYTES, 'sealing public key');

        return ['id' => $this->identifySealingKey($key), 'key' => $key];
    }

    public function holdsSealingPrivateKey(): bool
    {
        return $this->read('sealing.private_key') !== null || $this->list('sealing.previous_private_keys') !== [];
    }

    /**
     * The private key pair that opens keys sealed to the public key with this ID:
     * the current pair or a former one that is still listed.
     */
    public function findSealingKeyPair(string $id): ?string
    {
        foreach ($this->sealingKeyPairs() as $keyPair) {
            if (hash_equals($this->identifySealingKey(sodium_crypto_box_publickey($keyPair)), $id)) {
                return $keyPair;
            }
        }

        return null;
    }

    /**
     * Whether this process's current private key belongs to the configured public
     * key. When it does not, web processes seal keys that no worker can open.
     */
    public function sealingKeysMatch(): bool
    {
        $public = $this->sealingPublicKey();
        $encoded = $this->read('sealing.private_key');

        if ($public === null || $encoded === null) {
            return false;
        }

        $keyPair = $this->decode($encoded, SODIUM_CRYPTO_BOX_KEYPAIRBYTES, 'sealing private key');

        return hash_equals($public['key'], sodium_crypto_box_publickey($keyPair));
    }

    /**
     * The secret the edge sends with every request it forwards.
     */
    public function edgeSecret(): ?string
    {
        return $this->read('transport.edge_secret');
    }

    /**
     * @return list<string>
     */
    private function sealingKeyPairs(): array
    {
        $keyPairs = [];
        $current = $this->read('sealing.private_key');

        if ($current !== null) {
            $keyPairs[] = $this->decode($current, SODIUM_CRYPTO_BOX_KEYPAIRBYTES, 'sealing private key');
        }

        foreach ($this->list('sealing.previous_private_keys') as $encoded) {
            $keyPairs[] = $this->decode($encoded, SODIUM_CRYPTO_BOX_KEYPAIRBYTES, 'previous sealing private key');
        }

        return $keyPairs;
    }

    /**
     * A public label for a master key, stored with each ciphertext so decryption
     * finds the right key after a rotation.
     */
    private function identify(string $key): string
    {
        return bin2hex(hash_hkdf('sha256', $key, 8, 'curlydots/ai-credentials/key-id'));
    }

    private function identifySealingKey(string $publicKey): string
    {
        return bin2hex(hash_hkdf('sha256', $publicKey, 8, 'curlydots/ai-credentials/sealing-key-id'));
    }

    /**
     * @return list<string>
     */
    private function list(string $name): array
    {
        return preg_split('/[\s,]+/', (string) $this->read($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    private function read(string $name): ?string
    {
        $path = $this->value($name.'_file');

        if ($path === null) {
            return $this->value($name);
        }

        $contents = is_readable($path) ? file_get_contents($path) : false;

        if ($contents === false || trim($contents) === '') {
            throw new KeyVaultUnavailableException("The secret file configured for ai_credentials.{$name}_file cannot be read.");
        }

        return trim($contents);
    }

    private function value(string $name): ?string
    {
        $value = config('ai_credentials.'.$name);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function decode(string $encoded, int $bytes, string $label): string
    {
        $decoded = base64_decode($encoded, true);

        if ($decoded === false || strlen($decoded) !== $bytes) {
            throw new KeyVaultUnavailableException("The {$label} for team AI provider keys must be {$bytes} bytes, base64 encoded.");
        }

        return $decoded;
    }
}
