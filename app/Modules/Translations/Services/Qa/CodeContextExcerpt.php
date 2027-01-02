<?php

namespace App\Modules\Translations\Services\Qa;

use App\Modules\Translations\Models\TranslationKey;
use Illuminate\Support\Str;

/**
 * The part of a key's stored code context that is worth sending with a quality check: the lines
 * around each use of the key. Line numbers are left out, so code that only moved gives the same
 * prompt and the same cached answer.
 */
final class CodeContextExcerpt
{
    public const MAX_LENGTH = 6000;

    private const MAX_USAGES = 5;

    private const MAX_PATH_LENGTH = 200;

    private const MAX_LINE_LENGTH = 300;

    public static function for(TranslationKey $translationKey): string
    {
        $usages = [];

        foreach (self::usages(trim((string) $translationKey->context)) as $usage) {
            $usages[$usage['path']."\n".$usage['snippet']] = $usage;
        }

        $left = count($usages) - self::MAX_USAGES;
        $usages = array_slice(array_values($usages), 0, self::MAX_USAGES);
        $note = $left > 0 ? "(Not shown: {$left} more)" : '';
        $remaining = self::MAX_LENGTH - mb_strlen($note);
        $excerpts = [];

        foreach ($usages as $index => $usage) {
            $header = $usage['path'] === '' ? '' : 'File: '.mb_substr($usage['path'], 0, self::MAX_PATH_LENGTH)."\n";
            // Two for the blank line between usages.
            $share = intdiv($remaining, count($usages) - $index) - mb_strlen($header) - 2;
            $excerpt = rtrim($header.self::around($usage['snippet'], $translationKey->key, $share, $usage['path'] === '' ? $share : self::MAX_LINE_LENGTH));
            $remaining -= mb_strlen($excerpt) + 2;
            $excerpts[] = $excerpt;
        }

        return implode("\n\n", $note === '' ? $excerpts : [...$excerpts, $note]);
    }

    /**
     * As a marked block that the code itself cannot close.
     */
    public static function block(string $excerpt): string
    {
        $code = (string) preg_replace('/<(?=\s*\/?\s*code_context\b)/i', '&lt;', $excerpt);

        return "<code_context>\n{$code}\n</code_context>";
    }

    /**
     * Imports store a JSON list, key uploads "path:line" (or "line 3" without a path) above each
     * snippet, and people or agents any text.
     *
     * @return list<array{path: string, snippet: string}>
     */
    private static function usages(string $context): array
    {
        if ($context === '') {
            return [];
        }

        $items = json_decode($context, true);

        if (is_array($items) && array_is_list($items)) {
            $usages = [];

            foreach ($items as $item) {
                $path = is_array($item) && is_string($item['filePath'] ?? null) ? trim($item['filePath']) : '';
                $snippet = is_array($item) ? ($item['snippet'] ?? '') : $item;
                $snippet = is_string($snippet) ? $snippet : '';

                if ($path !== '' || trim($snippet) !== '') {
                    $usages[] = ['path' => $path, 'snippet' => $snippet];
                }
            }

            return $usages;
        }

        $context = (string) preg_replace('/(^|\n\n)line \d+(?:\n|$)/', '$1', str_replace("\r\n", "\n", $context));
        $parts = preg_split('/(?:^|\n\n)(\S[^\n]*\.\w+):\d+(?=\n|$)/', $context, flags: PREG_SPLIT_DELIM_CAPTURE) ?: [$context];
        $usages = trim($parts[0]) === '' ? [] : [['path' => '', 'snippet' => $parts[0]]];

        for ($index = 1; $index < count($parts); $index += 2) {
            $usages[] = ['path' => $parts[$index], 'snippet' => ltrim($parts[$index + 1], "\n")];
        }

        return $usages;
    }

    /**
     * As many whole lines as fit around the line that names the key. Longer lines are cut, in a
     * note only when they would not fit.
     */
    private static function around(string $snippet, string $key, int $maxLength, int $maxLineLength): string
    {
        $lines = explode("\n", str_replace("\r\n", "\n", $snippet));
        [$center, $name] = self::lineOf($lines, $key);
        $lines = array_map(static fn (string $line): string => mb_strlen($line) > $maxLineLength ? self::cutLine($line, $name, $maxLineLength) : $line, $lines);
        $first = $last = $center;
        $length = mb_strlen($lines[$center]);

        do {
            $hasGrown = false;

            foreach ([$first - 1, $last + 1] as $next) {
                if (isset($lines[$next]) && $length + mb_strlen($lines[$next]) + 1 <= $maxLength) {
                    $length += mb_strlen($lines[$next]) + 1;
                    [$first, $last] = [min($first, $next), max($last, $next)];
                    $hasGrown = true;
                }
            }
        } while ($hasGrown);

        return trim(implode("\n", array_slice($lines, $first, $last - $first + 1)), "\n");
    }

    /**
     * The line closest to the middle that names the key, or else its last part, which is all that
     * code with namespaces shows. With the name it was found by.
     *
     * @param  non-empty-list<string>  $lines
     * @return array{int, string}
     */
    private static function lineOf(array $lines, string $key): array
    {
        $middle = intdiv(count($lines), 2);

        foreach (array_unique([$key, Str::afterLast($key, '.')]) as $name) {
            $matches = $name === '' ? [] : array_keys(array_filter($lines, static fn (string $line): bool => str_contains($line, $name)));

            if ($matches !== []) {
                usort($matches, static fn (int $a, int $b): int => abs($a - $middle) <=> abs($b - $middle));

                return [$matches[0], $name];
            }
        }

        return [0, $key];
    }

    private static function cutLine(string $line, string $name, int $maxLength): string
    {
        $position = mb_strpos($line, $name);
        $start = $position === false ? 0 : max(0, $position - intdiv($maxLength, 2));

        return mb_substr($line, $start, $maxLength);
    }
}
