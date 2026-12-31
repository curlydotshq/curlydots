<?php

namespace App\Modules\AiCredentials\Exceptions;

use RuntimeException;

/**
 * A provider response contained the very key the request was sent with. The
 * response is discarded; the message names only where it was found.
 */
class ProviderKeyInOutputException extends RuntimeException
{
    public function __construct(string $where)
    {
        parent::__construct("A provider response contained the provider key and was discarded ({$where}).");
    }
}
