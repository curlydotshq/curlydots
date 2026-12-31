<?php

namespace App\Modules\AiCredentials\Contracts;

use App\Models\Team;

/**
 * Whether a team's plan includes running AI requests on its own provider key.
 * Asked when a key is stored and before new work starts on a stored key. A team
 * that loses the entitlement keeps its stored key, can still remove it, and gets no
 * AI requests on the platform's key in its place.
 */
interface TeamKeyEntitlement
{
    public function allows(Team $team): bool;
}
