<?php

namespace App\Modules\Benchmarks\Services;

/**
 * Compares placeholder and markup tokens between source and candidate as full
 * multisets, so both dropped and newly introduced tokens are reported.
 * Markup is compared structurally only (tag name and open/close/self-closing);
 * attributes are ignored because translatable attributes such as title legitimately change.
 * Plain numbers are intentionally ignored because locale formatting legitimately changes them.
 */
class PlaceholderIntegrityChecker
{
    private const PATTERNS = [
        '/\{\{\s*[A-Za-z_][\w.]*\s*\}\}/u',
        '/\$\{\s*[A-Za-z_][\w.]*\s*\}/u',
        '/(?<![{$])\{\s*[A-Za-z_][\w.]*\s*\}(?!\})/u',
        '/\{\d+\}/u',
        '/%(?:\d+\$)?[sdfu@]/u',
        '/(?<![\w:\/]):[A-Za-z_][A-Za-z0-9_]*(?![\w:\/])/u',
        '/<\/?[A-Za-z][\w-]*(?:\s[^<>]*)?\/?>/u',
    ];

    /**
     * @return list<string>
     */
    public function extract(string $text): array
    {
        $tokens = [];

        foreach (self::PATTERNS as $pattern) {
            if (preg_match_all($pattern, $text, $matches) > 0) {
                foreach ($matches[0] as $match) {
                    $tokens[] = $this->normalize($match);
                }
            }
        }

        sort($tokens);

        return $tokens;
    }

    /**
     * @return list<array{category: string, severity: string, span: string, explanation: string, source: string}>
     */
    public function check(string $sourceText, string $candidate): array
    {
        $isLaravelRange = $this->isLaravelRangePlural($sourceText);
        $sourceExtractInput = $isLaravelRange ? $this->stripLaravelRangeSelectors($sourceText) : $sourceText;
        $candidateExtractInput = $isLaravelRange ? $this->stripLaravelRangeSelectors($candidate) : $candidate;

        $sourceTokens = $this->extract($sourceExtractInput);
        $candidateTokens = $this->extract($candidateExtractInput);

        if ($isLaravelRange || $this->isPluralizedMessage($sourceText, $candidate)) {
            $sourceCounts = array_fill_keys(array_values(array_unique($sourceTokens)), 1);
            $candidateCounts = array_fill_keys(array_values(array_unique($candidateTokens)), 1);
        } else {
            $sourceCounts = array_count_values($sourceTokens);
            $candidateCounts = array_count_values($candidateTokens);
        }

        $missing = [];
        $unexpected = [];

        foreach ($sourceCounts as $token => $count) {
            $difference = $count - ($candidateCounts[$token] ?? 0);
            if ($difference > 0) {
                $missing[] = $difference > 1 ? "{$token} ×{$difference}" : (string) $token;
            }
        }

        foreach ($candidateCounts as $token => $count) {
            $difference = $count - ($sourceCounts[$token] ?? 0);
            if ($difference > 0) {
                $unexpected[] = $difference > 1 ? "{$token} ×{$difference}" : (string) $token;
            }
        }

        if ($missing === [] && $unexpected === []) {
            return [];
        }

        $parts = [];
        if ($missing !== []) {
            $parts[] = 'missing or altered: '.implode(', ', $missing);
        }
        if ($unexpected !== []) {
            $parts[] = 'unexpected: '.implode(', ', $unexpected);
        }

        return [[
            'category' => 'placeholder_or_markup',
            'severity' => 'major',
            'span' => implode(' ', $unexpected),
            'explanation' => 'Deterministic placeholder check: '.implode('; ', $parts).'.',
            'source' => 'deterministic',
        ]];
    }

    private function isLaravelRangePlural(string $text): bool
    {
        return str_contains($text, '|')
            && preg_match('/(?:^|\|)\s*(?:\{\d+\}|\[(?:\*|-?\d+)\s*,\s*(?:\*|-?\d+)\])/u', $text) === 1;
    }

    private function stripLaravelRangeSelectors(string $text): string
    {
        return (string) preg_replace('/(^|\|)\s*(?:\{\d+\}|\[(?:\*|-?\d+)\s*,\s*(?:\*|-?\d+)\])/u', '$1', $text);
    }

    private function isPluralizedMessage(string $sourceText, string $candidate): bool
    {
        // ICU MessageFormat plural / selectordinal blocks legitimately change branch counts across locales.
        if (preg_match('/\{\s*[A-Za-z_][\w.]*\s*,\s*(?:plural|selectordinal)\s*,/u', $sourceText) === 1) {
            return true;
        }

        // Positional pipe plurals (Laravel / Vue I18n) when both source and candidate use pipe branches.
        return str_contains($sourceText, '|') && str_contains($candidate, '|');
    }

    private function normalize(string $token): string
    {
        if (str_starts_with($token, '<')) {
            preg_match('/^<(\/?)([A-Za-z][\w-]*)[^>]*?(\/?)>$/u', $token, $parts);

            return '<'.($parts[1] ?? '').mb_strtolower($parts[2] ?? '').($parts[3] ?? '').'>';
        }

        return (string) preg_replace('/\s+/u', '', $token);
    }
}
