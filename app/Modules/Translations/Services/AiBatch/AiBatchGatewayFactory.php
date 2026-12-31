<?php

namespace App\Modules\Translations\Services\AiBatch;

use App\Enums\ExternalServiceMode;
use App\Modules\AiUsage\Data\AiProviderCredentials;
use RuntimeException;

class AiBatchGatewayFactory
{
    /** @var array<string, class-string<AiBatchGateway>> */
    private const GATEWAYS = [
        'openai' => OpenAiBatchGateway::class,
        'anthropic' => AnthropicBatchGateway::class,
        'gemini' => GeminiBatchGateway::class,
    ];

    /**
     * Whether new bulk work for this provider should go through its batch API.
     */
    public function supports(string $provider): bool
    {
        return (bool) config('ai_translation.batch.enabled', true) && isset(self::GATEWAYS[$provider]);
    }

    public function gateway(string $provider, ?AiProviderCredentials $credentials = null): AiBatchGateway
    {
        if (! isset(self::GATEWAYS[$provider])) {
            throw new RuntimeException("AI provider [{$provider}] has no batch API support.");
        }

        if (ExternalServiceMode::current()->usesMocks() && ! $credentials?->usesVault) {
            return app(MockAiBatchGateway::class);
        }

        return app(self::GATEWAYS[$provider]);
    }
}
