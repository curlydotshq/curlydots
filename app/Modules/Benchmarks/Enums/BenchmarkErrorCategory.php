<?php

namespace App\Modules\Benchmarks\Enums;

enum BenchmarkErrorCategory: string
{
    case Mistranslation = 'mistranslation';
    case Negation = 'negation';
    case Omission = 'omission';
    case Addition = 'addition';
    case NumberOrUnit = 'number_or_unit';
    case NamedEntity = 'named_entity';
    case PlaceholderOrMarkup = 'placeholder_or_markup';
    case Terminology = 'terminology';
    case FormalityOrRegister = 'formality_or_register';
    case Grammar = 'grammar';
    case Fluency = 'fluency';
    case LocaleConvention = 'locale_convention';
    case Untranslated = 'untranslated';
    case InstructionViolation = 'instruction_violation';
    case Other = 'other';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $category): string => $category->value, self::cases());
    }
}
