<?php

namespace App\Modules\Billing\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;
use Stripe\Exception\ApiErrorException;

/**
 * Stripe refused (4xx) or failed (5xx, already retried) a request. Both are reported:
 * a rejection usually means our configuration or request is wrong.
 */
class BillingProviderException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $stripeStatus,
        ?ApiErrorException $previous = null,
        public readonly ?string $stripeCode = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function fromStripe(ApiErrorException $exception): self
    {
        $status = $exception->getHttpStatus();

        if ($status !== null && $status >= 400 && $status < 500) {
            return new self('Stripe rejected the billing request. Please try again later or contact support.', $status, $exception, $exception->getStripeCode());
        }

        return new self('Stripe is not reachable right now. Please try again in a few minutes.', $status, $exception, $exception->getStripeCode());
    }

    public function isRejection(): bool
    {
        return $this->stripeStatus !== null && $this->stripeStatus >= 400 && $this->stripeStatus < 500;
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], $this->isRejection() ? 422 : 503);
    }
}
