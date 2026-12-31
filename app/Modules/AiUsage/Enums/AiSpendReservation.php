<?php

namespace App\Modules\AiUsage\Enums;

/**
 * What AiSpendGate::reserve decided. Held: send the request. AlreadySettled: the
 * request under this key already ran and was charged, so send nothing and treat
 * the work as done. Waiting: the team has credit, but other requests in flight hold
 * it, so try again once they end. StandardOnly: less credit is left than a batch
 * item can cost, so send it as a standard request, which may spend the rest.
 * Refused: the team has no credit or a failed plan payment, the provider's daily
 * limit is reached, the model has no price, or the key belongs to another team.
 */
enum AiSpendReservation: string
{
    case Held = 'held';
    case AlreadySettled = 'already_settled';
    case Waiting = 'waiting';
    case StandardOnly = 'standard_only';
    case Refused = 'refused';
}
