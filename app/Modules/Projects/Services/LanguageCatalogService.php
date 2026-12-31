<?php

namespace App\Modules\Projects\Services;

use RuntimeException;

class LanguageCatalogService
{
    public function __construct(
        private LanguageTokenService $languageTokenService,
    ) {
    }

    /**
     * @var array{registry_file_date: string, common_tags: list<string>, entries: list<array{tag: string, name: string, is_common: bool, descriptions: list<string>, search_text: string}>, by_tag: array<string, array{tag: string, name: string, is_common: bool, descriptions: list<string>, search_text: string}>}|null
     */
    private ?array $catalog = null;
    /**
     * @var list<array{tag: string, name: string, is_common: bool, descriptions: list<string>, search_text: string}>|null
     */
    private ?array $selectableEntries = null;

    /**
     * @return list<array{tag: string, name: string, is_common: bool, descriptions: list<string>, search_text: string}>
     */
    public function entries(): array
    {
        return $this->catalog()['entries'];
    }

    /**
     * @return list<array{tag: string, name: string, is_common: bool, descriptions: list<string>, search_text: string}>
     */
    public function commonEntries(): array
    {
        return array_values(array_filter(
            $this->selectableEntries(),
            static fn (array $entry): bool => $entry['is_common'],
        ));
    }

    /**
     * @return list<array{tag: string, name: string, is_common: bool, descriptions: list<string>, search_text: string}>
     */
    public function searchEntries(string $query, int $limit = 200): array
    {
        $normalizedQuery = mb_strtolower(trim($query));
        if ($normalizedQuery === '') {
            return $this->commonEntries();
        }

        /** @var list<array{
         *   entry: array{tag: string, name: string, is_common: bool, descriptions: list<string>, search_text: string},
         *   tier: int,
         *   exact_tag: int,
         *   prefix_tag: int,
         *   prefix_name: int,
         *   contains_index: int
         * }> $ranked */
        $ranked = [];

        foreach ($this->selectableEntries() as $entry) {
            $tag = mb_strtolower($entry['tag']);
            $name = mb_strtolower($entry['name']);
            $searchText = mb_strtolower($entry['search_text']);

            if (! str_contains($searchText, $normalizedQuery)) {
                continue;
            }

            $exactTag = $tag === $normalizedQuery;
            $prefixTag = str_starts_with($tag, $normalizedQuery);
            $exactName = $name === $normalizedQuery;
            $prefixName = str_starts_with($name, $normalizedQuery);
            $exactOrPrefix = $exactTag || $prefixTag || $exactName || $prefixName;

            $ranked[] = [
                'entry' => $entry,
                'tier' => $entry['is_common']
                    ? ($exactOrPrefix ? 0 : 1)
                    : ($exactOrPrefix ? 2 : 3),
                'exact_tag' => $exactTag ? 0 : 1,
                'prefix_tag' => $prefixTag ? 0 : 1,
                'prefix_name' => $prefixName ? 0 : 1,
                'contains_index' => mb_strpos($searchText, $normalizedQuery) ?: 0,
            ];
        }

        usort($ranked, static function (array $left, array $right): int {
            if ($left['tier'] !== $right['tier']) {
                return $left['tier'] <=> $right['tier'];
            }

            if ($left['exact_tag'] !== $right['exact_tag']) {
                return $left['exact_tag'] <=> $right['exact_tag'];
            }

            if ($left['prefix_tag'] !== $right['prefix_tag']) {
                return $left['prefix_tag'] <=> $right['prefix_tag'];
            }

            if ($left['prefix_name'] !== $right['prefix_name']) {
                return $left['prefix_name'] <=> $right['prefix_name'];
            }

            if ($left['contains_index'] !== $right['contains_index']) {
                return $left['contains_index'] <=> $right['contains_index'];
            }

            $nameCompare = strcasecmp($left['entry']['name'], $right['entry']['name']);
            if ($nameCompare !== 0) {
                return $nameCompare;
            }

            return strcmp($left['entry']['tag'], $right['entry']['tag']);
        });

        $sanitizedLimit = max(1, min($limit, 500));

        return array_map(
            static fn (array $item): array => $item['entry'],
            array_slice($ranked, 0, $sanitizedLimit),
        );
    }

    /**
     * @return array{tag: string, name: string, is_common: bool, descriptions: list<string>, search_text: string}|null
     */
    public function findByTag(string $tag): ?array
    {
        $normalizedTag = $this->languageTokenService->normalizeLanguageTag($tag);

        return $this->catalog()['by_tag'][$normalizedTag] ?? null;
    }

    public function labelForTag(string $tag): string
    {
        $normalizedTag = $this->languageTokenService->normalizeLanguageTag($tag);
        $entry = $this->findByTag($normalizedTag);

        if ($entry !== null) {
            return $entry['name'];
        }

        return $this->languageTokenService->humanReadableTag($normalizedTag, $normalizedTag);
    }

    /**
     * @return array{registry_file_date: string, common_tags: list<string>, entries: list<array{tag: string, name: string, is_common: bool, descriptions: list<string>, search_text: string}>, by_tag: array<string, array{tag: string, name: string, is_common: bool, descriptions: list<string>, search_text: string}>}
     */
    private function catalog(): array
    {
        if ($this->catalog !== null) {
            return $this->catalog;
        }

        $path = app_path('Modules/Projects/Resources/languages/language-catalog.php');

        if (! is_file($path)) {
            throw new RuntimeException('Language catalog is missing. Run projects:refresh-language-catalog.');
        }

        $catalog = require $path;
        if (! is_array($catalog)) {
            throw new RuntimeException('Language catalog file is invalid.');
        }

        $registryFileDate = $catalog['registry_file_date'] ?? null;
        $entries = $catalog['entries'] ?? null;
        $commonTags = $catalog['common_tags'] ?? null;

        if (! is_string($registryFileDate) || ! is_array($entries) || ! is_array($commonTags)) {
            throw new RuntimeException('Language catalog is incomplete.');
        }

        $normalizedCommonTags = array_values(array_unique(array_map(
            fn (string $tag): string => $this->languageTokenService->normalizeLanguageTag($tag),
            array_values(array_filter(
                $commonTags,
                static fn ($tag): bool => is_string($tag) && trim($tag) !== '',
            )),
        )));
        sort($normalizedCommonTags);
        $commonLookup = array_fill_keys($normalizedCommonTags, true);

        $byTag = [];
        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $tag = $entry['tag'] ?? null;

            if (! is_string($tag) || $tag === '') {
                continue;
            }

            $normalizedTag = $this->languageTokenService->normalizeLanguageTag($tag);
            $name = is_string($entry['name'] ?? null) ? $this->normalizeUtf8($entry['name']) : $normalizedTag;
            $descriptions = array_values(array_filter(
                array_map(
                    fn ($description): string => is_string($description) ? $this->normalizeUtf8($description) : '',
                    is_array($entry['descriptions'] ?? null) ? $entry['descriptions'] : [],
                ),
                static fn (string $description): bool => $description !== '',
            ));
            $searchText = is_string($entry['search_text'] ?? null)
                ? $this->normalizeUtf8($entry['search_text'])
                : mb_strtolower(trim($normalizedTag.' '.$name.' '.implode(' ', $descriptions)));

            $byTag[$normalizedTag] = [
                'tag' => $normalizedTag,
                'name' => $name,
                'is_common' => isset($commonLookup[$normalizedTag]),
                'descriptions' => $descriptions,
                'search_text' => $searchText,
            ];
        }

        foreach ($normalizedCommonTags as $commonTag) {
            if (isset($byTag[$commonTag])) {
                continue;
            }

            $entryName = $this->normalizeUtf8(
                $this->languageTokenService->humanReadableTag($commonTag, $commonTag)
            );

            $byTag[$commonTag] = [
                'tag' => $commonTag,
                'name' => $entryName,
                'is_common' => true,
                'descriptions' => [$entryName],
                'search_text' => mb_strtolower(trim($commonTag.' '.$entryName)),
            ];
        }

        $entriesList = array_values($byTag);
        usort($entriesList, static function (array $left, array $right): int {
            $leftTier = $left['is_common'] ? 0 : 1;
            $rightTier = $right['is_common'] ? 0 : 1;

            if ($leftTier !== $rightTier) {
                return $leftTier <=> $rightTier;
            }

            $nameCompare = strcasecmp($left['name'], $right['name']);
            if ($nameCompare !== 0) {
                return $nameCompare;
            }

            return strcmp($left['tag'], $right['tag']);
        });

        $this->catalog = [
            'registry_file_date' => $registryFileDate,
            'common_tags' => $normalizedCommonTags,
            'entries' => $entriesList,
            'by_tag' => $byTag,
        ];

        return $this->catalog;
    }

    /**
     * @return list<array{tag: string, name: string, is_common: bool, descriptions: list<string>, search_text: string}>
     */
    private function selectableEntries(): array
    {
        if ($this->selectableEntries !== null) {
            return $this->selectableEntries;
        }

        $this->selectableEntries = array_values(array_filter(
            $this->catalog()['entries'],
            fn (array $entry): bool => ! $this->isSignLanguageEntry($entry),
        ));

        return $this->selectableEntries;
    }

    /**
     * @param array{tag: string, name: string, is_common: bool, descriptions: list<string>, search_text: string} $entry
     */
    private function isSignLanguageEntry(array $entry): bool
    {
        $tag = mb_strtolower($entry['tag']);
        if (str_starts_with($tag, 'sgn-')) {
            return true;
        }

        if (str_contains($tag, '-sgnw')) {
            return true;
        }

        $descriptions = implode(' ', $entry['descriptions']);
        $text = mb_strtolower(trim($entry['name'].' '.$descriptions));
        if ($text === '') {
            return false;
        }

        return preg_match('/\bsign(?:\s+language(?:s)?|\s*writing)?\b/u', $text) === 1;
    }

    private function normalizeUtf8(string $value): string
    {
        if ($value === '') {
            return '';
        }

        if (mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        $detectedEncoding = mb_detect_encoding($value, ['UTF-8', 'ISO-8859-1', 'Windows-1252'], true);
        if ($detectedEncoding !== false) {
            $converted = mb_convert_encoding($value, 'UTF-8', $detectedEncoding);
            if (is_string($converted) && mb_check_encoding($converted, 'UTF-8')) {
                return $converted;
            }
        }

        $fallback = @iconv('UTF-8', 'UTF-8//IGNORE', $value);
        if (is_string($fallback)) {
            return $fallback;
        }

        return $value;
    }
}
