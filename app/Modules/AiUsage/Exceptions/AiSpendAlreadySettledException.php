<?php

namespace App\Modules\AiUsage\Exceptions;

use RuntimeException;

/**
 * The request under this spend key was already sent and charged, so it is not sent
 * again; this happens when a queue retry repeats a job that got that far.
 */
class AiSpendAlreadySettledException extends RuntimeException
{
    public function __construct(public readonly string $spendKey)
    {
        parent::__construct("AI request [{$spendKey}] was already sent and charged.");
    }
}
