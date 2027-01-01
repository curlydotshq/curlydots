<?php

namespace App\Modules\Translations\Services;

use App\Models\Project;
use App\Modules\Projects\Services\LanguageTokenService;
use App\Modules\Translations\Exceptions\QuillBusyException;
use Illuminate\Support\Facades\Cache;

/**
 * Finds the meaningful words of a project's texts in their base form, so "users" and "user" match.
 */
class TermExtractionService
{
    private const CACHE_DAYS = 30;

    public function __construct(
        private LanguageTokenService $languageTokenService,
        private LocalTermExtractor $localTermExtractor,
        private RustTermExtractor $rust,
        private QuillTermExtractor $quill,
    ) {}

    public function usesMultilingualFilter(string $language): bool
    {
        return $this->rust->enabled($language) && ! $this->leavesOutFunctionWords($language);
    }

    /**
     * @param  array<array-key, string>  $texts
     * @param  array<string, string>  $aliases
     * @return array<array-key, list<string>> Terms under the same keys as the given texts.
     */
    public function extractForProject(Project $project, array $texts, string $language, array &$aliases = []): array
    {
        $aliases = [];
        $known = $this->analyse($project, $texts, $language);

        if ($this->usesMultilingualFilter($language)) {
            $known = $this->rust->filter($project, $language, $known, $texts, $aliases) ?? $known;
        }

        return array_map(fn (string $text): array => $known[sha1($text)], $texts);
    }

    /**
     * Only Quill supplies generated glossary candidates, including for zero-shot languages.
     *
     * @param  array<array-key, string>  $texts
     * @param  array<string, string>  $aliases
     * @param  int  $waitSeconds  How long to wait for a Quill run of another process.
     * @return array<array-key, list<string>>|null Terms under the same keys as the given texts.
     *
     * @throws QuillBusyException
     */
    public function extractMeaningful(Project $project, array $texts, string $language, array &$aliases = [], bool &$more = false, int $waitSeconds = 0): ?array
    {
        return $this->quill->extract($project, $texts, $this->languageTokenService->bcp47Tag($language), $aliases, more: $more, waitSeconds: $waitSeconds);
    }

    /**
     * Reuse glossary phrases without launching inference for individual translation requests.
     *
     * @param  array<array-key, string>  $texts
     * @param  array<string, string>  $aliases
     * @return array<array-key, list<string>>
     */
    public function cachedGlossaryTerms(Project $project, array $texts, string $language, array &$aliases): array
    {
        return $this->quill->extract($project, $texts, $this->languageTokenService->bcp47Tag($language), $aliases, cacheOnly: true) ?? [];
    }

    /**
     * Without a word list, terms of the language include words such as "the".
     */
    private function leavesOutFunctionWords(string $language): bool
    {
        return $this->localTermExtractor->knowsFunctionWords($this->languageTokenService->bcp47Tag($language));
    }

    /**
     * @param  array<array-key, string>  $texts
     * @return array<string, list<string>> Terms by text hash.
     */
    private function analyse(Project $project, array $texts, string $language): array
    {
        $cacheKey = sprintf('translation-terms:local%d-icu%s:%d:%s', LocalTermExtractor::VERSION, INTL_ICU_VERSION, $project->id, sha1($language));
        /** @var array<string, list<string>> $cached */
        $cached = Cache::get($cacheKey, []);

        $hashes = array_map(static fn (string $text): string => sha1($text), $texts);
        $known = array_intersect_key($cached, array_flip($hashes));
        $missing = array_diff_key(array_combine($hashes, $texts), $known);

        if ($missing !== []) {
            $languageTag = $this->languageTokenService->bcp47Tag($language);
            $known += array_map(fn (string $text): array => $this->localTermExtractor->extract($text, $languageTag), $missing);
            Cache::put($cacheKey, $known, now()->addDays(self::CACHE_DAYS));
        }

        return $known;
    }

    /**
     * @return list<string>
     */
    public function words(string $text): array
    {
        preg_match_all('/[\p{L}\p{M}\p{N}]+/u', mb_strtolower($text), $matches);

        return $matches[0];
    }
}
