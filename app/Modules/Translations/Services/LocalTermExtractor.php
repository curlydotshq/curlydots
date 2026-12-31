<?php

namespace App\Modules\Translations\Services;

use IntlBreakIterator;
use Normalizer;

/**
 * Finds the meaningful words of texts inside PHP, without requests or AI.
 *
 * Plurals are only reduced where the rule is safe: a missed match costs one example, while a
 * wrong one shows the model another term's translation. Languages without rules keep their words.
 */
class LocalTermExtractor
{
    /** Part of the cache key. Bump it whenever the same text could give different terms. */
    public const VERSION = 1;

    private const ICU_MESSAGE = '/\{\s*[\w.]++\s*,\s*(?:plural|selectordinal|select)\s*,((?:[^{}]++|(\{(?:[^{}]++|(?2))*+\}))*+)\}/u';

    private const ICU_BRANCH = '/(?:=\d++|[\w-]++)\s*+(\{((?:[^{}]++|(?1))*+)\})/u';

    private const MAX_MESSAGE_DEPTH = 5;

    private const UNSPACED_SCRIPTS = '\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}';

    /**
     * Order matters: addresses contain ":name" and "@" sequences that later patterns would split.
     * Names are limited to ASCII, because Chinese or Thai text can follow them without a space.
     * The scheme length is limited, because long dotted texts would otherwise take quadratic time.
     */
    private const PLACEHOLDERS = [
        '/<%[^<>]*?%>/u',
        '/<\/?[A-Za-z][^<>]*+>/u',
        '/(?<![A-Za-z0-9])(?:[A-Za-z][A-Za-z0-9+.-]{0,30}+:\/\/|www\.)[^\s'.self::UNSPACED_SCRIPTS.']++/u',
        '/(?<![\p{Latin}0-9._%+-])[\p{Latin}0-9._%+-]++@[\p{Latin}0-9-]++(?:\.[\p{Latin}0-9-]++)++/u',
        '/\{\{[^{}]*+\}\}/u',
        '/[$%#]?\{[^{}]*+\}/u',
        '/\$t\([^()]*+\)/u',
        '/\$[A-Za-z_][A-Za-z0-9_]*+(?!\p{Latin})/u',
        '/@(?:\.[a-z]++)?:(?:\([^()]*+\)|[A-Za-z0-9_.]++)/u',
        '/%\(\w++\)[a-z]/iu',
        '/%[A-Za-z_][\w.]*+%/u',
        '/%(?:\d++\$)?[-+0]?\d*+(?:\.\d++)?l{0,2}[sdiufxc@](?![\p{Latin}\p{N}])/iu',
        '/(?:(?<![\p{L}\p{N}:])|(?<=['.self::UNSPACED_SCRIPTS.'])):[A-Za-z_][A-Za-z0-9_]*+(?!\p{Latin})/u',
    ];

    /** English words that end like a plural but are not one, or whose singular means something else. */
    private const ENGLISH_INVARIANTS = [
        'alias', 'always', 'atlas', 'axes', 'bases', 'besides', 'bias', 'canvas', 'chaos', 'christmas', 'cors', 'corps',
        'customs', 'goods', 'headquarters', 'https', 'kubernetes', 'leaves', 'lens', 'lives', 'means', 'news', 'odds',
        'overseas', 'perhaps', 'physics', 'premises', 'proceeds', 'pros', 'saas', 'series', 'sometimes', 'species', 'ties',
    ];

    private const FRENCH_INVARIANTS = [
        'alias', 'atlas', 'bras', 'canvas', 'divers', 'fils', 'gens', 'https', 'mars', 'mets', 'moins', 'news', 'pays',
        'poids', 'repas', 'repos', 'saas', 'sens', 'tiers', 'univers',
    ];

    /** Spanish and Portuguese. */
    private const IBERIAN_INVARIANTS = [
        'alias', 'apenas', 'atlas', 'canvas', 'costas', 'férias', 'gracias', 'jueves', 'lunes', 'martes', 'simples',
        'viernes',
    ];

    private const ENGLISH_IRREGULARS = [
        'analyses' => 'analysis', 'apis' => 'api', 'appendices' => 'appendix', 'children' => 'child', 'crises' => 'crisis',
        'criteria' => 'criterion', 'diagnoses' => 'diagnosis', 'emojis' => 'emoji', 'feet' => 'foot', 'gurus' => 'guru',
        'halves' => 'half', 'hypotheses' => 'hypothesis', 'ids' => 'id', 'indices' => 'index', 'kpis' => 'kpi',
        'knives' => 'knife', 'matrices' => 'matrix', 'men' => 'man', 'menus' => 'menu', 'mice' => 'mouse',
        'people' => 'person', 'quizzes' => 'quiz', 'shelves' => 'shelf', 'teeth' => 'tooth', 'vertices' => 'vertex',
        'wikis' => 'wiki', 'wolves' => 'wolf', 'women' => 'woman',
    ];

    /** Applied in order until one matches. */
    private const ENGLISH_PLURAL_RULES = [
        '/(?:ss|us|is)$/' => '$0',
        '/(brownie|calorie|cookie|genie|hoodie|movie|rookie|selfie|smoothie|zombie)s$/' => '$1',
        '/(?<=\w\w)ies$/' => 'y',
        '/(cache|headache|cliche|niche)s$/' => '$1',
        '/(ss|sh|ch|x|zz)es$/' => '$1',
        '/(alias|atlas|bias|bonus|bus|campus|canvas|census|corpus|focus|gas|lens|radius|status|virus)es$/' => '$1',
        '/(ech|her|potat|tomat|vet)oes$/' => '$1o',
        '/s$/' => '',
    ];

    /** @var array<string, array<string, int>>|null */
    private ?array $stopwords = null;

    /**
     * Without a word list, terms of the language include words such as "the".
     */
    public function knowsFunctionWords(string $languageTag): bool
    {
        return isset($this->stopwords()[mb_strtolower(explode('-', $languageTag)[0])]);
    }

    /**
     * @return list<string> Unique lowercase terms, sorted.
     */
    public function extract(string $text, string $languageTag): array
    {
        $language = mb_strtolower(explode('-', $languageTag)[0]);
        $stopwords = $this->stopwords()[$language] ?? [];
        // Decoded first, so escaped markup is recognised as markup.
        $text = $this->withoutPlaceholders(html_entity_decode(mb_scrub($text), ENT_QUOTES | ENT_HTML5));

        if ($language === 'de') {
            // "Benutzer:innen" is "Benutzer", otherwise all such words would share the term "innen".
            $text = preg_replace('/(?<=\p{L})[:*_]in(?:nen)?(?!\p{L})/u', '', $text) ?? $text;
        }

        $text = str_replace('’', "'", Normalizer::normalize($text) ?: $text);

        preg_match_all("/[\p{L}\p{N}][\p{L}\p{M}\p{N}]*+(?:'[\p{L}\p{N}][\p{L}\p{M}\p{N}]*+)*+/u", $text, $matches);

        $terms = [];
        foreach ($matches[0] as $token) {
            foreach ($this->splitUnspacedScripts($token, $language) as $word) {
                $lower = $this->withoutApostropheParts(mb_strtolower($word), $language);
                if (isset($stopwords[$lower])) {
                    continue;
                }

                $term = match (1) {
                    // "macOS" is a name, "SKUs" is the plural of an acronym.
                    preg_match('/\p{Ll}\p{Lu}+S$/u', $word) => $lower,
                    preg_match('/^\p{Lu}{2,}s$/u', $word) => mb_substr($lower, 0, -1),
                    default => $this->baseForm($lower, $language),
                };

                if (! isset($stopwords[$term]) && mb_strlen($term) > 1 && preg_match('/\p{L}/u', $term) === 1) {
                    $terms[$term] = $term;
                }
            }
        }

        sort($terms, SORT_STRING);

        return $terms;
    }

    /** Keep a boundary so a phrase cannot span markup, a variable or separate ICU branches. */
    public function phraseText(string $text): string
    {
        return mb_strtolower($this->visibleText($text));
    }

    /** The same in the case it was written in. */
    public function visibleText(string $text): string
    {
        $text = $this->withoutPlaceholders(html_entity_decode(mb_scrub($text), ENT_QUOTES | ENT_HTML5), 0, ' | ');

        return Normalizer::normalize($text) ?: $text;
    }

    private function withoutPlaceholders(string $text, int $messageDepth = 0, string $boundary = ' '): string
    {
        // Real messages are never nested this deeply, and unlimited recursion could exhaust the stack.
        if ($messageDepth >= self::MAX_MESSAGE_DEPTH) {
            return $boundary;
        }

        // The branches of a plural message are translatable text, everything around them is syntax.
        $text = preg_replace_callback(self::ICU_MESSAGE, function (array $message) use ($messageDepth, $boundary): string {
            preg_match_all(self::ICU_BRANCH, $message[1], $branches);

            return $boundary.implode($boundary, array_map(
                fn (string $branch): string => $this->withoutPlaceholders($branch, $messageDepth + 1, $boundary),
                $branches[2],
            )).$boundary;
        }, $text) ?? $text;

        return preg_replace(self::PLACEHOLDERS, $boundary, $text) ?? $text;
    }

    /**
     * Chinese, Japanese, Thai and similar scripts put no spaces between words.
     *
     * @return list<string>
     */
    private function splitUnspacedScripts(string $token, string $language): array
    {
        if (preg_match('/['.self::UNSPACED_SCRIPTS.']/u', $token) !== 1) {
            return [$token];
        }

        $iterator = IntlBreakIterator::createWordInstance($language);
        if ($iterator === null) {
            return [$token];
        }

        $iterator->setText($token);
        $words = [];
        foreach ($iterator->getPartsIterator() as $word) {
            // Words written only in Hiragana are almost always particles and verb endings.
            if (is_string($word) && preg_match('/^\p{Hiragana}+$/u', $word) !== 1) {
                $words[] = $word;
            }
        }

        return $words;
    }

    private function withoutApostropheParts(string $word, string $language): string
    {
        if (! str_contains($word, "'")) {
            return $word;
        }

        return match ($language) {
            // "user's" is "user", "you're" is "you" and "don't" is no term at all.
            'en' => (string) preg_replace(["/^\w+n't$/u", "/'(?:s|re|ve|ll|d|m)$/u"], '', $word),
            'fr' => (string) preg_replace("/^(?:[cdjlmnst]|qu|jusqu|lorsqu|puisqu)'/u", '', $word),
            'it' => (string) preg_replace("/^(?:[cdlmstv]|un|all|dall|dell|nell|sull|quest|quell)'/u", '', $word),
            default => $word,
        };
    }

    private function baseForm(string $word, string $language): string
    {
        return match ($language) {
            'en' => $this->englishSingular($word),
            // Only endings that are plural for certain. "Projekte" stays, because "-e" also ends singulars.
            'de' => (string) preg_replace('/(?<=\p{L}{2})(ung|heit|keit|schaft|tion|tät|ling)en?$/u', '$1', $word),
            'fr' => $this->frenchSingular($word),
            'es' => $this->iberianSingular($word, '/ciones$/u', 'ción'),
            'pt' => $this->iberianSingular($word, '/ções$/u', 'ção'),
            default => $word,
        };
    }

    private function englishSingular(string $word): string
    {
        if (isset(self::ENGLISH_IRREGULARS[$word])) {
            return self::ENGLISH_IRREGULARS[$word];
        }

        if (mb_strlen($word) < 4 || in_array($word, self::ENGLISH_INVARIANTS, true)) {
            return $word;
        }

        foreach (self::ENGLISH_PLURAL_RULES as $pattern => $replacement) {
            if (preg_match($pattern, $word) === 1) {
                return (string) preg_replace($pattern, $replacement, $word);
            }
        }

        return $word;
    }

    private function frenchSingular(string $word): string
    {
        if (mb_strlen($word) < 4 || preg_match('/(?:[siuè]s|cours|corps|temps|fonds)$/u', $word) === 1
            || in_array($word, self::FRENCH_INVARIANTS, true)) {
            return $word;
        }

        return (string) preg_replace(['/eaux$/u', '/s$/u'], ['eau', ''], $word);
    }

    private function iberianSingular(string $word, string $nounPlural, string $nounSingular): string
    {
        if (preg_match($nounPlural, $word) === 1) {
            return (string) preg_replace($nounPlural, $nounSingular, $word);
        }

        if (mb_strlen($word) < 5 || in_array($word, self::IBERIAN_INVARIANTS, true)) {
            return $word;
        }

        return (string) preg_replace('/(?<=[aeo])s$/u', '', $word);
    }

    /**
     * @return array<string, array<string, int>>
     */
    private function stopwords(): array
    {
        return $this->stopwords ??= array_map(
            static fn (string $words): array => array_flip(explode(' ', $words)),
            require __DIR__.'/../Resources/term-extraction/stopwords.php',
        );
    }
}
