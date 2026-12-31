<?php

namespace App\Modules\Translations\Services;

use App\Models\Project;
use App\Modules\Projects\Services\LanguageCatalogService;
use App\Modules\Projects\Services\LanguageTokenService;
use Illuminate\Support\Facades\Cache;
use JsonException;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

/**
 * Optional second pass over ICU tokens for languages without local rules.
 * Run once per project vocabulary, so related words in separate chunks agree.
 */
final class RustTermExtractor
{
    private const VERSION = 7;

    private const MAX_WORDS = 100_000;

    private const MAX_BYTES = 4_194_304;

    public function __construct(private LanguageTokenService $languages, private LanguageCatalogService $catalog, private LocalTermExtractor $local) {}

    public function enabled(string $language): bool
    {
        if (! config('lemmatization.rust_languages')) {
            return false;
        }

        $code = $this->code($language);
        $enabled = config('lemmatization.rust_languages');

        return (in_array('*', $enabled, true) || in_array($code, $enabled, true))
            && preg_match('/^[a-z]{2,3}$/D', $code) === 1
            && $this->catalog->findByTag($code) !== null;
    }

    private function code(string $language): string
    {
        return strtolower(explode('-', $this->languages->bcp47Tag($language))[0]);
    }

    /**
     * @param  array<array-key, string>  $texts
     * @param  array<string, list<string>>  $rows
     * @param  array<string, string>  $aliases  Observed forms mapped to their current representative.
     * @return array<string, list<string>>|null Null disables paid glossary generation.
     */
    public function filter(Project $project, string $language, array $rows, array $texts, array &$aliases = []): ?array
    {
        $aliases = [];
        $binary = base_path('nlp/target/release/curlydots-terms');
        if (! function_exists('proc_open') || ! is_executable($binary)) {
            return null;
        }

        $code = $this->code($language);
        $key = sprintf('rust-terms:v%d:%s:%d:%s', self::VERSION, INTL_ICU_VERSION, $project->id, sha1($language));
        $ids = array_keys($rows);
        sort($ids, SORT_STRING);
        $hash = hash('sha256', LocalTermExtractor::VERSION.implode('', $ids));
        $cached = Cache::get($key);
        if (($cached['hash'] ?? null) === $hash) {
            $aliases = $cached['aliases'];

            return $cached['rows'];
        }

        $vocabulary = [];
        foreach ($rows as $terms) {
            foreach ($terms as $term) {
                $vocabulary[$term] = true;
            }
            if (count($vocabulary) > self::MAX_WORDS) {
                return null;
            }
        }

        if ($vocabulary === []) {
            return $rows;
        }

        $words = array_keys($vocabulary);
        sort($words, SORT_STRING);
        $input = json_encode($words, JSON_UNESCAPED_UNICODE);
        if ($input === false || strlen($input) > self::MAX_BYTES) {
            return null;
        }

        // No shell, customer data in stdin only, no inherited application keys.
        $env = array_fill_keys(array_keys(getenv() + $_SERVER + $_ENV), false);
        $env['LANG'] = 'C';
        $process = new Process([$binary, $code], base_path(), $env, $input, 2);
        try {
            if ($process->run() !== 0) {
                return null;
            }
            $output = json_decode($process->getOutput(), true, 4, JSON_THROW_ON_ERROR);
        } catch (ExceptionInterface|JsonException) {
            return null;
        }

        if (! is_array($output) || ! array_is_list($output) || count($output) !== count($words)) {
            return null;
        }
        foreach ($output as $term) {
            if ($term !== null && (! is_string($term) || ! isset($vocabulary[$term]))) {
                return null;
            }
        }

        $mapping = array_combine($words, $output);
        foreach ($mapping as $form => $representative) {
            if ($representative !== null && $representative !== $form) {
                $aliases[$form] = $representative;
            }
        }

        foreach ($rows as $id => $terms) {
            $filtered = [];
            foreach ($terms as $term) {
                $word = $mapping[$term] ?? null;
                if ($word !== null) {
                    $filtered[$word] = $word;
                }
            }
            sort($filtered, SORT_STRING);
            $rows[$id] = $filtered;
        }

        $this->addLabelPairs($rows, $texts);
        Cache::put($key, ['hash' => $hash, 'rows' => $rows, 'aliases' => $aliases], now()->addDay());

        return $rows;
    }

    public static function label(string $text): string
    {
        $text = \Normalizer::normalize($text) ?: $text;

        return mb_strtolower(preg_replace('/[།་:：]++$/uD', '', trim($text)) ?? '');
    }

    /**
     * Only use two-word phrases that appear verbatim as standalone UI labels.
     * Never join across punctuation, a removed stopword or a placeholder.
     *
     * @param  array<string, list<string>>  $rows
     * @param  array<array-key, string>  $texts
     */
    private function addLabelPairs(array &$rows, array $texts): void
    {
        $labels = [];
        foreach ($texts as $text) {
            $terms = $rows[sha1($text)] ?? [];
            if (count($terms) === 2) {
                $label = self::label($text);
                $label = str_replace(['་', '-'], ' ', $label);
                if ($label === implode(' ', $terms) || $label === implode(' ', array_reverse($terms))) {
                    $labels[self::label($text)] = true;
                }
            }
        }

        if ($labels === []) {
            return;
        }

        foreach ($texts as $text) {
            $id = sha1($text);
            if (count($rows[$id] ?? []) < 2) {
                continue;
            }

            preg_match_all('/(?<![\p{L}\p{M}\p{N}])(?=([\p{L}\p{M}]++[ ་-][\p{L}\p{M}]++)(?![\p{L}\p{M}\p{N}]))/u', $this->local->phraseText($text), $matches);
            $present = array_flip($rows[$id]);
            $found = [];
            foreach ($matches[1] as $pair) {
                if (! isset($labels[$pair])) {
                    continue;
                }
                $parts = preg_split('/[ ་-]/u', $pair);
                if ($parts && isset($present[$parts[0]], $present[$parts[1]])) {
                    $found[$pair] = $pair;
                }
            }
            if ($found !== []) {
                $rows[$id] = array_values(array_unique([...$rows[$id], ...$found]));
            }
        }
    }
}
