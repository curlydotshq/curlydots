<?php

namespace App\Modules\AiUsage\Exceptions;

use Exception;

/**
 * A request was about to be sent with the platform's key for a team that may not
 * spend on it. Nothing was sent. Deliberately not a RuntimeException: callers retry
 * those, and asking again does not change the answer.
 */
class AiSpendNotAllowedException extends Exception
{
    public function __construct(public readonly int $teamId)
    {
        parent::__construct("Team [{$teamId}] may not start AI work paid with the platform's key.");
    }
}
