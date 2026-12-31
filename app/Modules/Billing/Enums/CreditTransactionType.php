<?php

namespace App\Modules\Billing\Enums;

enum CreditTransactionType: string
{
    case StarterGrant = 'starter_grant';
    case Purchase = 'purchase';
    case Refund = 'refund';

    /**
     * Free credit is used first, may expire and is never refunded.
     */
    public function isFree(): bool
    {
        return $this === self::StarterGrant;
    }
}
