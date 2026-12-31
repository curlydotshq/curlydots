<?php

namespace App\Modules\AiUsage\Enums;

enum AiProcessingMode: string
{
    case Standard = 'standard';
    case Batch = 'batch';
}
