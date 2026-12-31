<?php

namespace App\Modules\Billing\Enums;

/**
 * An ordinary cancellation ends the contract under its term. An extraordinary one
 * (§ 314 BGB) claims a good reason to end it early, which a person must review.
 */
enum CancellationKind: string
{
    case Ordinary = 'ordinary';
    case Extraordinary = 'extraordinary';
}
