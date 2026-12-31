<?php

namespace App\Modules\Billing\Enums;

enum ContractDeclarationType: string
{
    case Withdrawal = 'withdrawal';
    case Cancellation = 'cancellation';
}
