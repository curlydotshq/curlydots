<?php

namespace App\Modules\AiUsage\Data;

use Prism\Prism\ValueObjects\Usage;

/**
 * Token counts of one provider request, normalized across providers.
 * inputTokens includes cached and cache-write tokens; outputTokens includes reasoning tokens.
 */
final readonly class AiTokenUsage
{
    public function __construct(
        public int $inputTokens = 0,
        public int $cachedInputTokens = 0,
        public int $cacheWriteInputTokens = 0,
        public int $outputTokens = 0,
        public int $reasoningTokens = 0,
    ) {}

    /**
     * Prism reports uncached input as promptTokens and cache reads and writes beside it;
     * its completionTokens already include reasoning for OpenAI, Anthropic and Gemini.
     */
    public static function fromPrism(Usage $usage): self
    {
        $cached = $usage->cacheReadInputTokens ?? 0;
        $cacheWrites = $usage->cacheWriteInputTokens ?? 0;

        return new self(
            inputTokens: $usage->promptTokens + $cached + $cacheWrites,
            cachedInputTokens: $cached,
            cacheWriteInputTokens: $cacheWrites,
            outputTokens: $usage->completionTokens,
            reasoningTokens: $usage->thoughtTokens ?? 0,
        );
    }
}
