<?php

namespace App\Modules\AiCredentials\Enums;

enum TeamAiProviderKeyStatus: string
{
    case Active = 'active';

    /** The provider answered 401 or 403 for this key; it is no longer used. */
    case Rejected = 'rejected';
}
