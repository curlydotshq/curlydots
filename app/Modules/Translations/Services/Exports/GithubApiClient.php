<?php

namespace App\Modules\Translations\Services\Exports;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * Shared HTTP client for GitHub REST API requests. Retries connection errors and
 * 5xx server responses with backoff, never retries 4xx client responses, disables
 * redirects, and redacts access tokens from error messages.
 */
class GithubApiClient
{
    /** @var list<int> */
    public const DEFAULT_RETRY_BACKOFF_MS = [250, 750];

    /**
     * @param  array<string, mixed>|null  $payload
     *
     * @throws ConnectionException
     */
    public function send(
        string $method,
        string $endpoint,
        string $accessToken,
        ?array $payload = null,
    ): Response {
        foreach ($this->retryBackoffMs() as $delayMs) {
            try {
                $response = $this->dispatch($method, $endpoint, $accessToken, $payload);
                if (! $response->serverError()) {
                    return $response;
                }
            } catch (ConnectionException) {
                // Retried below; the final attempt lets the exception through.
            }

            Sleep::for($delayMs)->milliseconds();
        }

        return $this->dispatch($method, $endpoint, $accessToken, $payload);
    }

    public function extractErrorMessage(Response $response): string
    {
        $payload = $response->json();
        if (is_array($payload) && isset($payload['message']) && is_string($payload['message'])) {
            return trim($payload['message']);
        }

        return '';
    }

    public function sanitizeMessage(string $message, string $accessToken): string
    {
        return $accessToken !== '' ? str_replace($accessToken, '[REDACTED]', $message) : $message;
    }

    /**
     * @param  array<string, mixed>|null  $payload
     *
     * @throws ConnectionException
     */
    private function dispatch(
        string $method,
        string $endpoint,
        string $accessToken,
        ?array $payload,
    ): Response {
        $client = $this->httpClient($accessToken);

        return match (strtoupper($method)) {
            'GET' => $client->get($endpoint),
            'POST' => $client->post($endpoint, $payload ?? []),
            default => throw new RuntimeException(sprintf('Unsupported GitHub API HTTP method: %s', $method)),
        };
    }

    private function httpClient(string $accessToken): PendingRequest
    {
        $baseUrl = rtrim((string) config('services.github.api_url', 'https://api.github.com'), '/');
        $timeout = max(1, (int) config('services.github.timeout', 20));
        $connectTimeout = max(1, (int) config('services.github.connect_timeout', 5));

        return Http::baseUrl($baseUrl)
            ->withoutRedirecting()
            ->timeout($timeout)
            ->connectTimeout($connectTimeout)
            ->withToken($accessToken)
            ->withHeaders([
                'Accept' => 'application/vnd.github+json',
                'X-GitHub-Api-Version' => '2022-11-28',
                'User-Agent' => 'Curlydots',
            ])
            ->asJson();
    }

    /**
     * @return list<int>
     */
    private function retryBackoffMs(): array
    {
        $configured = config('services.github.retry_backoff_ms', self::DEFAULT_RETRY_BACKOFF_MS);
        if (! is_array($configured)) {
            return self::DEFAULT_RETRY_BACKOFF_MS;
        }

        $delays = [];
        foreach ($configured as $delay) {
            if (is_numeric($delay) && (int) $delay >= 0) {
                $delays[] = (int) $delay;
            }
        }

        return $delays;
    }
}
