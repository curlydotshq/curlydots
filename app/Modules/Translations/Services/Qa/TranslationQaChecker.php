<?php

namespace App\Modules\Translations\Services\Qa;

use App\Modules\Translations\Data\TranslationQaIssue;
use App\Modules\Translations\Enums\TranslationQaCheck;
use App\Modules\Translations\Enums\TranslationQaConfidence;
use App\Modules\Translations\Enums\TranslationQaSeverity;
use Illuminate\Support\Str;
use IntlChar;

/**
 * Compares a translation with its source text by rules alone, without a request or a
 * database. Nobody declares the placeholder syntax of a project, so it is inferred, and
 * where a text can be read in more than one way the check stays silent or reports medium
 * confidence.
 */
class TranslationQaChecker
{
    /** Variables a plural variant may leave out, because its text names the amount. */
    private const COUNT_NAMES = ['count', 'n', 'num', 'number', 'smart_count', 'total', 'amount', 'quantity'];

    /** Smaller numbers are often written as words. */
    private const LARGEST_NUMBER_WORD = 12;

    public function __construct(
        private MarkupChecker $markup,
        private LinkChecker $links,
    ) {}

    /**
     * @return list<TranslationQaIssue>
     */
    public function check(string $source, string $target, string $key = '', string $context = ''): array
    {
        $source = str_replace("\r\n", "\n", $source);
        $target = str_replace("\r\n", "\n", $target);

        if (Str::trim($source) === '') {
            return [];
        }

        if (Str::trim($target) === '') {
            return [new TranslationQaIssue(TranslationQaCheck::EmptyValue, TranslationQaSeverity::Error, TranslationQaConfidence::High, true)];
        }

        if ($source === $target) {
            return [];
        }

        $expected = VariableParser::parse($source, $context);
        $actual = VariableParser::parse($target, $context, in_array('printf', array_column($expected['variables'], 'family'), true));
        $hasVariants = $expected['has_branches'] || $actual['has_branches'] || substr_count($expected['rest'], '|') !== substr_count($actual['rest'], '|');

        $issues = [
            ...$this->variableIssues($expected, $actual, $source, $key),
            ...$this->markup->check($source, $target, $hasVariants),
            ...$this->links->check($source, $target),
            ...$this->lineBreakIssues($source, $target, $hasVariants),
            ...$this->whitespaceIssues($source, $target),
            ...$hasVariants ? [] : $this->numberIssues($expected['rest'], $actual['rest']),
        ];

        return array_values(array_combine(array_map(static fn (TranslationQaIssue $issue): string => $issue->fingerprint(), $issues), $issues));
    }

    /**
     * @param  array{variables: array<string, array{raw: string, certain: bool, family: string, name: string, type: string, format: string}>, rest: string, malformed: bool, has_branches: bool, has_percent_escape: bool}  $expected
     * @param  array{variables: array<string, array{raw: string, certain: bool, family: string, name: string, type: string, format: string}>, rest: string, malformed: bool, has_branches: bool, has_percent_escape: bool}  $actual
     * @return list<TranslationQaIssue>
     */
    private function variableIssues(array $expected, array $actual, string $source, string $key): array
    {
        $issues = [];
        $families = array_column($expected['variables'], 'family');
        $isPluralKey = preg_match('/[_.-](?:zero|one|two)$/i', $key) === 1;
        $maySkip = static fn (array $variable): bool => $isPluralKey && in_array(strtolower($variable['name']), self::COUNT_NAMES, true);
        $missing = array_filter(array_diff_key($expected['variables'], $actual['variables']), static fn (array $variable): bool => ! $maySkip($variable));
        $unexpected = array_filter(
            array_diff_key($actual['variables'], $expected['variables']),
            static fn (array $variable): bool => ! $maySkip($variable)
                && (! in_array($variable['family'], VariableParser::AMBIGUOUS_FAMILIES, true) || in_array($variable['family'], $families, true)),
        );

        // "${price}" may be a currency sign in front of {price}, which moves in other languages.
        foreach ($missing as $id => $variable) {
            $withoutSign = 'single:'.$variable['name'];

            if ($variable['family'] === 'template' && isset($unexpected[$withoutSign])) {
                if (! str_contains($actual['rest'], '$')) {
                    $issues[] = $this->variableIssue(TranslationQaCheck::ChangedVariable, false, $variable['raw'], $unexpected[$withoutSign]['raw']);
                }

                unset($missing[$id], $unexpected[$withoutSign]);
            }
        }

        if (count($missing) === 1 && count($unexpected) === 1) {
            $before = reset($missing);
            $after = reset($unexpected);
            $issues[] = $this->variableIssue(TranslationQaCheck::ChangedVariable, $before['certain'] && $after['certain'], $before['raw'], $after['raw']);
        } else {
            $variants = explode('|', $source);

            foreach ($missing as $variable) {
                // One variant of a plural may name the amount instead.
                $inEveryVariant = count(array_filter($variants, static fn (string $variant): bool => ! str_contains($variant, $variable['raw']))) === 0;
                $issues[] = $this->variableIssue(TranslationQaCheck::MissingVariable, $variable['certain'] && (count($variants) === 1 || $inEveryVariant), $variable['raw'], null);
            }

            foreach ($unexpected as $variable) {
                // The source text may show the same name in an escaped or literal form.
                $isLiteral = $variable['family'] !== 'printf' && $variable['family'] !== 'positional' && ! ctype_digit($variable['name']) && str_contains($source, '{'.$variable['name']);
                $issues[] = $this->variableIssue(TranslationQaCheck::UnexpectedVariable, $variable['certain'] && ! $isLiteral, null, $variable['raw']);
            }
        }

        foreach (array_intersect_key($expected['variables'], $actual['variables']) as $id => $variable) {
            $translated = $actual['variables'][$id];

            if ($variable['type'] !== $translated['type']) {
                $isPrintf = in_array($variable['family'], ['printf', 'python'], true);
                $issues[] = $this->variableIssue(
                    TranslationQaCheck::IncompatibleFormat,
                    $variable['certain'] && $translated['certain'],
                    $isPrintf ? $variable['raw'] : $this->typeLabel($variable),
                    $isPrintf ? $translated['raw'] : $this->typeLabel($translated),
                );
            } elseif ($variable['format'] !== $translated['format']) {
                $issues[] = new TranslationQaIssue(TranslationQaCheck::IncompatibleFormat, TranslationQaSeverity::Warning, TranslationQaConfidence::Medium, true, $variable['raw'], $translated['raw']);
            }
        }

        if ($actual['malformed'] && ! $expected['malformed']) {
            $issues[] = $this->variableIssue(TranslationQaCheck::IncompatibleFormat, true, $this->firstBranchLabel($expected['variables']) ?? '{…}', null);
        }

        // In a printf text a bare "%" starts the next variable.
        if ($expected['has_percent_escape'] && in_array('printf', $families, true)
            && ! str_contains($expected['rest'], '%') && str_contains($actual['rest'], '%')) {
            $issues[] = $this->variableIssue(TranslationQaCheck::IncompatibleFormat, true, '%%', '%');
        }

        return $issues;
    }

    private function variableIssue(TranslationQaCheck $check, bool $certain, ?string $expected, ?string $actual): TranslationQaIssue
    {
        return new TranslationQaIssue($check, TranslationQaSeverity::Error, $certain ? TranslationQaConfidence::High : TranslationQaConfidence::Medium, true, $expected, $actual);
    }

    /**
     * @param  array{name: string, type: string}  $variable
     */
    private function typeLabel(array $variable): string
    {
        return $variable['type'] === ''
            ? "{{$variable['name']}}"
            : '{'.$variable['name'].', '.str_replace(':', ': ', $variable['type']).'}';
    }

    /**
     * @param  array<string, array{raw: string, type: string}>  $variables
     */
    private function firstBranchLabel(array $variables): ?string
    {
        foreach ($variables as $variable) {
            if (preg_match('/^(?:plural|selectordinal|select:)/', $variable['type']) === 1) {
                return $variable['raw'];
            }
        }

        return null;
    }

    /**
     * Compares real line breaks inside the text and written ones ("\n"). In block markup
     * and plural syntax real ones only format the source.
     *
     * @return list<TranslationQaIssue>
     */
    private function lineBreakIssues(string $source, string $target, bool $hasVariants): array
    {
        $issues = [];
        $isBlockMarkup = preg_match('~</(?:p|div|li|ul|ol|table|tr|td|h[1-6]|section)>~i', $source) === 1;
        $hasFilePath = preg_match('/\b[A-Za-z]:\\\\/', $source) === 1;

        if (! $isBlockMarkup && ! $hasVariants) {
            $issues[] = $this->lineBreakIssue(substr_count(Str::trim($source), "\n"), substr_count(Str::trim($target), "\n"), 'line break');
        }

        if (! $hasFilePath) {
            $written = static fn (string $text): int => (int) preg_match_all('/(?<!\\\\)\\\\n/', $text);
            $issues[] = $this->lineBreakIssue($hasVariants ? min(1, $written($source)) : $written($source), $hasVariants ? min(1, $written($target)) : $written($target), 'written \n');
        }

        return array_values(array_filter($issues));
    }

    private function lineBreakIssue(int $expected, int $actual, string $unit): ?TranslationQaIssue
    {
        $label = static fn (int $count): string => ($count === 0 ? 'no' : (string) $count).' '.($count === 1 || $unit !== 'line break' ? $unit : $unit.'s');

        return $expected === $actual ? null : new TranslationQaIssue(
            TranslationQaCheck::LineBreaks,
            TranslationQaSeverity::Warning,
            $expected === 0 || $actual === 0 ? TranslationQaConfidence::High : TranslationQaConfidence::Medium,
            true,
            $label($expected),
            $label($actual),
        );
    }

    /**
     * Spaces at the edges usually join a text to the next one. A correction could not
     * restore them, because the model's output is trimmed.
     *
     * @return list<TranslationQaIssue>
     */
    private function whitespaceIssues(string $source, string $target): array
    {
        $issues = [];
        $usesNoSpaces = preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\x{3000}-\x{303F}\x{FF00}-\x{FFEF}]\s*$/u', $target) === 1;

        foreach (['at the start' => '/^[\s\p{Z}]+/u', 'at the end' => '/[\s\p{Z}]+$/u'] as $edge => $pattern) {
            $expected = preg_match($pattern, $source) === 1;
            $actual = preg_match($pattern, $target) === 1;

            if ($expected !== $actual && ! ($expected && $usesNoSpaces)) {
                $issues[] = new TranslationQaIssue(
                    TranslationQaCheck::Whitespace,
                    TranslationQaSeverity::Warning,
                    TranslationQaConfidence::High,
                    false,
                    $expected ? "a space {$edge}" : "no space {$edge}",
                    $actual ? "a space {$edge}" : "no space {$edge}",
                );
            }
        }

        $doubled = '/\S {2,}\S/u';

        if (preg_match($doubled, $target) === 1 && preg_match($doubled, $source) !== 1) {
            $issues[] = new TranslationQaIssue(TranslationQaCheck::Whitespace, TranslationQaSeverity::Warning, TranslationQaConfidence::Medium, false, 'single spaces', 'several spaces in a row');
        }

        return $issues;
    }

    /**
     * Compares which numbers occur, whatever their separators, order and digits. Numbers
     * are localized in too many ways to ever be certain.
     *
     * @return list<TranslationQaIssue>
     */
    private function numberIssues(string $source, string $target): array
    {
        // "3 PM" and "15 Uhr"; Chinese, Japanese and Korean count in units of ten thousand.
        foreach (['/\d\s*[ap]\.?\s?m\b/iu', '/\d\s*[万萬億亿千百만억천]/u'] as $otherNotation) {
            if (preg_match($otherNotation, $source) !== preg_match($otherNotation, $target)) {
                return [];
            }
        }

        $expected = $this->numbers($source);
        $actual = $this->numbers($target);
        $missing = array_values(array_diff($expected, $actual));
        $unexpected = array_values(array_diff($actual, $expected));

        if ($missing !== [] && $unexpected !== []) {
            return [$this->numberIssue(implode(', ', $missing), implode(', ', $unexpected))];
        }

        $isNoWord = static fn (string $number): bool => strlen($number) > 2 || (int) $number > self::LARGEST_NUMBER_WORD;
        $missing = array_filter($missing, $isNoWord);
        $unexpected = array_filter($unexpected, $isNoWord);

        return match (true) {
            $missing !== [] => [$this->numberIssue(implode(', ', $missing), null)],
            $unexpected !== [] => [$this->numberIssue(null, implode(', ', $unexpected))],
            default => [],
        };
    }

    private function numberIssue(?string $expected, ?string $actual): TranslationQaIssue
    {
        return new TranslationQaIssue(TranslationQaCheck::ChangedNumber, TranslationQaSeverity::Warning, TranslationQaConfidence::Medium, true, $expected, $actual);
    }

    /**
     * @return list<string>
     */
    private function numbers(string $text): array
    {
        $text = $this->markup->withoutTags($this->links->withoutLinks($text));
        $text = (string) preg_replace('/&#?\w+;/', ' ', $text);
        $text = (string) preg_replace_callback('/\p{Nd}/u', static fn (array $digit): string => (string) IntlChar::charDigitValue($digit[0]), $text);

        $text = (string) preg_replace_callback(
            '/(?<!\d)\d{1,3}(?:[.,\'’ \x{A0}\x{202F}]\d{2,3})*[.,\'’ \x{A0}\x{202F}]\d{3}(?!\d)/u',
            static fn (array $number): string => (string) preg_replace('/\D+/u', '', $number[0]),
            $text,
        );
        preg_match_all('/\d+/', $text, $matches);

        return array_values(array_unique(array_map(static fn (string $number): string => ltrim($number, '0') ?: '0', $matches[0])));
    }
}
