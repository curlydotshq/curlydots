<?php

namespace App\Modules\Translations\Enums;

/**
 * How bad a finding is if it is real: an error breaks the text at runtime or loses
 * information, a warning deserves a look.
 */
enum TranslationQaSeverity: string
{
    case Error = 'error';
    case Warning = 'warning';
}
