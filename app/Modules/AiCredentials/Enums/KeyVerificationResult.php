<?php

namespace App\Modules\AiCredentials\Enums;

enum KeyVerificationResult
{
    case Valid;

    /** The provider does not know this key. */
    case Rejected;

    /** The provider knows the key but does not let it list models. */
    case InsufficientPermissions;

    /** The provider could not be asked right now; nothing is known about the key. */
    case Unavailable;
}
