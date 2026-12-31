<?php

namespace App\Modules\Translations\Services\Qa;

use App\Modules\AiCredentials\Services\ProviderTransport;
use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\AiUsage\Data\AiTokenUsage;
use App\Modules\Translations\Exceptions\AiProviderRequestException;
use App\Modules\Translations\Exceptions\RateLimitException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Finds suspicious translations via the Google Gemini Decisions API (POST /v1beta/decisions),
 * batching noul questions with zero output-token cost.
 */
class GeminiDecisionsQaGateway implements AiQaGateway
{
    private const MAX_QUESTIONS = 1000;

    public function evaluate(AiProviderCredentials $credentials, array $items, array $context, int $timeoutSeconds): array
    {
        $model = (string) ($credentials->model ?? config('ai_translation.qa.models.gemini', 'gemini-decision-2'));
        $questions = TranslationDecisionQuestions::for($items, $context, self::MAX_QUESTIONS);

        if ($questions->selfContained === []) {
            return ['findings' => [], 'usage' => new AiTokenUsage, 'provider_request_id' => null];
        }

        $responses = [
            $this->ask($credentials, $model, TranslationDecisionQuestions::SELF_CONTAINED_INPUT, $questions->selfContained, $timeoutSeconds),
            $this->ask($credentials, $model, $questions->sharedInput, $questions->aboutSharedInput, $timeoutSeconds),
        ];

        $probabilities = [];
        $inputTokens = $cachedInputTokens = 0;
        foreach ($responses as $response) {
            foreach ($response->json('answers') as $name => $answer) {
                if (is_array($answer) && is_numeric($answer['noul'] ?? null)) {
                    $probabilities[(string) $name] = (float) $answer['noul'];
                }
            }

            $inputTokens += (int) $response->json('usage.total_input_tokens', $response->json('usage.input_tokens', 0));
            $cachedInputTokens += (int) $response->json('usage.cached_input_tokens', 0);
        }

        return [
            'findings' => $questions->findings($probabilities),
            'usage' => new AiTokenUsage(inputTokens: $inputTokens, cachedInputTokens: $cachedInputTokens),
            'provider_request_id' => null,
        ];
    }

    /**
     * @param  array<string, string>  $questions  instructions by question name
     */
    private function ask(AiProviderCredentials $credentials, string $model, string $input, array $questions, int $timeoutSeconds): Response
    {
        $response = $this->http($credentials)
            ->timeout($timeoutSeconds)
            ->post('decisions', [
                'model' => $model,
                'input' => [['type' => 'text', 'text' => $input]],
                'questions' => array_map(static fn (string $instructions): array => ['type' => 'noul', 'instructions' => $instructions], $questions),
            ]);

        if ($response->status() === 429) {
            $retryAfter = $response->header('Retry-After');

            throw new RateLimitException(retryAfterSeconds: is_numeric($retryAfter) ? (int) $retryAfter : null);
        }

        if (! $response->successful()) {
            throw new AiProviderRequestException('http_'.$response->status(), 'Gemini Decisions QA request failed with HTTP '.$response->status().'.');
        }

        if (! is_array($response->json('answers')) || count($response->json('answers')) < count($questions)) {
            throw new AiProviderRequestException('malformed_response', 'Gemini Decisions QA did not answer every question.');
        }

        return $response;
    }

    private function http(AiProviderCredentials $credentials): PendingRequest
    {
        $config = $credentials->providerConfig();
        $url = rtrim((string) ($config['url'] ?? 'https://generativelanguage.googleapis.com/v1beta/models'), '/');
        $baseUrl = preg_replace('#/models$#', '', $url) ?? $url;

        return app(ProviderTransport::class)->secure(
            Http::baseUrl($baseUrl)
                ->unless($credentials->usesVault, fn (PendingRequest $http) => $http->withHeaders(['x-goog-api-key' => $credentials->apiKey()])),
            $credentials,
        );
    }
}
