<?php

namespace App\Modules\AiCredentials\Enums;

/**
 * The providers a team can bring its own key for.
 */
enum AiKeyProvider: string
{
    case OpenAI = 'openai';
    case Anthropic = 'anthropic';
    case Gemini = 'gemini';

    public function label(): string
    {
        return match ($this) {
            self::OpenAI => 'OpenAI',
            self::Anthropic => 'Anthropic',
            self::Gemini => 'Google Gemini',
        };
    }

    /**
     * An endpoint that authenticates the key, costs nothing and changes nothing.
     */
    public function verificationUrl(): string
    {
        return match ($this) {
            self::OpenAI => 'https://api.openai.com/v1/models',
            self::Anthropic => 'https://api.anthropic.com/v1/models',
            self::Gemini => 'https://generativelanguage.googleapis.com/v1beta/models',
        };
    }

    public function host(): string
    {
        return (string) parse_url($this->verificationUrl(), PHP_URL_HOST);
    }
}
