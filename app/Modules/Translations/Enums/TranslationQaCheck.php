<?php

namespace App\Modules\Translations\Enums;

enum TranslationQaCheck: string
{
    case EmptyValue = 'empty_value';
    case MissingVariable = 'missing_variable';
    case UnexpectedVariable = 'unexpected_variable';
    case ChangedVariable = 'changed_variable';
    case IncompatibleFormat = 'incompatible_format';
    case BrokenMarkup = 'broken_markup';
    case ChangedLink = 'changed_link';
    case LineBreaks = 'line_breaks';
    case Whitespace = 'whitespace';
    case ChangedNumber = 'changed_number';
    case MeaningMismatch = 'meaning_mismatch';
    case Untranslated = 'untranslated';
    case TerminologyInconsistency = 'terminology_inconsistency';
    case ToneMismatch = 'tone_mismatch';

    public function isAiCheck(): bool
    {
        return match ($this) {
            self::MeaningMismatch, self::Untranslated, self::TerminologyInconsistency, self::ToneMismatch => true,
            default => false,
        };
    }

    /**
     * Explains a finding of this check to a person, and to the model that corrects it. For
     * an AI check, $actual is the explanation of the model that confirmed it, if any.
     */
    public function message(?string $expected, ?string $actual): string
    {
        $explanation = $actual === null ? '' : ' '.$actual;

        return match ($this) {
            self::EmptyValue => 'The translation is empty.',
            self::MissingVariable => "The variable {$expected} from the source text is missing.",
            self::UnexpectedVariable => "The variable {$actual} does not exist in the source text.",
            self::ChangedVariable => "The variable {$expected} was changed to {$actual}.",
            self::IncompatibleFormat => $actual === null
                ? "The format {$expected} is incomplete or not closed properly."
                : "The format {$actual} does not match {$expected} in the source text.",
            self::BrokenMarkup => match (true) {
                $expected === null => "The markup {$actual} does not exist in the source text.",
                $actual === null => "The markup {$expected} from the source text is missing or not closed properly.",
                default => "The markup {$expected} was changed to {$actual}.",
            },
            self::ChangedLink => match (true) {
                $expected === null => "The link or address {$actual} does not exist in the source text.",
                $actual === null => "The link or address {$expected} from the source text is missing.",
                default => "The link or address {$expected} was changed to {$actual}.",
            },
            self::LineBreaks => "The source text has {$expected}, the translation has {$actual}.",
            self::Whitespace => "The source text has {$expected}, the translation has {$actual}.",
            self::ChangedNumber => match (true) {
                $expected === null => "The number {$actual} does not appear in the source text.",
                $actual === null => "The number {$expected} from the source text is missing.",
                default => "The number {$expected} may have been changed to {$actual}.",
            },
            self::MeaningMismatch => 'The translation does not match the meaning of the source text.'.$explanation,
            self::Untranslated => 'The translation appears to be untranslated or in the wrong language.',
            self::TerminologyInconsistency => $expected !== null
                ? "The translation does not use the glossary term {$expected}.{$explanation}"
                : 'The translation uses inconsistent terminology.'.$explanation,
            self::ToneMismatch => 'The translation does not match the project tone or formality rules.'.$explanation,
        };
    }
}
