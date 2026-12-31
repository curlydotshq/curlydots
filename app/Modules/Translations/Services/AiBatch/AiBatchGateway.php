<?php

namespace App\Modules\Translations\Services\AiBatch;

use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\Translations\Exceptions\AiBatchSubmissionUncertainException;
use App\Modules\Translations\Exceptions\AiProviderRequestException;
use App\Modules\Translations\Exceptions\RateLimitException;
use Carbon\CarbonInterface;
use Prism\Prism\Structured\Request as StructuredRequest;

/**
 * One provider's batch API. Credentials are passed to every call and never stored,
 * so a team's own key is used without ever being persisted.
 */
interface AiBatchGateway
{
    /**
     * Sends the create request once, never retried. $submissionToken is attached to
     * the batch where the provider allows it, so findSubmitted() can find it.
     *
     * @param  array<string, StructuredRequest>  $requests  keyed by custom ID
     * @return string the provider's batch ID
     *
     * @throws AiBatchSubmissionUncertainException when the batch may have been created
     * @throws AiProviderRequestException|RateLimitException when the provider created nothing
     */
    public function submit(AiProviderCredentials $credentials, array $requests, string $submissionToken): string;

    /**
     * Looks up the batch a submit() with this token may have created at or after
     * $since. $customIds are the custom IDs it was sent with.
     *
     * @param  list<string>  $customIds
     * @return string|null the provider's batch ID, or null when the provider has no such batch
     *
     * @throws AiBatchSubmissionUncertainException|AiProviderRequestException|RateLimitException when it cannot be told yet
     */
    public function findSubmitted(AiProviderCredentials $credentials, string $submissionToken, CarbonInterface $since, array $customIds): ?string;

    public function state(AiProviderCredentials $credentials, string $batchId): AiBatchState;

    /**
     * Must leave a finished batch's results intact.
     */
    public function cancel(AiProviderCredentials $credentials, string $batchId): void;

    /**
     * Requests without an entry were never processed and are not charged.
     *
     * @return array<string, AiBatchItemResult> keyed by custom ID
     */
    public function results(AiProviderCredentials $credentials, string $batchId): array;

    /**
     * Deletes the batch's stored inputs and results at the provider once they are
     * no longer needed. Failures are reported, not thrown.
     */
    public function discard(AiProviderCredentials $credentials, string $batchId): void;
}
