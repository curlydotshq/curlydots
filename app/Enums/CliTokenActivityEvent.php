<?php

namespace App\Enums;

enum CliTokenActivityEvent: string
{
    case Created = 'created';
    case Approved = 'approved';
    case Activated = 'activated';
    case Deactivated = 'deactivated';
    case Deleted = 'deleted';
    case AuthStatus = 'auth_status';
}
