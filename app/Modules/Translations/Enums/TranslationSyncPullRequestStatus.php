<?php

namespace App\Modules\Translations\Enums;

enum TranslationSyncPullRequestStatus: string
{
    case NotApplicable = 'not_applicable';
    case Pending = 'pending';
    case Created = 'created';
    case Noop = 'noop';
    case Failed = 'failed';
}
