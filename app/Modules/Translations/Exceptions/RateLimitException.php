<?php

namespace App\Modules\Translations\Exceptions;

use RuntimeException;
use Throwable;

class RateLimitException extends RuntimeException
{
    public function __construct(
        string $message = 'AI translation rate limit reached.',
        private ?int $retryAfterSeconds = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function retryAfterSeconds(): ?int
    {
        return $this->retryAfterSeconds;
    }
}
