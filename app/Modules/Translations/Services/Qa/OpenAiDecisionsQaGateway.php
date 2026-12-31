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
 * Finds suspicious translations via the OpenAI Decisions API (POST /v1/decisions), batching
 * predicate questions with zero output-token cost.
 */
class OpenAiDecisionsQaGateway implements AiQaGateway
{
    private const MAX_QUESTIONS = 400;

    public function evaluate(AiProviderCredentials $credentials, array $items, array $context, int $timeoutSeconds): array
    {
        $model = (string) ($credentials->model ?? config('ai_translation.qa.models.openai', 'gpt-6-luna'));
        $questions = TranslationDecisionQuestions::for($items, $context, self::MAX_QUESTIONS);

        if ($questions->selfContained === []) {
            return ['findings' => [], 'usage' => new AiTokenUsage, 'provider_request_id' => null];
        }

        $responses = [
            $this->ask($credentials, $model, TranslationDecisionQuestions::SELF_CONTAINED_INPUT, $questions->selfContained, $timeoutSeconds),
            $this->ask($credentials, $model, $questions->sharedInput, $questions->aboutSharedInput, $timeoutSeconds),
        ];

        $probabilities = [];
        foreach (array_merge(...array_map(static fn (Response $response): array => $response->json('answers'), $responses)) as $answer) {
            if (is_array($answer) && is_string($answer['name'] ?? null) && is_numeric($answer['probability'] ?? null)) {
                $probabilities[$answer['name']] = (float) $answer['probability'];
            }
        }

        $tokens = static fn (string $path): int => array_sum(array_map(static fn (Response $response): int => (int) $response->json('usage.'.$path, 0), $responses));
        $usage = new AiTokenUsage(
            inputTokens: $tokens('input_tokens'),
            cachedInputTokens: $tokens('input_tokens_details.cached_tokens'),
            cacheWriteInputTokens: $tokens('input_tokens_details.cache_write_tokens'),
            outputTokens: $tokens('output_tokens'),
        );

        $requestId = $responses[0]->header('x-request-id');

        return [
            'findings' => $questions->findings($probabilities),
            'usage' => $usage,
            'provider_request_id' => $requestId !== '' ? $requestId : null,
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
                'input' => $input,
                'questions' => array_map(static fn (string $name, string $instructions): array => [
                    'type' => 'predicate',
                    'name' => $name,
                    'instructions' => $instructions,
                ], array_keys($questions), $questions),
            ]);

        if ($response->status() === 429) {
            $retryAfter = $response->header('Retry-After');

            throw new RateLimitException(retryAfterSeconds: is_numeric($retryAfter) ? (int) $retryAfter : null);
        }

        if (! $response->successful()) {
            throw new AiProviderRequestException('http_'.$response->status(), 'OpenAI Decisions QA request failed with HTTP '.$response->status().'.');
        }

        if (! is_array($response->json('answers')) || count($response->json('answers')) < count($questions)) {
            throw new AiProviderRequestException('malformed_response', 'OpenAI Decisions QA did not answer every question.');
        }

        return $response;
    }

    private function http(AiProviderCredentials $credentials): PendingRequest
    {
        $config = $credentials->providerConfig();

        return app(ProviderTransport::class)->secure(
            Http::baseUrl(rtrim((string) ($config['url'] ?? 'https://api.openai.com/v1'), '/'))
                ->unless($credentials->usesVault, fn (PendingRequest $http) => $http->withToken($credentials->apiKey()))
                ->withHeaders(array_filter([
                    'OpenAI-Organization' => $config['organization'] ?? null,
                    'OpenAI-Project' => $config['project'] ?? null,
                ])),
            $credentials,
        );
    }
}
