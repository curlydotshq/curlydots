<?php

namespace App\Modules\Translations\Services;

use App\Modules\AiUsage\Data\AiTokenUsage;
use Closure;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Http\Client\Events\ResponseReceived;

/**
 * Reads what a standard request's provider response says about tokens and stopping,
 * as the HTTP response arrives and before Prism parses it. Prism throws on some
 * cut-off responses before it returns their usage (OpenAI's max_output_tokens, and
 * Gemini's MAX_TOKENS after thinking), and the provider charged for them all the same.
 *
 * Only allowlisted fields are kept: token counts, the request ID and whether the
 * output cap was hit. Never headers, which carry the key, and never text. Only the
 * provider's response to the request run by during() is read.
 */
#[Singleton]
class AiProviderResponseCapture
{
    private ?string $provider = null;

    /** @var array{usage: AiTokenUsage, provider_request_id: ?string, truncated: bool}|null */
    private ?array $captured = null;

    /**
     * Runs the request and captures its provider's last response, read with captured()
     * afterwards, also when the request threw.
     *
     * @template T
     *
     * @param  Closure(): T  $send
     * @return T
     */
    public function during(string $provider, Closure $send): mixed
    {
        $this->provider = $provider;
        $this->captured = null;

        try {
            return $send();
        } finally {
            $this->provider = null;
        }
    }

    /**
     * @return array{usage: AiTokenUsage, provider_request_id: ?string, truncated: bool}|null
     */
    public function captured(): ?array
    {
        return $this->captured;
    }

    public function handle(ResponseReceived $event): void
    {
        if ($this->provider === null) {
            return;
        }

        $body = $event->response->json();
        $this->captured = is_array($body) ? $this->read($this->provider, $body) : null;
    }

    /**
     * Mirrors how Prism maps each provider's usage, so AiTokenUsage::fromPrism() would give the same counts.
     *
     * @param  array<mixed>  $body
     * @return array{usage: AiTokenUsage, provider_request_id: ?string, truncated: bool}|null
     */
    private function read(string $provider, array $body): ?array
    {
        $count = static fn (string $path): int => max(0, (int) data_get($body, $path, 0));

        return match ($provider) {
            'openai' => [
                'usage' => new AiTokenUsage(
                    inputTokens: $count('usage.input_tokens'),
                    cachedInputTokens: $count('usage.input_tokens_details.cached_tokens'),
                    cacheWriteInputTokens: $count('usage.input_tokens_details.cache_write_tokens'),
                    outputTokens: $count('usage.output_tokens'),
                    reasoningTokens: $count('usage.output_tokens_details.reasoning_tokens'),
                ),
                'provider_request_id' => $this->requestId($body, 'id'),
                'truncated' => data_get($body, 'status') === 'incomplete' && data_get($body, 'incomplete_details.reason') === 'max_output_tokens',
            ],
            'anthropic' => [
                'usage' => new AiTokenUsage(
                    inputTokens: $count('usage.input_tokens') + $count('usage.cache_read_input_tokens') + $count('usage.cache_creation_input_tokens'),
                    cachedInputTokens: $count('usage.cache_read_input_tokens'),
                    cacheWriteInputTokens: $count('usage.cache_creation_input_tokens'),
                    outputTokens: $count('usage.output_tokens'),
                    reasoningTokens: $count('usage.output_tokens_details.thinking_tokens'),
                ),
                'provider_request_id' => $this->requestId($body, 'id'),
                'truncated' => in_array(data_get($body, 'stop_reason'), ['max_tokens', 'model_context_window_exceeded'], true),
            ],
            'gemini' => [
                'usage' => new AiTokenUsage(
                    inputTokens: $count('usageMetadata.promptTokenCount') + $count('usageMetadata.toolUsePromptTokenCount'),
                    cachedInputTokens: $count('usageMetadata.cachedContentTokenCount'),
                    outputTokens: $count('usageMetadata.candidatesTokenCount') + $count('usageMetadata.thoughtsTokenCount'),
                    reasoningTokens: $count('usageMetadata.thoughtsTokenCount'),
                ),
                'provider_request_id' => $this->requestId($body, 'responseId'),
                'truncated' => in_array(data_get($body, 'candidates.0.finishReason'), ['MAX_TOKENS', 'CONTINUATION'], true),
            ],
            default => null,
        };
    }

    /**
     * The usage recorder drops IDs that do not look like one or hold a key (AiUsageFieldFilter).
     *
     * @param  array<mixed>  $body
     */
    private function requestId(array $body, string $key): ?string
    {
        return is_string($body[$key] ?? null) ? $body[$key] : null;
    }
}
