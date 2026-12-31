<?php

namespace App\Modules\Translations\Enums;

enum TranslationSyncRunStatus: string
{
    case Processing = 'processing';
    case Completed = 'completed';
    case Failed = 'failed';
}
