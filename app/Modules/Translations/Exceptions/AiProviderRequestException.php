<?php

namespace App\Modules\Translations\Exceptions;

use RuntimeException;

/**
 * A provider rejected a request (4xx), kept failing after retries (5xx), or was
 * unreachable. It deliberately keeps no previous exception, because the HTTP
 * client's exceptions carry the request headers, which hold the API key.
 */
class AiProviderRequestException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
