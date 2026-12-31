<?php

namespace App\Modules\Translations\Services\Qa;

use App\Enums\ExternalServiceMode;
use App\Modules\AiUsage\Data\AiProviderCredentials;
use RuntimeException;

class AiQaGatewayFactory
{
    /** @var array<string, class-string<AiQaGateway>> */
    private const GATEWAYS = [
        'openai' => OpenAiDecisionsQaGateway::class,
        'gemini' => GeminiDecisionsQaGateway::class,
        'anthropic' => AnthropicHaikuQaGateway::class,
    ];

    public function supports(string $provider): bool
    {
        return isset(self::GATEWAYS[$provider]);
    }

    public function gateway(string $provider, ?AiProviderCredentials $credentials = null): AiQaGateway
    {
        if (! isset(self::GATEWAYS[$provider])) {
            throw new RuntimeException("AI provider [{$provider}] has no QA gateway support.");
        }

        if (ExternalServiceMode::current()->usesMocks() && ! $credentials?->usesVault) {
            return app(MockAiQaGateway::class);
        }

        return app(self::GATEWAYS[$provider]);
    }
}
