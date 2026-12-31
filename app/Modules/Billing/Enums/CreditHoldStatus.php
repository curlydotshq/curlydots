<?php

namespace App\Modules\Billing\Enums;

enum CreditHoldStatus: string
{
    case Held = 'held';
    case ProviderOnly = 'provider_only';
    case Settled = 'settled';
    case Released = 'released';
}
