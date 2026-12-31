<?php

namespace App\Modules\Translations\Services\Qa;

/**
 * Finds the variables in a text without knowing its placeholder syntax. Unmistakable
 * syntaxes count as certain. Forms that also occur in ordinary writing (":name",
 * "$name", "__name__", a quoted "{name}") do not, unless the code context proves them.
 * Escaped and literal forms are skipped.
 *
 * @phpstan-type Variable array{raw: string, certain: bool, family: string, name: string, type: string, format: string}
 */
class VariableParser
{
    /** Forms that are only compared when the source text uses them as well. */
    public const AMBIGUOUS_FAMILIES = ['colon', 'dollar', 'dunder'];

    private const ICU_START = '/(?<!\{)\{\s*([A-Za-z_]\w*|\d+)\s*,\s*(plural|selectordinal|select|number|date|time|spellout|ordinal|duration|list)\b/u';

    private const PRINTF = '/(?<![%\d])%(?:(\d+)\$)?([-+0#\',]*)(\d+|\*)?(?:\.(\d+|\*))?(?:hh|h|ll|l|L|q|j|z|t)?([sdiufFeEgGxXocCaAp@])/u';

    /** Units and plural endings that directly follow a printf variable, as in "%ds". */
    private const PRINTF_SUFFIXES = ['s', 'ms', 'h', 'm', 'min', 'x', 'k', 'px', 'th', 'kb', 'mb', 'gb', 'tb', 'b', 'km', 'kg', 'g', 'cm', 'mm', 'w', 'd'];

    /** @var array<string, Variable> */
    private array $variables = [];

    private string $text = '';

    private string $context = '';

    private bool $malformed = false;

    private bool $hasBranches = false;

    private bool $hasPercentEscape = false;

    private int $positional = 0;

    private function __construct() {}

    /**
     * @param  bool  $usesPrintf  The text belongs to one that uses printf variables, so a letter may follow them directly.
     * @return array{variables: array<string, Variable>, rest: string, malformed: bool, has_branches: bool, has_percent_escape: bool}
     */
    public static function parse(string $text, string $context = '', bool $usesPrintf = false): array
    {
        $parser = new self;
        $parser->context = $context;
        $parser->text = $text;
        $parser->run($usesPrintf);

        return [
            'variables' => $parser->variables,
            'rest' => $parser->text,
            'malformed' => $parser->malformed,
            'has_branches' => $parser->hasBranches,
            'has_percent_escape' => $parser->hasPercentEscape,
        ];
    }

    private function run(bool $usesPrintf): void
    {
        // Literal forms: \{name\}, '{' and the vue-i18n literal {'@'}.
        $this->take('/\\\\\{[^{}]*\\\\?\}|\{\'[^\']*\'\}|\'[{}]+\'/u', static fn (): null => null);
        $this->takeIcu();
        $this->take('/\{\{\{?\s*-?\s*([A-Za-z_$@][\w.$\[\]-]*)\s*([,|:(][^{}]*)?\}\}\}?/u', fn (array $m) => $this->add('double', $m[1], $m[0], format: $m[2] ?? ''));
        $this->take('/\$\{([^{}]+)\}/u', fn (array $m) => $this->add('template', $m[1], $m[0]));
        $this->take('/[%#]\{([^{}]+)\}/u', fn (array $m) => $this->add('ruby', $m[1], $m[0]));
        $this->take('/%<(\w+)>[-+0#]*\d*(?:\.\d+)?[sdifgxX]/u', fn (array $m) => $this->add('ruby', $m[1], $m[0]));
        $this->take('/%\((\w+)\)[-+0# ]*\d*(?:\.\d+)?([sdifgxXr])/u', fn (array $m) => $this->add('python', $m[1], $m[0], type: $this->printfType($m[2])));
        $this->take('/\$t\([^()]*\)/u', fn (array $m) => $this->add('nested', $m[0], $m[0]));
        $this->take('/(?<![\w.])@(?:\.\w+)?:[A-Za-z_]\w*(?:\.\w+)*/u', fn (array $m) => $this->add('nested', $m[0], $m[0]));
        $this->stripPluralSelectors();
        $this->takeSingleBraces();
        $this->take('/(?<![%\w])%([A-Za-z_][\w.-]+)%(?![%\w])/u', fn (array $m) => preg_match('/^l*[sdiufgx]$/', $m[1]) === 1 ? false : $this->add('percent', $m[1], $m[0]));
        $this->takePrintf($usesPrintf);
        $this->take('/(?<![\w$])\$([A-Za-z_]\w*)\$(?![\w$])/u', fn (array $m) => $this->add('chrome', $m[1], $m[0]));
        $this->take('/(?<![\w:\/.\\\\]):([A-Za-z_]\w*)(?![\w:\/])/u', fn (array $m) => $this->add('colon', mb_strtolower($m[1]), $m[0], certain: $this->isLaravelVariable($m[1])));
        $this->take('/(?<!\w)__([A-Za-z]\w*?)__(?!\w)/u', fn (array $m) => $this->add('dunder', $m[1], $m[0], certain: false));
        $this->take('/(?<![\w$\\\\])\$([A-Za-z_]\w*)/u', fn (array $m) => $this->add('dollar', $m[1], $m[0], certain: false));
    }

    /**
     * Hands every match to $use and blanks it, so that later patterns do not see it. A
     * match $use answers with false stays in the text.
     *
     * @param  callable(array<int, string>, int): (bool|null)  $use  receives the groups and the byte offset
     */
    private function take(string $pattern, callable $use): void
    {
        if (preg_match_all($pattern, $this->text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) < 1) {
            return;
        }

        foreach ($matches as $match) {
            $groups = array_map(static fn (array $group): string => $group[0], $match);

            if ($use($groups, $match[0][1]) !== false) {
                $this->blank($match[0][1], strlen($match[0][0]));
            }
        }
    }

    private function blank(int $offset, int $length): void
    {
        $this->text = substr_replace($this->text, str_repeat("\x1F", $length), $offset, $length);
    }

    private function add(string $family, string $name, string $raw, bool $certain = true, string $type = '', string $format = ''): null
    {
        $name = (string) preg_replace('/\s+/u', '', $name);
        $id = "{$family}:{$name}";
        $known = $this->variables[$id] ?? null;
        $this->variables[$id] = $known === null
            ? ['raw' => $raw, 'certain' => $certain, 'family' => $family, 'name' => $name, 'type' => $type, 'format' => (string) preg_replace('/\s+/u', '', $format)]
            : [...$known, 'certain' => $known['certain'] || $certain];

        return null;
    }

    /**
     * Reads ICU arguments with a type. Plural and select branches are read like texts of
     * their own; which plural categories exist depends on the language, so they are not
     * compared. Select keys come from code and are.
     */
    private function takeIcu(): void
    {
        $offset = 0;

        while (preg_match(self::ICU_START, $this->text, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $start = $match[0][1];
            $end = $this->closingBrace($this->text, $start);
            $type = $match[2][0];

            if ($end === null) {
                $this->malformed = true;
                $this->add('single', $match[1][0], '{'.$match[1][0].', '.$type.', …}', type: $type);
                $this->blank($start, strlen($this->text) - $start);

                return;
            }

            $bodyStart = $start + strlen($match[0][0]);
            $body = substr($this->text, $bodyStart, $end - $bodyStart);
            $hasBranches = in_array($type, ['plural', 'selectordinal', 'select'], true);
            $keys = $hasBranches ? $this->readBranches($body) : [];
            sort($keys);
            $this->malformed = $this->malformed || ($hasBranches && ! in_array('other', $keys, true));
            $this->hasBranches = $this->hasBranches || $hasBranches;
            $this->add(
                'single',
                $match[1][0],
                $hasBranches ? '{'.$match[1][0].', '.$type.', …}' : substr($this->text, $start, $end - $start + 1),
                type: $type === 'select' ? 'select:'.implode('|', $keys) : $type,
                format: $hasBranches ? '' : $body,
            );
            $this->blank($start, $end - $start + 1);
            $offset = $end + 1;
        }
    }

    /**
     * @return list<string> the keys of the branches, none when they cannot be read
     */
    private function readBranches(string $body): array
    {
        $keys = [];
        $offset = 0;

        while (preg_match('/\G[\s,]*(?:offset:\s*\d+\s*)?([^\s{},]+)\s*\{/u', $body, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $start = $match[0][1] + strlen($match[0][0]) - 1;
            $end = $this->closingBrace($body, $start);

            if ($end === null) {
                return [];
            }

            $keys[] = $match[1][0];
            $branch = self::parse(substr($body, $start + 1, $end - $start - 1), $this->context);
            $this->malformed = $this->malformed || $branch['malformed'];
            $this->variables += $branch['variables'];
            $offset = $end + 1;
        }

        return trim(substr($body, $offset)) === '' ? $keys : [];
    }

    private function closingBrace(string $text, int $start): ?int
    {
        $depth = 0;

        for ($position = $start, $length = strlen($text); $position < $length; $position++) {
            $depth += match ($text[$position]) {
                '{' => 1,
                '}' => -1,
                default => 0,
            };

            if ($depth === 0) {
                return $position;
            }
        }

        return null;
    }

    /**
     * Laravel's plural selectors ("{0} None|[1,*] Some") look like variables but are not.
     */
    private function stripPluralSelectors(): void
    {
        if (preg_match('/^\s*(?:\{\d+\}|\[[\d*]+\s*,\s*[\d*]+\])\s*[^\s|][^|]*\|/u', $this->text) === 1) {
            $this->take('/(?:^|(?<=\|))\s*(?:\{\d+\}|\[[\d*]+\s*,\s*[\d*]+\])/u', static fn (): null => null);
        }
    }

    private function takeSingleBraces(): void
    {
        $original = $this->text;

        // "file{s}" is an optional ending, not a variable.
        $this->take('/(?<=\p{L})\{(?:s|es|e|n|en|r|er|x)\}/u', static fn (): null => null);
        $this->take('/\{\s*\$?([A-Za-z_][\w.-]*|\d+)\s*((?:![rsa])?(?::[^{}\s]+)?)\s*\}/u', function (array $m, int $offset) use ($original): null {
            // ICU reads '{name}' as literal text, other formats as a quoted variable.
            $quoted = $offset > 0 && $original[$offset - 1] === "'" && ($original[$offset + strlen($m[0])] ?? '') === "'";
            // "{Optional}" is as likely a note as a variable.
            $capitalized = preg_match('/^[A-Z][a-z]+$/', $m[1]) === 1 && ! $this->contextNames($m[1]);

            return $this->add('single', $m[1], $m[0], certain: ! $quoted && ! $capitalized, format: $m[2] ?? '');
        });
        $before = $this->text;
        // "function () {}" and "options = {}" are code, not a variable.
        $this->take('/\{\}/', fn (array $m, int $offset) => preg_match('/[)=]\s*$/', substr($before, 0, $offset)) === 1
            ? null
            : $this->add('positional', (string) $this->positional++, $m[0]));
    }

    /**
     * Unnumbered variables count as numbered in order of appearance, because that is how
     * their arguments are assigned. Date patterns such as "%d.%m.%Y" are localized on
     * purpose and hold no variables.
     */
    private function takePrintf(bool $usesPrintf): void
    {
        $this->take('/%%/u', function (): null {
            $this->hasPercentEscape = true;

            return null;
        });

        if (preg_match('/%[-_]?[YmBbHMSyIjZ](?![A-Za-z])/', $this->text) === 1) {
            return;
        }

        $original = $this->text;
        $next = 1;
        $this->take(self::PRINTF, function (array $m, int $offset) use ($original, $usesPrintf, &$next): ?false {
            $following = preg_match('/^\p{Latin}+/u', substr($original, $offset + strlen($m[0])), $letters) === 1 ? mb_strtolower($letters[0]) : '';
            $numbered = $m[1] !== '';

            // "50 %discount" is a percentage in front of a word.
            if ($following !== '' && ! $numbered && ! $usesPrintf && ! in_array($following, self::PRINTF_SUFFIXES, true)) {
                return false;
            }

            $index = $numbered ? (int) $m[1] : $next++;
            $this->add(
                'printf',
                (string) $index,
                $m[0],
                certain: str_contains('sdiuf@', $m[5]),
                type: $this->printfType($m[5]),
                format: ($m[4] ?? '') === '' ? '' : '.'.$m[4],
            );

            return null;
        });
    }

    private function printfType(string $conversion): string
    {
        return match (true) {
            str_contains('diu', $conversion) => 'integer',
            str_contains('xXo', $conversion) => 'hexadecimal',
            str_contains('fFeEgGaA', $conversion) => 'decimal',
            $conversion === '@' => 'object',
            default => 'string',
        };
    }

    private function isLaravelVariable(string $name): bool
    {
        return str_contains($name, '_')
            || preg_match('/__\(|\btrans(?:_choice)?\(|@lang\b|\bLang::|\.php\b/', $this->context) === 1
            || $this->contextNames($name);
    }

    /**
     * Whether the code passes an argument of this name.
     */
    private function contextNames(string $name): bool
    {
        return preg_match('/\b'.preg_quote($name, '/').'[\'"]?\s*(?:=>|:|=)/i', $this->context) === 1;
    }
}
