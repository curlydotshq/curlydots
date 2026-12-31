<?php

namespace App\Modules\Translations\Services;

use App\Modules\AiUsage\Contracts\AiSecretDetector;
use App\Modules\Projects\Services\LanguageTokenService;

/** Derive preferences from current, aligned human translations. Never persist guesses as decisions. */
final class HumanTerminology
{
    public function __construct(
        private LocalTermExtractor $local,
        private LanguageTokenService $languages,
        private AiSecretDetector $secrets,
    ) {}

    /**
     * @param  array<string, list<array{string, string}>>  $evidence
     * @return list<array{term: string, translation: string, meaning: string}>
     */
    public function preferences(array $evidence, string $targetLanguage): array
    {
        $language = $this->languages->bcp47Tag($targetLanguage);
        $result = [];
        foreach ($evidence as $term => $pairs) {
            if (count($pairs) < 2 || mb_strlen($term) < 3 || mb_strlen($term) > 40) {
                continue;
            }

            $wording = $this->consensus($term, $pairs, $language);
            if ($wording !== null && ! $this->secrets->containsSecret($wording)) {
                $result[] = ['term' => $term, 'translation' => $wording, 'meaning' => 'Same usage as the human translations'];
            }
        }

        return $result;
    }

    /**
     * @param  list<array{string, string}>  $pairs
     */
    private function consensus(string $term, array $pairs, string $language): ?string
    {
        $label = null;
        $different = [];
        $targets = [];
        foreach ($pairs as [$source, $target]) {
            $source = RustTermExtractor::label($source);
            $target = trim($target);
            if ($target === '' || strlen($target) > 512) {
                return null;
            }
            if ($source === $term) {
                if (mb_strlen($target) > 60 || ! preg_match("/^[\\p{L}\\p{M}]+(?:[ '’-][\\p{L}\\p{M}]+){0,3}$/uD", $target)
                    || ($label !== null && mb_strtolower($label) !== mb_strtolower($target))) {
                    return null;
                }
                $label = $target;
            }
            $different[$source] = true;
            $targets[] = $target;
        }

        if (count($different) < 2) {
            return null;
        }

        if ($label !== null) {
            // A standalone label supplies the alignment. Other translations must corroborate it.
            foreach ($targets as $target) {
                if (preg_match('/(?<![\p{L}\p{M}])'.preg_quote($label, '/').'(?![\p{L}\p{M}])/iu', $target) !== 1) {
                    return null;
                }
            }

            return $label;
        }

        // Without a label require three separate short contexts, a unique shared target
        // word, and just one shared source word. Prefer examples alone when uncertain.
        if (count($different) < 3 || ! $this->local->knowsFunctionWords($language)) {
            return null;
        }

        $commonSource = $commonTarget = null;
        foreach ($pairs as [$source, $target]) {
            if (mb_strlen($source) > 80 || mb_strlen($target) > 80) {
                return null;
            }
            preg_match_all('/[\p{L}\p{M}]+/u', mb_strtolower($source), $words);
            $commonSource = array_intersect($commonSource ?? $words[0], $words[0]);
            preg_match_all('/[\p{L}\p{M}]+/u', $target, $matches);
            $eligible = array_flip($this->local->extract($target, $language));
            $words = [];
            foreach ($matches[0] as $word) {
                if (mb_strlen($word) >= 5 && mb_strlen($word) <= 60 && isset($eligible[mb_strtolower($word)])) {
                    $words[mb_strtolower($word)] = $word;
                }
            }
            $commonTarget = array_intersect_key($commonTarget ?? $words, $words);
            if ($commonTarget === []) {
                return null;
            }
        }

        return array_values(array_unique($commonSource)) === [$term] && count($commonTarget) === 1
            ? array_values($commonTarget)[0] : null;
    }
}
