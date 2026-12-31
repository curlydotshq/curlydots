<?php

namespace App\Modules\AiUsage\Enums;

enum AiCredentialSource: string
{
    case Platform = 'platform';
    case Team = 'team';
}
