<?php

namespace App\Modules\Translations\Services;

use App\Models\Project;
use App\Modules\Projects\Services\LanguageTokenService;
use App\Modules\Translations\Models\TranslationGlossaryEntry;
use Illuminate\Support\Collection;
use Normalizer;

/**
 * Brings people's glossary decisions into translation prompts, ahead of generated answers.
 *
 * Generated terms are base forms the term extraction found. A person may write any phrase in
 * any language, so entries are also looked up literally in the text.
 */
class UserGlossary
{
    /** Bounds the prompt of a long text. */
    private const MAX_SENSES_PER_TEXT = 50;

    public const UNSPACED_SCRIPTS = '[\p{Han}\p{Hiragana}\p{Katakana}\x{30FC}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}]';

    public function __construct(
        private LanguageTokenService $languageTokenService,
        private LocalTermExtractor $localTermExtractor,
        private RustTermExtractor $rustTermExtractor,
    ) {}

    public static function normalize(string $term): string
    {
        return mb_strtolower(self::clean($term));
    }

    /**
     * Whether the text has the term as words of its own. Both are normalized.
     */
    public static function mentions(string $text, string $term): bool
    {
        return preg_match('/(?<![\p{L}\p{N}])'.preg_quote($term, '/').'(?![\p{L}\p{N}])/iu', $text) === 1;
    }

    /**
     * Entries of every target language: their terms are extracted together with the project's
     * texts, whose cache is shared by all target languages of a source language.
     *
     * @return Collection<int, TranslationGlossaryEntry>
     */
    public function entries(Project $project, string $sourceLanguage): Collection
    {
        return TranslationGlossaryEntry::query()
            ->where('project_id', $project->id)
            ->where('source_language', $this->languageTokenService->normalizeTokenOrLanguage($sourceLanguage))
            ->orderBy('id')
            ->get()
            ->toBase();
    }

    /**
     * @param  Collection<int, TranslationGlossaryEntry>  $entries
     * @return Collection<int, TranslationGlossaryEntry> under the same keys
     */
    public function forTarget(Collection $entries, string $targetLanguage): Collection
    {
        $target = $this->languageTokenService->normalizeTokenOrLanguage($targetLanguage);

        return $entries->filter(static fn (TranslationGlossaryEntry $entry): bool => $entry->target_language === $target);
    }

    /**
     * The extracted terms these entries settle, so that no generated answer is used or bought for them.
     *
     * @param  Collection<int, TranslationGlossaryEntry>  $entries
     * @param  array<int, list<string>>  $termsByEntry  extracted terms under the keys of the entries
     * @param  array<string, string>  $aliases
     * @return array<array-key, true>
     */
    public function settledTerms(Collection $entries, array $termsByEntry, array $aliases = []): array
    {
        $settled = [];

        foreach ($entries as $index => $entry) {
            $term = self::normalize($entry->term);
            $settled[$term] = true;
            if (isset($aliases[$term])) {
                $settled[$aliases[$term]] = true;
            }

            // "Credit note" says nothing about "credit".
            if (count($termsByEntry[$index]) === 1 && $this->wordCount($term) === 1) {
                $settled[$termsByEntry[$index][0]] = true;
            }
        }

        return $settled;
    }

    /**
     * The entries with a wording whose term the text uses, longest term first.
     *
     * @param  Collection<int, TranslationGlossaryEntry>  $entries
     * @param  array<int, list<string>>  $termsByEntry
     * @param  list<string>  $textTerms
     * @param  array<string, string>  $aliases  other forms of extracted terms
     * @return Collection<int, TranslationGlossaryEntry> under the same keys
     */
    public function matching(Collection $entries, array $termsByEntry, string $text, array $textTerms, string $sourceLanguage, array $aliases): Collection
    {
        $text = self::clean($this->localTermExtractor->visibleText($text));
        $language = $this->languageTokenService->bcp47Tag($sourceLanguage);
        $baseText = $this->baseText($text, $language, $aliases);
        $senses = 0;

        return $entries
            ->filter(fn (TranslationGlossaryEntry $entry, int $index): bool => $entry->senses !== null
                && $this->keepsFunctionWordAcronyms($entry->term, $text, $language)
                && ($this->isWritten($entry->term, $termsByEntry[$index], $text, $language)
                    || $this->isInflected($entry->term, $termsByEntry[$index], $textTerms, $baseText, $language, $aliases)))
            ->sortByDesc(static fn (TranslationGlossaryEntry $entry): int => mb_strlen($entry->term))
            ->filter(static function (TranslationGlossaryEntry $entry) use (&$senses): bool {
                $senses += count($entry->senses ?? []);

                return $senses <= self::MAX_SENSES_PER_TEXT;
            });
    }

    /**
     * @param  list<string>  $terms
     */
    private function isWritten(string $term, array $terms, string $text, string $language): bool
    {
        $term = self::clean($term);

        // Only in capitals, because "gas" is no plural of "GA".
        return $this->contains($text, $term, $this->isAcronym($term) ? "(?:'?s)?" : '')
            || (! $this->needsItsCase($term, $terms, $language) && $this->contains(mb_strtolower($text), mb_strtolower($term)));
    }

    /**
     * Whether the text uses another form of the term. The words of a phrase must follow each
     * other: "a note to your credit card" is no "credit note".
     *
     * @param  list<string>  $terms
     * @param  list<string>  $textTerms
     * @param  array<string, string>  $aliases
     */
    private function isInflected(string $term, array $terms, array $textTerms, string $baseText, string $language, array $aliases): bool
    {
        $words = $this->wordCount($term);
        $normalized = self::normalize($term);

        // Scripts without spaces do not inflect such terms, and the extraction may keep only a part of one.
        if ($this->needsItsCase(self::clean($term), $terms, $language) || preg_match('/'.self::UNSPACED_SCRIPTS.'/u', $term) === 1) {
            return false;
        }

        if ($words === 1) {
            return in_array($normalized, $textTerms, true) || (count($terms) === 1 && in_array($terms[0], $textTerms, true));
        }

        return $this->contains($baseText, $this->baseText($normalized, $language, $aliases));
    }

    /**
     * "IT", "US" and "May" are function words in lower case, which the extraction leaves out.
     * It can keep the capitalized form, so the lower case is looked up as well. Where function
     * words are unknown, any acronym could be one, such as "PO" in Polish.
     *
     * @param  list<string>  $terms
     */
    private function needsItsCase(string $term, array $terms, string $language): bool
    {
        $lower = mb_strtolower($term);

        if ($lower === $term || $this->wordCount($term) !== 1) {
            return false;
        }

        return $terms === []
            || $this->localTermExtractor->extract($lower, $language) === []
            || ($this->isAcronym($term)
                && ! $this->localTermExtractor->knowsFunctionWords($language)
                && ! $this->rustTermExtractor->enabled($language));
    }

    /**
     * "Does it support PDF?" is not about "IT support". A phrase written in capitals throughout
     * says nothing about its single words.
     */
    private function keepsFunctionWordAcronyms(string $term, string $text, string $language): bool
    {
        if (preg_match('/\p{Ll}/u', $term) !== 1) {
            return true;
        }

        preg_match_all('/[\p{L}\p{M}\p{N}]+/u', self::clean($term), $words);

        foreach ($words[0] as $word) {
            if ($this->isAcronym($word) && $this->localTermExtractor->extract(mb_strtolower($word), $language) === [] && ! $this->contains($text, $word)) {
                return false;
            }
        }

        return true;
    }

    private function isAcronym(string $term): bool
    {
        return preg_match('/\p{Lu}.*\p{Lu}/u', $term) === 1 && preg_match('/\p{Ll}/u', $term) !== 1;
    }

    private function contains(string $text, string $term, string $ending = ''): bool
    {
        $pattern = preg_quote($term, '/');

        if (preg_match('/'.self::UNSPACED_SCRIPTS.'/u', $term) !== 1) {
            // "API" is a word of its own in "APIを使用".
            $wordCharacter = '(?!'.self::UNSPACED_SCRIPTS.')[\p{L}\p{M}\p{N}]';
            $pattern = "(?<!{$wordCharacter}){$pattern}{$ending}(?!{$wordCharacter})";
        }

        return preg_match('/'.$pattern.'/u', $text) === 1;
    }

    /**
     * The text with each word in its base form, as far as the word's language has rules.
     *
     * @param  array<string, string>  $aliases
     */
    private function baseText(string $text, string $language, array $aliases): string
    {
        return (string) preg_replace_callback(
            "/[\p{L}\p{M}\p{N}]+(?:'[\p{L}\p{M}\p{N}]+)*/u",
            function (array $match) use ($language, $aliases): string {
                $word = $match[0];
                $base = $this->localTermExtractor->extract($word, $language);

                return $aliases[$word] ?? (count($base) === 1 ? $aliases[$base[0]] ?? $base[0] : $word);
            },
            mb_strtolower($text),
        );
    }

    private static function clean(string $term): string
    {
        $term = Normalizer::normalize($term) ?: $term;

        return str_replace('’', "'", trim(preg_replace('/\s+/u', ' ', $term) ?? $term));
    }

    private function wordCount(string $term): int
    {
        return (int) preg_match_all('/[\p{L}\p{M}\p{N}]+/u', $term);
    }
}
