<?php

namespace App\Modules\Billing\Enums;

use Illuminate\Support\Carbon;

enum BillingInterval: string
{
    case Monthly = 'monthly';
    case Yearly = 'yearly';

    public function stripeInterval(): string
    {
        return match ($this) {
            self::Monthly => 'month',
            self::Yearly => 'year',
        };
    }

    public function addTo(Carbon $date): Carbon
    {
        return match ($this) {
            self::Monthly => $date->addMonthNoOverflow(),
            self::Yearly => $date->addYearNoOverflow(),
        };
    }
}
