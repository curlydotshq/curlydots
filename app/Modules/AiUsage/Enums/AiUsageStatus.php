<?php

namespace App\Modules\AiUsage\Enums;

enum AiUsageStatus: string
{
    case Succeeded = 'succeeded';
    case Failed = 'failed';
}
