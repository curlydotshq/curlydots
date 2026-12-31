<?php

namespace App\Modules\Translations\Exceptions;

use RuntimeException;

/**
 * The provider may or may not have created the batch: the create request timed
 * out, lost its connection, got a server error, or was answered without a usable
 * batch ID. The batch must be looked up before its keys are sent again or its
 * holds are released. Like AiProviderRequestException it keeps no previous
 * exception, because the HTTP client's exceptions carry the API key.
 */
class AiBatchSubmissionUncertainException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
