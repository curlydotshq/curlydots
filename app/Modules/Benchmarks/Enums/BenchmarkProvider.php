<?php

namespace App\Modules\Benchmarks\Enums;

use Prism\Prism\Enums\Provider;

enum BenchmarkProvider: string
{
    case OpenAI = 'openai';
    case Anthropic = 'anthropic';
    case Gemini = 'gemini';
    case OpenRouter = 'openrouter';
    case Mistral = 'mistral';
    case DeepSeek = 'deepseek';
    case Groq = 'groq';
    case XAI = 'xai';
    case Ollama = 'ollama';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $provider): string => $provider->value, self::cases());
    }

    public function toPrismProvider(): Provider
    {
        return match ($this) {
            self::OpenAI => Provider::OpenAI,
            self::Anthropic => Provider::Anthropic,
            self::Gemini => Provider::Gemini,
            self::OpenRouter => Provider::OpenRouter,
            self::Mistral => Provider::Mistral,
            self::DeepSeek => Provider::DeepSeek,
            self::Groq => Provider::Groq,
            self::XAI => Provider::XAI,
            self::Ollama => Provider::Ollama,
        };
    }

    /**
     * Whether server-side credentials exist. Never exposes the credential itself.
     */
    public function isConfigured(): bool
    {
        if ($this === self::Ollama) {
            return trim((string) config('prism.providers.ollama.url', '')) !== '';
        }

        return trim((string) config("prism.providers.{$this->value}.api_key", '')) !== '';
    }
}
