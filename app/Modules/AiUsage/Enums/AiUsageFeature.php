<?php

namespace App\Modules\AiUsage\Enums;

enum AiUsageFeature: string
{
    case Translation = 'translation';
    case TranslationRepair = 'translation_repair';
    case TranslationQuestions = 'translation_questions';
    case Benchmark = 'benchmark';
    case Glossary = 'glossary';
    case TranslationQa = 'translation_qa';
}
