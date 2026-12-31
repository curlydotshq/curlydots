<?php

namespace App\Modules\AiCredentials\Exceptions;

use RuntimeException;

/**
 * A database query carried a provider key this process decrypted or received. The
 * query was not run. The message holds neither the query nor its values.
 */
class ProviderKeyInQueryException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('A database query carried a provider key and was not run.');
    }
}
