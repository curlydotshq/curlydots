<?php

namespace App\Modules\Translations\Services\AiBatch;

use App\Modules\AiUsage\Contracts\AiSecretDetector;
use App\Modules\Translations\Exceptions\AiBatchSubmissionUncertainException;
use App\Modules\Translations\Exceptions\AiProviderRequestException;
use App\Modules\Translations\Exceptions\RateLimitException;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * Shared HTTP handling for the batch gateways: server errors and connection
 * failures are retried with backoff (except for the request that creates a batch,
 * see create()), 429 becomes a RateLimitException, and every other 4xx becomes an
 * AiProviderRequestException. Redirects are never followed,
 * because they would carry the key to a URL the provider chose. Exceptions carry only
 * the status code: provider error bodies can echo parts of the key.
 */
abstract class HttpAiBatchGateway implements AiBatchGateway
{
    /** @var list<int> */
    protected const RETRY_BACKOFF_MS = [1000, 3000, 9000];

    /**
     * findSubmitted() reads at most this many pages of the provider's batch list
     * before it gives up for now.
     */
    protected const LOOKUP_MAX_PAGES = 20;

    /**
     * How far the provider's creation time may lie before our submission time.
     */
    protected const LOOKUP_CLOCK_SKEW_SECONDS = 300;

    /**
     * @param  Closure(PendingRequest): Response  $send
     */
    protected function send(PendingRequest $http, Closure $send): Response
    {
        return $this->sendWith($http->retry(self::RETRY_BACKOFF_MS, when: static fn (?Throwable $exception): bool => $exception instanceof ConnectionException
            || ($exception instanceof RequestException && $exception->response->serverError())), $send);
    }

    /**
     * Sends the request that creates a batch, exactly once: a retry after a lost
     * answer could start a second batch that is charged too. An answer that does
     * not prove the provider refused (no answer, 408 or 5xx) throws
     * AiBatchSubmissionUncertainException, so the caller looks the batch up instead
     * of sending its requests again. 429 and other 4xx mean nothing was created.
     *
     * @param  Closure(PendingRequest): Response  $send
     */
    protected function create(PendingRequest $http, Closure $send): Response
    {
        try {
            return $this->sendWith($http->throw(), $send);
        } catch (AiProviderRequestException $exception) {
            if ($exception->errorCode === 'connection_failed' || $exception->errorCode === 'http_408' || preg_match('/^http_5\d\d$/', $exception->errorCode) === 1) {
                throw new AiBatchSubmissionUncertainException($exception->errorCode, $exception->getMessage());
            }

            throw $exception;
        }
    }

    /**
     * The batch ID from a create answer. The provider accepted the request, so an
     * ID that cannot be used does not mean nothing was created.
     */
    protected function createdId(mixed $id, string $pattern): string
    {
        try {
            return $this->providerId($id, $pattern);
        } catch (AiProviderRequestException $exception) {
            throw new AiBatchSubmissionUncertainException($exception->errorCode, $exception->getMessage());
        }
    }

    /**
     * @param  Closure(PendingRequest): Response  $send
     */
    private function sendWith(PendingRequest $http, Closure $send): Response
    {
        try {
            $response = $send($http
                ->timeout(120)
                ->connectTimeout(10)
                ->acceptJson()
                ->withOptions(['allow_redirects' => false]));
        } catch (RequestException $exception) {
            $response = $exception->response;

            if ($response->status() === 429) {
                $retryAfter = $response->header('retry-after');

                throw new RateLimitException(retryAfterSeconds: is_numeric($retryAfter) ? (int) $retryAfter : null);
            }

            throw new AiProviderRequestException(
                'http_'.$response->status(),
                sprintf('%s batch API returned HTTP %d.', class_basename(static::class), $response->status()),
            );
        } catch (ConnectionException) {
            throw new AiProviderRequestException('connection_failed', class_basename(static::class).' could not reach the provider.');
        }

        if ($response->redirect()) {
            throw new AiProviderRequestException(
                'http_'.$response->status(),
                sprintf('%s batch API answered with a redirect, which is not followed.', class_basename(static::class)),
            );
        }

        return $response;
    }

    /**
     * A batch or file ID from a provider response, checked before it is stored or
     * placed in a URL path, so a response cannot point our key at another path.
     */
    protected function providerId(mixed $id, string $pattern): string
    {
        if (! is_string($id) || preg_match($pattern, $id) !== 1 || app(AiSecretDetector::class)->containsSecret($id)) {
            throw new AiProviderRequestException('invalid_provider_id', class_basename(static::class).' returned an ID in an unexpected format.');
        }

        return $id;
    }

    /**
     * Best effort: a leftover file or batch only costs storage on the provider's side.
     *
     * @param  Closure(PendingRequest): Response  $send
     */
    protected function sendQuietly(PendingRequest $http, Closure $send): void
    {
        try {
            $this->send($http, $send);
        } catch (AiProviderRequestException|RateLimitException $exception) {
            report($exception);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function decodeJsonLines(string $body): array
    {
        $lines = [];

        foreach (preg_split('/\r?\n/', $body) ?: [] as $line) {
            $decoded = json_decode(trim($line), true);

            if (is_array($decoded)) {
                $lines[] = $decoded;
            }
        }

        return $lines;
    }
}
