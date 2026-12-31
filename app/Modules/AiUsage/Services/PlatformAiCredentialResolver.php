<?php

namespace App\Modules\AiUsage\Services;

use App\Modules\AiUsage\Contracts\AiCredentialResolver;
use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Exceptions\AiCredentialsUnavailableException;

/**
 * Default without team keys: every team uses the platform's key from config/prism.php
 * for ai_translation.provider.
 */
class PlatformAiCredentialResolver implements AiCredentialResolver
{
    public function forTeam(int $teamId): AiProviderCredentials
    {
        return $this->platform((string) config('ai_translation.provider', 'openai'));
    }

    public function forSource(?int $teamId, AiCredentialSource $source, string $provider, ?string $version = null): AiProviderCredentials
    {
        if ($source !== AiCredentialSource::Platform) {
            throw new AiCredentialsUnavailableException("No team key resolver is bound for team [{$teamId}].");
        }

        return $this->platform($provider);
    }

    public function reportRejected(AiProviderCredentials $credentials): void {}

    private function platform(string $provider): AiProviderCredentials
    {
        $providers = (array) config('prism.providers', []);
        $providerConfig = (array) ($providers[$provider] ?? []);

        return new AiProviderCredentials(
            provider: $provider,
            source: AiCredentialSource::Platform,
            apiKey: (string) ($providerConfig['api_key'] ?? ''),
        );
    }
}
