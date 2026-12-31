<?php

namespace App\Modules\AiCredentials\Services;

use App\Models\Team;
use App\Modules\AiCredentials\Contracts\TeamKeyEntitlement;

/**
 * The default. A self-hosted installation sells nothing, so every team may use its
 * own key. Where billing is enabled (the hosted version) the billing module has to
 * bind an implementation that knows the team's plan and payment state; until it
 * does, this one refuses every team, so a missing binding switches hosted team keys
 * off instead of giving them away.
 */
class SelfHostedTeamKeyEntitlement implements TeamKeyEntitlement
{
    public function allows(Team $team): bool
    {
        return ! (bool) config('billing.enabled', false);
    }
}
