<?php

namespace App\Modules\Translations\Enums;

enum GlossaryEntryOrigin: string
{
    case Generated = 'generated';
    case User = 'user';
}
