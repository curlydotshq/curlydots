<?php

namespace App\Modules\Benchmarks\Services;

/**
 * Prompt and completion tokens are the base billing categories. Providers report
 * cached input and reasoning ("thought") tokens separately; they are kept as-is
 * (null when not reported, zero when reported as zero).
 */
class BenchmarkModelResponse
{
    /**
     * @param  array<mixed>|null  $structured
     */
    public function __construct(
        public readonly ?array $structured,
        public readonly ?int $promptTokens,
        public readonly ?int $completionTokens,
        public readonly ?int $cacheReadInputTokens = null,
        public readonly ?int $cacheWriteInputTokens = null,
        public readonly ?int $thoughtTokens = null,
    ) {}

    public function hasExtraBilledTokens(): bool
    {
        return ($this->cacheReadInputTokens ?? 0) > 0
            || ($this->cacheWriteInputTokens ?? 0) > 0
            || ($this->thoughtTokens ?? 0) > 0;
    }

    /**
     * @return array{prompt_tokens: int|null, completion_tokens: int|null, cache_read_input_tokens: int|null, cache_write_input_tokens: int|null, thought_tokens: int|null}
     */
    public function usage(): array
    {
        return [
            'prompt_tokens' => $this->promptTokens,
            'completion_tokens' => $this->completionTokens,
            'cache_read_input_tokens' => $this->cacheReadInputTokens,
            'cache_write_input_tokens' => $this->cacheWriteInputTokens,
            'thought_tokens' => $this->thoughtTokens,
        ];
    }
}
