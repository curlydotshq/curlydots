<?php

namespace App\Modules\Translations\Enums;

/**
 * How sure the check is, independent of severity. Medium means the text could also be
 * meant literally or the difference could be a legitimate localization; such a finding
 * is shown to people but never triggers a paid correction.
 */
enum TranslationQaConfidence: string
{
    case High = 'high';
    case Medium = 'medium';
}
