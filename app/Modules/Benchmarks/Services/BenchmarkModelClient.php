<?php

namespace App\Modules\Benchmarks\Services;

use App\Modules\Benchmarks\Enums\BenchmarkProvider;
use App\Modules\Billing\Services\HostedSpend;
use Prism\Prism\Contracts\Schema;
use Prism\Prism\Facades\Prism;
use RuntimeException;

/**
 * Thin Prism adapter. Bound through the container so tests can swap in a fake
 * and never reach a live provider.
 */
class BenchmarkModelClient
{
    public function generate(
        string $provider,
        string $model,
        string $systemPrompt,
        string $prompt,
        Schema $schema,
    ): BenchmarkModelResponse {
        if (HostedSpend::paused()) {
            throw new RuntimeException('Hosted AI spending is paused.');
        }

        $benchmarkProvider = BenchmarkProvider::tryFrom($provider);

        if ($benchmarkProvider === null) {
            throw new RuntimeException("Unsupported AI provider [{$provider}].");
        }

        if (! $benchmarkProvider->isConfigured()) {
            throw new RuntimeException("AI provider [{$provider}] is not configured on the server.");
        }

        $response = Prism::structured()
            ->using($benchmarkProvider->toPrismProvider(), $model)
            ->withSystemPrompt($systemPrompt)
            ->withSchema($schema)
            ->withPrompt($prompt)
            ->withClientOptions([
                'timeout' => (int) config('benchmarks.request_timeout_seconds', 90),
                'connect_timeout' => (int) config('benchmarks.connect_timeout_seconds', 10),
            ])
            ->asStructured();

        return new BenchmarkModelResponse(
            structured: is_array($response->structured) ? $response->structured : null,
            promptTokens: $response->usage->promptTokens,
            completionTokens: $response->usage->completionTokens,
            cacheReadInputTokens: $response->usage->cacheReadInputTokens,
            cacheWriteInputTokens: $response->usage->cacheWriteInputTokens,
            thoughtTokens: $response->usage->thoughtTokens,
        );
    }
}
