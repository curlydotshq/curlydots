<?php

namespace App\Modules\Translations\Services\AiBatch;

use App\Modules\AiCredentials\Services\ProviderTransport;
use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\AiUsage\Data\AiTokenUsage;
use App\Modules\Translations\Exceptions\AiBatchSubmissionUncertainException;
use App\Modules\Translations\Exceptions\AiProviderRequestException;
use App\Modules\Translations\Exceptions\RateLimitException;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Providers\OpenAI\Maps\MessageMap;
use Prism\Prism\Structured\Request as StructuredRequest;

/**
 * OpenAI Batch API against /v1/responses: the input is uploaded as a JSONL file and
 * the results come back as output and error files. A cancelled batch still has an
 * output file with the requests that finished before the cancel.
 */
class OpenAiBatchGateway extends HttpAiBatchGateway
{
    private const ENDPOINT = '/v1/responses';

    private const BATCH_ID = '/^batch_[A-Za-z0-9_-]{1,128}$/';

    private const FILE_ID = '/^file-[A-Za-z0-9_-]{1,128}$/';

    /** The batch metadata key that carries the submission token. */
    private const TOKEN_KEY = 'curlydots_submission';

    public function submit(AiProviderCredentials $credentials, array $requests, string $submissionToken): string
    {
        $lines = [];
        foreach ($requests as $customId => $request) {
            $lines[] = json_encode([
                'custom_id' => $customId,
                'method' => 'POST',
                'url' => self::ENDPOINT,
                'body' => $this->body($request),
            ], JSON_THROW_ON_ERROR);
        }

        $file = $this->send($this->http($credentials), static fn (PendingRequest $http) => $http
            ->attach('file', implode("\n", $lines), 'translations.jsonl')
            ->post('files', ['purpose' => 'batch']));

        $inputFileId = $this->providerId($file->json('id'), self::FILE_ID);

        try {
            $batch = $this->create($this->http($credentials), static fn (PendingRequest $http) => $http->post('batches', [
                'input_file_id' => $inputFileId,
                'endpoint' => self::ENDPOINT,
                'completion_window' => '24h',
                'metadata' => [self::TOKEN_KEY => $submissionToken],
            ]));
        } catch (AiProviderRequestException|RateLimitException $exception) {
            // Only a refused batch frees its input file; one that may exist still reads it.
            $this->deleteFile($credentials, $inputFileId);

            throw $exception;
        }

        return $this->createdId($batch->json('id'), self::BATCH_ID);
    }

    /**
     * Batches are listed newest first, so the search stops at the first page that
     * reaches back before the submission.
     */
    public function findSubmitted(AiProviderCredentials $credentials, string $submissionToken, CarbonInterface $since, array $customIds): ?string
    {
        $after = null;

        for ($page = 0; $page < self::LOOKUP_MAX_PAGES; $page++) {
            $list = $this->send($this->http($credentials), static fn (PendingRequest $http) => $http->get('batches', array_filter(['limit' => 100, 'after' => $after])))->json();

            if (! is_array($list) || ! is_array($list['data'] ?? null)) {
                throw new AiProviderRequestException('malformed_batch_list', 'OpenAI returned an unreadable batch list.');
            }

            $reachedBefore = false;
            foreach ($list['data'] as $batch) {
                if (data_get($batch, 'metadata.'.self::TOKEN_KEY) === $submissionToken) {
                    return $this->createdId(data_get($batch, 'id'), self::BATCH_ID);
                }

                $reachedBefore = $reachedBefore || (int) data_get($batch, 'created_at', 0) < $since->getTimestamp() - self::LOOKUP_CLOCK_SKEW_SECONDS;
            }

            if (($list['has_more'] ?? false) !== true || $reachedBefore || $list['data'] === []) {
                return null;
            }

            $after = $this->providerId($list['last_id'] ?? data_get(end($list['data']), 'id'), self::BATCH_ID);
        }

        throw new AiBatchSubmissionUncertainException('lookup_incomplete', 'OpenAI lists more batches than one lookup reads.');
    }

    public function discard(AiProviderCredentials $credentials, string $batchId): void
    {
        try {
            $batch = $this->batch($credentials, $batchId);
        } catch (AiProviderRequestException|RateLimitException $exception) {
            report($exception);

            return;
        }

        foreach (['input_file_id', 'output_file_id', 'error_file_id'] as $fileField) {
            if (is_string($batch[$fileField] ?? null) && $batch[$fileField] !== '') {
                $this->deleteFile($credentials, $batch[$fileField]);
            }
        }
    }

    private function deleteFile(AiProviderCredentials $credentials, string $fileId): void
    {
        try {
            $fileId = $this->providerId($fileId, self::FILE_ID);
        } catch (AiProviderRequestException $exception) {
            report($exception);

            return;
        }

        $this->sendQuietly($this->http($credentials), static fn (PendingRequest $http) => $http->delete("files/{$fileId}"));
    }

    public function state(AiProviderCredentials $credentials, string $batchId): AiBatchState
    {
        return match ($this->batch($credentials, $batchId)['status'] ?? null) {
            'validating', 'in_progress', 'finalizing' => AiBatchState::InProgress,
            'cancelling' => AiBatchState::Cancelling,
            default => AiBatchState::Ended,
        };
    }

    public function cancel(AiProviderCredentials $credentials, string $batchId): void
    {
        $batchId = $this->providerId($batchId, self::BATCH_ID);
        $this->send($this->http($credentials), static fn (PendingRequest $http) => $http->post("batches/{$batchId}/cancel"));
    }

    public function results(AiProviderCredentials $credentials, string $batchId): array
    {
        $batch = $this->batch($credentials, $batchId);
        $results = [];

        foreach (['error_file_id', 'output_file_id'] as $fileField) {
            if (! is_string($batch[$fileField] ?? null) || $batch[$fileField] === '') {
                continue;
            }

            $fileId = $this->providerId($batch[$fileField], self::FILE_ID);

            $content = $this->send($this->http($credentials), static fn (PendingRequest $http) => $http->get("files/{$fileId}/content"));

            foreach ($this->decodeJsonLines($content->body()) as $line) {
                if (is_string($line['custom_id'] ?? null)) {
                    $results[$line['custom_id']] = $this->result($line);
                }
            }
        }

        return $results;
    }

    /**
     * Mirrors the body Prism's OpenAI structured handler sends for the same request.
     *
     * @return array<string, mixed>
     */
    private function body(StructuredRequest $request): array
    {
        return Arr::whereNotNull([
            'model' => $request->model(),
            'input' => (new MessageMap($request->messages(), $request->systemPrompts()))(),
            'max_output_tokens' => $request->maxTokens(),
            'parallel_tool_calls' => false,
            'reasoning' => $request->providerOptions('reasoning'),
            'text' => [
                'format' => [
                    'type' => 'json_schema',
                    'name' => $request->schema()->name(),
                    'schema' => $request->schema()->toArray(),
                ],
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function result(array $line): AiBatchItemResult
    {
        $error = $line['error'] ?? null;
        if (is_array($error)) {
            return AiBatchItemResult::failed((string) ($error['code'] ?? 'batch_error'));
        }

        $statusCode = (int) data_get($line, 'response.status_code', 0);
        /** @var array<string, mixed> $body */
        $body = (array) data_get($line, 'response.body', []);
        $requestId = is_string($body['id'] ?? null) ? $body['id'] : null;

        if ($statusCode !== 200) {
            return AiBatchItemResult::failed('http_'.$statusCode, $requestId);
        }

        $text = '';
        foreach ((array) ($body['output'] ?? []) as $output) {
            foreach ((array) data_get($output, 'content', []) as $content) {
                if (data_get($content, 'type') === 'output_text') {
                    $text .= (string) data_get($content, 'text', '');
                }
            }
        }

        $cached = (int) data_get($body, 'usage.input_tokens_details.cached_tokens', 0);

        return AiBatchItemResult::fromJson($text, new AiTokenUsage(
            inputTokens: (int) data_get($body, 'usage.input_tokens', 0),
            cachedInputTokens: $cached,
            cacheWriteInputTokens: (int) data_get($body, 'usage.input_tokens_details.cache_write_tokens', 0),
            outputTokens: (int) data_get($body, 'usage.output_tokens', 0),
            reasoningTokens: (int) data_get($body, 'usage.output_tokens_details.reasoning_tokens', 0),
        ), $requestId, data_get($body, 'incomplete_details.reason') === 'max_output_tokens');
    }

    /**
     * @return array<string, mixed>
     */
    private function batch(AiProviderCredentials $credentials, string $batchId): array
    {
        $batchId = $this->providerId($batchId, self::BATCH_ID);
        $batch = $this->send($this->http($credentials), static fn (PendingRequest $http) => $http->get("batches/{$batchId}"))->json();

        if (! is_array($batch)) {
            throw new AiProviderRequestException('malformed_batch', 'OpenAI returned an unreadable batch.');
        }

        return $batch;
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
