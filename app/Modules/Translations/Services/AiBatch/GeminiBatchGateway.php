<?php

namespace App\Modules\Translations\Services\AiBatch;

use App\Modules\AiCredentials\Services\ProviderTransport;
use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\AiUsage\Data\AiTokenUsage;
use App\Modules\Translations\Exceptions\AiBatchSubmissionUncertainException;
use App\Modules\Translations\Exceptions\AiProviderRequestException;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Providers\Gemini\Maps\MessageMap;
use Prism\Prism\Structured\Request as StructuredRequest;

/**
 * Gemini Batch API with inline requests and inline responses.
 *
 * Gemini needs care when cancelling: cancelling a batch that already succeeded
 * replaces its results with an empty CANCELLED state, so cancel() checks the state
 * first. A running batch that is cancelled shows CANCELLED without results for a
 * moment, then settles to SUCCEEDED with the finished answers; until then the state
 * is reported as Cancelling.
 */
class GeminiBatchGateway extends HttpAiBatchGateway
{
    private const BATCH_ID = '#^batches/[A-Za-z0-9_-]{1,128}$#';

    /** Followed by the submission token, so findSubmitted() can find the batch. */
    private const DISPLAY_NAME_PREFIX = 'curlydots-translations-';

    public function submit(AiProviderCredentials $credentials, array $requests, string $submissionToken): string
    {
        $model = '';
        $inlineRequests = [];
        foreach ($requests as $customId => $request) {
            $model = $request->model();
            $inlineRequests[] = ['request' => $this->body($request), 'metadata' => ['key' => $customId]];
        }

        $operation = $this->create($this->http($credentials), static fn (PendingRequest $http) => $http
            ->post("models/{$model}:batchGenerateContent", [
                'batch' => [
                    'display_name' => self::DISPLAY_NAME_PREFIX.$submissionToken,
                    'input_config' => ['requests' => ['requests' => $inlineRequests]],
                ],
            ]));

        return $this->createdId($operation->json('name'), self::BATCH_ID);
    }

    /**
     * The list has no documented order, so every page is read until the batch is
     * found or the list ends.
     */
    public function findSubmitted(AiProviderCredentials $credentials, string $submissionToken, CarbonInterface $since, array $customIds): ?string
    {
        $pageToken = null;

        for ($page = 0; $page < self::LOOKUP_MAX_PAGES; $page++) {
            $list = $this->send($this->http($credentials), static fn (PendingRequest $http) => $http->get('batches', array_filter(['pageSize' => 100, 'pageToken' => $pageToken])))->json();

            if (! is_array($list)) {
                throw new AiProviderRequestException('malformed_batch_list', 'Gemini returned an unreadable batch list.');
            }

            foreach ((array) ($list['operations'] ?? []) as $operation) {
                if (data_get($operation, 'metadata.displayName') === self::DISPLAY_NAME_PREFIX.$submissionToken) {
                    return $this->createdId(data_get($operation, 'name'), self::BATCH_ID);
                }
            }

            $pageToken = $list['nextPageToken'] ?? null;

            if (! is_string($pageToken) || $pageToken === '') {
                return null;
            }
        }

        throw new AiBatchSubmissionUncertainException('lookup_incomplete', 'Gemini lists more batches than one lookup reads.');
    }

    public function state(AiProviderCredentials $credentials, string $batchId): AiBatchState
    {
        $batch = $this->batch($credentials, $batchId);

        return match ($this->stateName($batch)) {
            'PENDING', 'RUNNING', 'UNSPECIFIED' => AiBatchState::InProgress,
            'CANCELLED' => $this->inlinedResponses($batch) === null ? AiBatchState::Cancelling : AiBatchState::Ended,
            default => AiBatchState::Ended,
        };
    }

    public function cancel(AiProviderCredentials $credentials, string $batchId): void
    {
        if (! in_array($this->stateName($this->batch($credentials, $batchId)), ['PENDING', 'RUNNING'], true)) {
            return;
        }

        $batchId = $this->providerId($batchId, self::BATCH_ID);
        $this->send($this->http($credentials), static fn (PendingRequest $http) => $http->post("{$batchId}:cancel"));
    }

    public function results(AiProviderCredentials $credentials, string $batchId): array
    {
        $results = [];

        foreach ($this->inlinedResponses($this->batch($credentials, $batchId)) ?? [] as $inlined) {
            $customId = data_get($inlined, 'metadata.key');

            if (is_string($customId)) {
                $results[$customId] = $this->result((array) $inlined);
            }
        }

        return $results;
    }

    /**
     * Mirrors the body Prism's Gemini structured handler sends to generateContent.
     *
     * @return array<string, mixed>
     */
    private function body(StructuredRequest $request): array
    {
        return Arr::whereNotNull([
            ...(new MessageMap($request->messages(), $request->systemPrompts()))(),
            'generationConfig' => Arr::whereNotNull([
                'response_mime_type' => 'application/json',
                'response_json_schema' => $request->schema()->toArray(),
                'maxOutputTokens' => $request->maxTokens(),
            ]),
        ]);
    }

    /**
     * Unfinished requests of a cancelled batch come back with error code 1 (CANCELLED)
     * and cost nothing.
     *
     * @param  array<string, mixed>  $inlined
     */
    private function result(array $inlined): AiBatchItemResult
    {
        if (isset($inlined['error'])) {
            $code = (int) data_get($inlined, 'error.code', 0);

            return AiBatchItemResult::failed($code === 1 ? 'batch_cancelled' : 'gemini_error_'.$code);
        }

        /** @var array<string, mixed> $response */
        $response = (array) ($inlined['response'] ?? []);
        $text = '';
        foreach ((array) data_get($response, 'candidates.0.content.parts', []) as $part) {
            if (data_get($part, 'thought') !== true) {
                $text .= (string) data_get($part, 'text', '');
            }
        }

        $thoughts = (int) data_get($response, 'usageMetadata.thoughtsTokenCount', 0);

        return AiBatchItemResult::fromJson($text, new AiTokenUsage(
            inputTokens: (int) data_get($response, 'usageMetadata.promptTokenCount', 0),
            cachedInputTokens: (int) data_get($response, 'usageMetadata.cachedContentTokenCount', 0),
            outputTokens: (int) data_get($response, 'usageMetadata.candidatesTokenCount', 0) + $thoughts,
            reasoningTokens: $thoughts,
        ), is_string($response['responseId'] ?? null) ? $response['responseId'] : null, data_get($response, 'candidates.0.finishReason') === 'MAX_TOKENS');
    }

    /**
     * The REST API reports BATCH_STATE_*, the SDK docs JOB_STATE_*; both end in the same name.
     *
     * @param  array<string, mixed>  $batch
     */
    private function stateName(array $batch): string
    {
        $state = (string) (data_get($batch, 'metadata.state') ?? data_get($batch, 'state') ?? '');

        return (string) preg_replace('/^(BATCH|JOB)_STATE_/', '', $state);
    }

    /**
     * @param  array<string, mixed>  $batch
     * @return list<mixed>|null
     */
    private function inlinedResponses(array $batch): ?array
    {
        $responses = data_get($batch, 'response.inlinedResponses.inlinedResponses')
            ?? data_get($batch, 'metadata.output.inlinedResponses.inlinedResponses');

        return is_array($responses) ? array_values($responses) : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function batch(AiProviderCredentials $credentials, string $batchId): array
    {
        $batchId = $this->providerId($batchId, self::BATCH_ID);
        $batch = $this->send($this->http($credentials), static fn (PendingRequest $http) => $http->get($batchId))->json();

        if (! is_array($batch)) {
            throw new AiProviderRequestException('malformed_batch', 'Gemini returned an unreadable batch.');
        }

        return $batch;
    }

    /**
     * Deleting a batch removes its stored inline responses; it never cancels one.
     */
    public function discard(AiProviderCredentials $credentials, string $batchId): void
    {
        $batchId = $this->providerId($batchId, self::BATCH_ID);
        $this->sendQuietly($this->http($credentials), static fn (PendingRequest $http) => $http->delete($batchId));
    }

    /**
     * Prism's Gemini URL points at /v1beta/models; batches live one level up. The key
     * goes in a header, never in the URL, because connection errors print the URL.
     */
    private function http(AiProviderCredentials $credentials): PendingRequest
    {
        $url = rtrim((string) ($credentials->providerConfig()['url'] ?? 'https://generativelanguage.googleapis.com/v1beta/models'), '/');

        return app(ProviderTransport::class)->secure(
            Http::baseUrl((string) preg_replace('#/models$#', '', $url))
                ->unless($credentials->usesVault, fn (PendingRequest $http) => $http->withHeaders(['x-goog-api-key' => $credentials->apiKey()])),
            $credentials,
        );
    }
}
