<?php

namespace App\Modules\Billing\Services;

use App\Models\Team;
use App\Modules\AiUsage\Contracts\AiSpendStatus;

class HostedSpendStatus implements AiSpendStatus
{
    public function __construct(private readonly TeamBilling $billing) {}

    public function isPaused(): bool
    {
        return HostedSpend::paused();
    }

    public function paymentFailed(Team $team): bool
    {
        return $this->billing->enabled() && $this->billing->hasFailedPayment($team);
    }
}
