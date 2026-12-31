<?php

namespace App\Enums;

enum ExternalServiceMode: string
{
    case Mock = 'mock';
    case Live = 'live';

    public static function current(): self
    {
        // On production we always use live mode, regardless of the configured mode.
        if (self::isProductionEnvironment()) {
            return self::Live;
        }

        $configuredMode = config('external_services.mode', self::Mock->value);

        if (! is_string($configuredMode)) {
            return self::fallbackMode();
        }

        $resolvedMode = self::tryFrom(mb_strtolower(trim($configuredMode))) ?? self::fallbackMode();

        return $resolvedMode;
    }

    public function usesMocks(): bool
    {
        return $this === self::Mock;
    }

    private static function fallbackMode(): self
    {
        return self::isProductionEnvironment() ? self::Live : self::Mock;
    }

    private static function isProductionEnvironment(): bool
    {
        return mb_strtolower(trim((string) config('app.env', 'production'))) === 'production';
    }
}
