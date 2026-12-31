<?php

namespace App\Modules\AiCredentials\Exceptions;

use RuntimeException;

/**
 * A request that carries a team's key was about to go to a host that is not the
 * team's provider. The request was not sent.
 */
class UntrustedProviderHostException extends RuntimeException
{
    public function __construct(string $host, string $allowedHost)
    {
        parent::__construct("Refused to send a team's AI provider key to [{$host}]; it may only go to [{$allowedHost}].");
    }
}
