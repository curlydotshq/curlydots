<?php

namespace App\Modules\AiUsage\Exceptions;

use RuntimeException;

/**
 * The spend gate did not hold credit for a request, so it was not sent. $waiting: the
 * team has credit, but other requests in flight hold it.
 */
class AiSpendReservationRefusedException extends RuntimeException
{
    public function __construct(public readonly int $teamId, public readonly string $spendKey = '', public readonly bool $waiting = false)
    {
        parent::__construct("AI request for team [{$teamId}] not sent: the spend gate refused the reservation.");
    }
}
