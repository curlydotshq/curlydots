<?php

namespace App\Modules\Translations\Services\AiBatch;

use App\Modules\AiCredentials\Services\ProviderTransport;
use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\AiUsage\Data\AiTokenUsage;
use App\Modules\Translations\Exceptions\AiBatchSubmissionUncertainException;
use App\Modules\Translations\Exceptions\AiProviderRequestException;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Providers\Anthropic\Handlers\Structured;
use Prism\Prism\Structured\Request as StructuredRequest;

/**
 * Anthropic Message Batches. Each request carries the exact body Prism would send to
 * /v1/messages. After a cancel the batch ends with the finished requests succeeded and
 * the rest marked canceled. Results are read from the documented results path on the
 * configured API host; the results_url in the batch only signals that they exist,
 * and is never requested, so a response cannot send the key to another URL.
 */
class AnthropicBatchGateway extends HttpAiBatchGateway
{
    private const BATCH_ID = '/^msgbatch_[A-Za-z0-9_-]{1,128}$/';

    /**
     * Anthropic keeps no metadata on a batch, so the token is not sent; see
     * findSubmitted().
     */
    public function submit(AiProviderCredentials $credentials, array $requests, string $submissionToken): string
    {
        $batchRequests = [];
        foreach ($requests as $customId => $request) {
            $batchRequests[] = ['custom_id' => $customId, 'params' => $this->body($request)];
        }

        $batch = $this->create($this->http($credentials), static fn (PendingRequest $http) => $http
            ->post('messages/batches', ['requests' => $batchRequests]));

        return $this->createdId($batch->json('id'), self::BATCH_ID);
    }

    /**
     * A candidate is a batch created since the submission with as many requests. It
     * is ours when its results hold exactly our custom IDs, which are unique to the
     * submission, and someone else's only when its complete results share none of
     * them. Anything less leaves the answer open: a candidate still running or
     * archived, results without a results_url, a result file that cannot be read in
     * full, or one that holds only some of our IDs. Batches are listed newest first.
     */
    public function findSubmitted(AiProviderCredentials $credentials, string $submissionToken, CarbonInterface $since, array $customIds): ?string
    {
        $wanted = $customIds;
        sort($wanted);
        $undecided = false;
        $after = null;

        for ($page = 0; $page < self::LOOKUP_MAX_PAGES; $page++) {
            $list = $this->send($this->http($credentials), static fn (PendingRequest $http) => $http->get('messages/batches', array_filter(['limit' => 100, 'after_id' => $after])))->json();

            if (! is_array($list) || ! is_array($list['data'] ?? null)) {
                throw new AiProviderRequestException('malformed_batch_list', 'Anthropic returned an unreadable batch list.');
            }

            $reachedBefore = false;
            foreach ($list['data'] as $batch) {
                $createdAt = strtotime((string) data_get($batch, 'created_at', ''));

                if ($createdAt === false || $createdAt < $since->getTimestamp() - self::LOOKUP_CLOCK_SKEW_SECONDS) {
                    $reachedBefore = true;

                    continue;
                }

                if (array_sum(array_map('intval', (array) data_get($batch, 'request_counts', []))) !== count($wanted)) {
                    continue;
                }

                $batchId = data_get($batch, 'id');
                if (data_get($batch, 'processing_status') !== 'ended' || data_get($batch, 'archived_at') !== null || ! is_string($batchId) || preg_match(self::BATCH_ID, $batchId) !== 1) {
                    $undecided = true;

                    continue;
                }

                $found = $this->resultIds($credentials, $batchId, count($wanted));

                if ($found === $wanted) {
                    return $batchId;
                }

                if ($found === null || array_intersect($found, $wanted) !== []) {
                    $undecided = true;
                }
            }

            if (($list['has_more'] ?? false) !== true || $reachedBefore || $list['data'] === []) {
                if ($undecided) {
                    throw new AiBatchSubmissionUncertainException('lookup_pending', 'An Anthropic batch that may be this one cannot be read in full yet.');
                }

                return null;
            }

            $after = $this->providerId($list['last_id'] ?? data_get(end($list['data']), 'id'), self::BATCH_ID);
        }

        throw new AiBatchSubmissionUncertainException('lookup_incomplete', 'Anthropic lists more batches than one lookup reads.');
    }

    public function state(AiProviderCredentials $credentials, string $batchId): AiBatchState
    {
        return match ($this->batch($credentials, $batchId)['processing_status'] ?? null) {
            'in_progress' => AiBatchState::InProgress,
            'canceling' => AiBatchState::Cancelling,
            default => AiBatchState::Ended,
        };
    }

    public function cancel(AiProviderCredentials $credentials, string $batchId): void
    {
        $batchId = $this->providerId($batchId, self::BATCH_ID);
        $this->send($this->http($credentials), static fn (PendingRequest $http) => $http->post("messages/batches/{$batchId}/cancel"));
    }

    public function results(AiProviderCredentials $credentials, string $batchId): array
    {
        $batchId = $this->providerId($batchId, self::BATCH_ID);
        $resultsUrl = $this->batch($credentials, $batchId)['results_url'] ?? null;

        if (! is_string($resultsUrl) || $resultsUrl === '') {
            return [];
        }

        $content = $this->send($this->http($credentials), static fn (PendingRequest $http) => $http->get("messages/batches/{$batchId}/results"));
        $results = [];

        foreach ($this->decodeJsonLines($content->body()) as $line) {
            if (is_string($line['custom_id'] ?? null)) {
                $results[$line['custom_id']] = $this->result((array) ($line['result'] ?? []));
            }
        }

        return $results;
    }

    /**
     * The sorted custom IDs of an ended batch, or null unless its result file was
     * read in full: it is announced by results_url, every line is a result with a
     * custom ID, and there is one per request.
     *
     * @return list<string>|null
     */
    private function resultIds(AiProviderCredentials $credentials, string $batchId, int $requestCount): ?array
    {
        $resultsUrl = $this->batch($credentials, $batchId)['results_url'] ?? null;

        if (! is_string($resultsUrl) || $resultsUrl === '') {
            return null;
        }

        $content = $this->send($this->http($credentials), static fn (PendingRequest $http) => $http->get("messages/batches/{$batchId}/results"));
        $ids = [];

        foreach (preg_split('/\r?\n/', $content->body()) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }

            $customId = data_get(json_decode($line, true), 'custom_id');

            if (! is_string($customId)) {
                return null;
            }

            $ids[$customId] = true;
        }

        if (count($ids) !== $requestCount) {
            return null;
        }

        $ids = array_map(strval(...), array_keys($ids));
        sort($ids);

        return $ids;
    }

    /**
     * @return array<string, mixed>
     */
    private function body(StructuredRequest $request): array
    {
        return Structured::buildHttpRequestPayload($request);
    }

    /**
     * Canceled and expired requests were never processed, so they cost nothing.
     *
     * @param  array<string, mixed>  $result
     */
    private function result(array $result): AiBatchItemResult
    {
        $type = (string) ($result['type'] ?? 'unknown');

        if ($type !== 'succeeded') {
            $errorType = data_get($result, 'error.error.type') ?? data_get($result, 'error.type');

            return AiBatchItemResult::failed($type === 'errored' && is_string($errorType) ? $errorType : 'batch_'.$type);
        }

        /** @var array<string, mixed> $message */
        $message = (array) ($result['message'] ?? []);
        $text = '';
        foreach ((array) ($message['content'] ?? []) as $content) {
            if (data_get($content, 'type') === 'text') {
                $text .= (string) data_get($content, 'text', '');
            }
        }

        $cacheReads = (int) data_get($message, 'usage.cache_read_input_tokens', 0);
        $cacheWrites = (int) data_get($message, 'usage.cache_creation_input_tokens', 0);

        return AiBatchItemResult::fromJson($text, new AiTokenUsage(
            inputTokens: (int) data_get($message, 'usage.input_tokens', 0) + $cacheReads + $cacheWrites,
            cachedInputTokens: $cacheReads,
            cacheWriteInputTokens: $cacheWrites,
            outputTokens: (int) data_get($message, 'usage.output_tokens', 0),
            reasoningTokens: (int) data_get($message, 'usage.output_tokens_details.thinking_tokens', 0),
        ), is_string($message['id'] ?? null) ? $message['id'] : null, ($message['stop_reason'] ?? null) === 'max_tokens');
    }

    /**
     * @return array<string, mixed>
     */
    private function batch(AiProviderCredentials $credentials, string $batchId): array
    {
        $batchId = $this->providerId($batchId, self::BATCH_ID);
        $batch = $this->send($this->http($credentials), static fn (PendingRequest $http) => $http->get("messages/batches/{$batchId}"))->json();

        if (! is_array($batch)) {
            throw new AiProviderRequestException('malformed_batch', 'Anthropic returned an unreadable batch.');
        }

        return $batch;
    }

    /**
     * Deleting a batch also deletes its stored results.
     */
    public function discard(AiProviderCredentials $credentials, string $batchId): void
    {
        $batchId = $this->providerId($batchId, self::BATCH_ID);
        $this->sendQuietly($this->http($credentials), static fn (PendingRequest $http) => $http->delete("messages/batches/{$batchId}"));
    }

    private function http(AiProviderCredentials $credentials): PendingRequest
    {
        $config = $credentials->providerConfig();

        return app(ProviderTransport::class)->secure(
            Http::baseUrl(rtrim((string) ($config['url'] ?? 'https://api.anthropic.com/v1'), '/'))
                ->withHeaders(array_filter([
                    'x-api-key' => $config['api_key'],
                    'anthropic-version' => (string) ($config['version'] ?? '2023-06-01'),
                    'anthropic-beta' => $config['anthropic_beta'] ?? null,
                ])),
            $credentials,
        );
    }
}
