<?php

namespace App\Modules\AiCredentials\Support;

use App\Modules\AiUsage\Contracts\AiSecretDetector;
use ReflectionObject;
use SensitiveParameter;
use Throwable;

/**
 * Removes provider keys from text on its way to a log, a failed job record or an
 * error report. It knows every key this process decrypted (until forget() at the
 * end of the request or job), the platform's own keys from config/prism.php, and
 * the shapes provider keys and auth headers have.
 */
class SecretRedactor implements AiSecretDetector
{
    public const REPLACEMENT = '[redacted]';

    /** Shorter values would match ordinary text, such as the four characters shown as a key's hint. */
    private const MINIMUM_SECRET_LENGTH = 8;

    private const PATTERNS = [
        // Not \b: an underscore is a word character, and "resp_sk-..." must match too.
        '/(?<![A-Za-z0-9])sk-ant-[A-Za-z0-9_\-]{8,}/' => self::REPLACEMENT,
        '/(?<![A-Za-z0-9])sk-[A-Za-z0-9_\-]{16,}/' => self::REPLACEMENT,
        '/(?<![A-Za-z0-9])AIza[0-9A-Za-z_\-]{20,}/' => self::REPLACEMENT,
        '/\b(authorization|x-api-key|x-goog-api-key|api[-_]?key)(["\']?\s*[:=]>?\s*["\']?)(?:(?:Bearer|Basic)\s+)?[^\s"\',;}\]]{8,}/i' => '$1$2'.self::REPLACEMENT,
        '/([?&](?:key|api_key|apikey)=)[^&\s"\']+/i' => '$1'.self::REPLACEMENT,
    ];

    /** @var array<string, true> */
    private array $secrets = [];

    public function remember(#[SensitiveParameter] string $secret): void
    {
        if (strlen($secret) < self::MINIMUM_SECRET_LENGTH) {
            return;
        }

        foreach (array_unique([$secret, rawurlencode($secret), base64_encode($secret), trim((string) json_encode($secret), '"')]) as $form) {
            $this->secrets[$form] = true;
        }
    }

    public function forget(): void
    {
        $this->secrets = [];
    }

    public function knowsSecrets(): bool
    {
        return $this->secrets !== [];
    }

    /**
     * Whether the text holds a key this process decrypted or received. Exact, so it
     * never misfires on ordinary text.
     */
    public function containsKnownSecret(string $text): bool
    {
        foreach (array_keys($this->secrets) as $secret) {
            if (str_contains($text, (string) $secret)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the text holds a known key, one of the platform's keys, or anything
     * shaped like a provider key or an auth header. Use it for provider-supplied
     * metadata, not for prose: text that merely looks like a key also counts.
     */
    public function containsSecret(string $text): bool
    {
        return $this->redact($text) !== $text;
    }

    public function redact(string $text): string
    {
        $secrets = [...array_map(strval(...), array_keys($this->secrets)), ...$this->platformKeys()];

        if ($secrets !== []) {
            $text = str_replace($secrets, self::REPLACEMENT, $text);
        }

        return preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $text) ?? self::REPLACEMENT;
    }

    /**
     * The platform's provider keys. Read on every call: they are few, and nothing
     * here may keep a copy of a key.
     *
     * @return list<string>
     */
    private function platformKeys(): array
    {
        $keys = [];

        foreach ((array) config('prism.providers', []) as $provider) {
            $key = is_array($provider) ? ($provider['api_key'] ?? null) : null;

            if (is_string($key) && strlen($key) >= self::MINIMUM_SECRET_LENGTH) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * @param  array<mixed>  $values
     * @return array<mixed>
     */
    public function redactArray(array $values): array
    {
        return array_map(fn (mixed $value): mixed => match (true) {
            is_string($value) => $this->redact($value),
            is_array($value) => $this->redactArray($value),
            default => $value,
        }, $values);
    }

    /**
     * Rewrites the messages of an exception and of the exceptions it wraps, so that
     * whatever stores or prints the exception afterwards cannot leak a key.
     */
    public function redactThrowable(Throwable $throwable): void
    {
        for ($current = $throwable; $current !== null; $current = $current->getPrevious()) {
            foreach ((new ReflectionObject($current))->getProperties() as $property) {
                if ($property->isStatic() || $property->isReadOnly() || ! $property->isInitialized($current)) {
                    continue;
                }

                $value = $property->getValue($current);

                if (! is_string($value) || $value === '') {
                    continue;
                }

                $redacted = $this->redact($value);

                if ($redacted !== $value) {
                    $property->setValue($current, $redacted);
                }
            }
        }
    }
}
