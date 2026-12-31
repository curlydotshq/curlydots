<?php

namespace App\Modules\Billing\Enums;

enum ContractKind: string
{
    case Plan = 'plan';
    case Credit = 'credit';
}
