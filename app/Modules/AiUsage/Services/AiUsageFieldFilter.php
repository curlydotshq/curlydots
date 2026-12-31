<?php

namespace App\Modules\AiUsage\Services;

use App\Modules\AiUsage\Contracts\AiSecretDetector;

/**
 * Keeps provider-controlled text out of the usage ledger and the reports built from
 * it. Error codes are limited to a known list, so a provider response cannot place
 * free text (or key material) in a column admins see. Provider request IDs are kept
 * only when they look like an ID and AiSecretDetector finds no key in them. Reports apply the same filter
 * when reading, so rows written before it existed are shown safely too.
 */
final class AiUsageFieldFilter
{
    public const UNKNOWN_ERROR = 'provider_error';

    /**
     * Codes this application writes, plus the error codes and types OpenAI and
     * Anthropic document for batch results.
     *
     * @var list<string>
     */
    private const ERROR_CODES = [
        'provider_error', 'rate_limited', 'connection_failed', 'submit_failed', 'invalid_provider_id', 'submission_unconfirmed',
        'output_truncated', 'response_lost', 'late_result', 'credentials_unavailable', 'key_rejected', 'plan_required', 'key_removed', 'key_replaced', 'key_undecryptable',
        'batch_not_processed', 'malformed_response', 'malformed_batch', 'batch_error',
        'batch_cancelled', 'batch_canceled', 'batch_expired', 'batch_errored', 'batch_unknown',
        'invalid_request_error', 'authentication_error', 'permission_error', 'not_found_error',
        'request_too_large', 'rate_limit_error', 'api_error', 'overloaded_error', 'billing_error',
        'timeout_error', 'rate_limit_exceeded', 'server_error', 'insufficient_quota',
        'context_length_exceeded', 'model_not_found', 'invalid_prompt', 'content_filter', 'request_timeout',
    ];

    public static function errorCode(?string $errorCode): ?string
    {
        if ($errorCode === null) {
            return null;
        }

        return in_array($errorCode, self::ERROR_CODES, true) || preg_match('/^(http_\d{3}|gemini_error_\d{1,5})$/', $errorCode) === 1
            ? $errorCode
            : self::UNKNOWN_ERROR;
    }

    public static function providerRequestId(?string $requestId): ?string
    {
        if ($requestId === null
            || preg_match('/^[A-Za-z0-9_.:-]{1,128}$/', $requestId) !== 1
            || app(AiSecretDetector::class)->containsSecret($requestId)) {
            return null;
        }

        return $requestId;
    }
}
