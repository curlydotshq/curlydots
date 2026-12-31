<?php

namespace App\Modules\AiUsage\Services;

use App\Modules\AiUsage\Contracts\AiSecretDetector;

/**
 * Recognises provider key shapes (sk-, sk_, sk-ant-, AIza) and any of the platform
 * keys configured in config/prism.php.
 */
class ConfiguredKeySecretDetector implements AiSecretDetector
{
    private const MIN_KEY_LENGTH = 8;

    public function containsSecret(string $text): bool
    {
        if (preg_match('/(^|[^A-Za-z0-9])(sk-|sk_|AIza)/', $text) === 1) {
            return true;
        }

        foreach ((array) config('prism.providers', []) as $settings) {
            $key = is_array($settings) ? ($settings['api_key'] ?? null) : null;

            if (is_string($key) && strlen($key) >= self::MIN_KEY_LENGTH && str_contains($text, $key)) {
                return true;
            }
        }

        return false;
    }
}
