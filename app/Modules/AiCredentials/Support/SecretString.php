<?php

namespace App\Modules\AiCredentials\Support;

use JsonSerializable;
use LogicException;
use SensitiveParameter;
use Stringable;
use WeakMap;

/**
 * A secret that only reveal() gives away. The value is not a property of the object,
 * so dumps, array casts, var_export, JSON and string casts cannot show it, and the
 * object refuses to be serialized, so it cannot travel in a queue payload or cache.
 */
final class SecretString implements JsonSerializable, Stringable
{
    private const REDACTED = '[redacted]';

    /** @var WeakMap<self, string>|null */
    private static ?WeakMap $values = null;

    public function __construct(#[SensitiveParameter] string $value)
    {
        self::$values ??= new WeakMap;
        self::$values[$this] = $value;
    }

    public function reveal(): string
    {
        return self::$values[$this] ?? throw new LogicException('The secret is no longer available.');
    }

    /**
     * The last characters, shown to people so they can tell keys apart.
     */
    public function hint(int $length = 4): string
    {
        $value = $this->reveal();

        return strlen($value) >= $length * 5 ? substr($value, -$length) : '';
    }

    public function length(): int
    {
        return strlen($this->reveal());
    }

    /**
     * Tests the secret against a pattern without handing it to the caller.
     */
    public function matches(string $pattern): bool
    {
        return preg_match($pattern, $this->reveal()) === 1;
    }

    public function __destruct()
    {
        $value = self::$values[$this] ?? null;
        unset(self::$values[$this]);

        if ($value !== null) {
            sodium_memzero($value);
        }
    }

    public function __toString(): string
    {
        return self::REDACTED;
    }

    public function jsonSerialize(): string
    {
        return self::REDACTED;
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['value' => self::REDACTED];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('Secrets must not be serialized.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        throw new LogicException('Secrets must not be unserialized.');
    }

    public function __clone()
    {
        throw new LogicException('Secrets must not be cloned.');
    }
}
