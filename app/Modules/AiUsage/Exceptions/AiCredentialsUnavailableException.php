<?php

namespace App\Modules\AiUsage\Exceptions;

use RuntimeException;
use Throwable;

/**
 * The key a team's work needs can no longer be used, for example because the
 * provider rejected it or it cannot be decrypted. New work for that team is skipped
 * and work already holding these credentials treats the remaining results as lost.
 * $errorCode is a short, key-free code such as "key_rejected".
 */
class AiCredentialsUnavailableException extends RuntimeException
{
    public function __construct(
        string $message = '',
        public readonly string $errorCode = 'credentials_unavailable',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
