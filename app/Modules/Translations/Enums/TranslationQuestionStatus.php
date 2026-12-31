<?php

namespace App\Modules\Translations\Enums;

enum TranslationQuestionStatus: string
{
    case Open = 'open';
    case Answered = 'answered';
    case Dismissed = 'dismissed';
    case Undone = 'undone';
}
