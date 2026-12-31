<?php

namespace App\Console\Commands;

use App\Enums\ExternalServiceMode;
use App\Modules\Projects\Services\LanguageTokenService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class RefreshLanguageCatalogCommand extends Command
{
    private const SOURCE_URL = 'https://www.iana.org/assignments/language-subtag-registry/language-subtag-registry';

    /**
     * @var list<string>
     */
    private const COMMON_TAGS = [
        'af',
        'am',
        'arb',
        'ar',
        'as',
        'ay',
        'az',
        'be',
        'bg',
        'bho',
        'bn',
        'bo',
        'bs',
        'ceb',
        'cmn',
        'cs',
        'ctg',
        'cy',
        'da',
        'de',
        'de-AT',
        'de-DE',
        'el',
        'en',
        'en-GB',
        'en-US',
        'es',
        'es-ES',
        'es-MX',
        'et',
        'fa',
        'fil',
        'fr-FR',
        'fr',
        'fi',
        'ga',
        'gn',
        'gu',
        'ha',
        'hak',
        'he',
        'hi',
        'hr',
        'ht',
        'hu',
        'hy',
        'id',
        'ig',
        'is',
        'it',
        'ja',
        'ka',
        'kk',
        'ko',
        'km',
        'kn',
        'ku',
        'lb',
        'lo',
        'lt',
        'lv',
        'mad',
        'mai',
        'mk',
        'ml',
        'mn',
        'mr',
        'mt',
        'my',
        'ne',
        'nl',
        'no',
        'ny',
        'om',
        'or',
        'pl',
        'ps',
        'pt',
        'pt-BR',
        'pt-PT',
        'qu',
        'ro',
        'ru',
        'rw',
        'sd',
        'shn',
        'si',
        'sk',
        'sl',
        'so',
        'sq',
        'sr',
        'su',
        'sv',
        'sw',
        'ta',
        'te',
        'tg',
        'zh',
        'th',
        'ti',
        'tk',
        'tr',
        'ug',
        'uk',
        'ur',
        'uz',
        'vi',
        'xh',
        'yo',
        'zu',
        'zh-CN',
        'zh-Hans',
        'zh-Hant',
        'zh-TW',
    ];

    protected $signature = 'projects:refresh-language-catalog {--source-url=}';

    protected $description = 'Refreshes the BCP47 language catalog from the IANA language subtag registry.';

    public function handle(LanguageTokenService $languageTokenService): int
    {
        $sourceUrl = $this->option('source-url');
        $url = is_string($sourceUrl) && trim($sourceUrl) !== '' ? trim($sourceUrl) : self::SOURCE_URL;

        $registry = $this->resolveRegistry($url);
        if (trim($registry) === '') {
            $this->error('Registry response is empty.');

            return self::FAILURE;
        }
        $registry = $this->normalizeUtf8($registry);

        $records = $this->parseRegistryRecords($registry);
        if ($records === []) {
            $this->error('No records parsed from registry payload.');

            return self::FAILURE;
        }

        $commonTags = $this->normalizeCommonTags($languageTokenService);
        $entries = $this->buildEntries($records, $commonTags, $languageTokenService);
        $registryFileDate = $this->extractRegistryFileDate($records);

        $catalog = [
            'registry_file_date' => $registryFileDate,
            'common_tags' => $commonTags,
            'entries' => $entries,
        ];

        $path = (string) config('external_services.language_catalog.output_path', app_path('Modules/Projects/Resources/languages/language-catalog.php'));
        $directory = dirname($path);
        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        $content = "<?php\n\nreturn ".var_export($catalog, true).";\n";
        file_put_contents($path, $content);

        $entryCount = count($entries);
        $commonTagCount = count($commonTags);
        $this->info("Language catalog refreshed. file_date={$registryFileDate} total={$entryCount} common={$commonTagCount} path={$path}");

        return self::SUCCESS;
    }

    private function resolveRegistry(string $url): string
    {
        if (ExternalServiceMode::current()->usesMocks()) {
            return $this->mockRegistry();
        }

        $response = Http::timeout(60)->accept('text/plain')->get($url);
        if (! $response->ok()) {
            $this->error('Failed to fetch registry from '.$url);

            return '';
        }

        return $response->body();
    }

    private function mockRegistry(): string
    {
        return <<<'REGISTRY'
File-Date: 2025-01-01
%%
Type: language
Subtag: en
Description: English
%%
Type: language
Subtag: fr
Description: French
%%
Type: language
Subtag: de
Description: German
REGISTRY;
    }

    /**
     * @param list<array<string, string|list<string>>> $records
     * @param list<string> $commonTags
     * @return list<array{tag: string, name: string, descriptions: list<string>, search_text: string}>
     */
    private function buildEntries(array $records, array $commonTags, LanguageTokenService $languageTokenService): array
    {
        $commonLookup = array_fill_keys($commonTags, true);

        /** @var array<string, array{tag: string, name: string, descriptions: list<string>, search_text: string}> $entriesByTag */
        $entriesByTag = [];

        foreach ($records as $record) {
            $type = mb_strtolower($this->recordString($record, 'Type'));
            if ($type === '' || ! in_array($type, ['language', 'extlang'], true)) {
                continue;
            }

            if ($this->recordString($record, 'Deprecated') !== '') {
                continue;
            }

            $descriptionValues = $this->recordList($record, 'Description');
            $name = $descriptionValues[0] ?? '';

            if ($type === 'language' && $this->isExcludedLanguageScope($record)) {
                continue;
            }

            $register = function (string $tag) use (
                &$entriesByTag,
                $descriptionValues,
                $name,
                $languageTokenService,
            ): void {
                $normalizedTag = $languageTokenService->normalizeLanguageTag($tag);
                $descriptions = array_values(array_unique(array_filter(
                    array_map(fn (string $description): string => $this->normalizeUtf8($description), $descriptionValues),
                    static fn (string $description): bool => trim($description) !== '',
                )));
                $entryName = $this->normalizeUtf8($name !== '' ? $name : $languageTokenService->humanReadableTag($normalizedTag, $normalizedTag));
                $searchText = $this->searchText($normalizedTag, $entryName, $descriptions);
                if ($this->isSignLanguageEntry($normalizedTag, $entryName, $descriptions)) {
                    return;
                }

                $existing = $entriesByTag[$normalizedTag] ?? null;
                if ($existing !== null) {
                    $mergedDescriptions = array_values(array_unique(array_merge($existing['descriptions'], $descriptions)));
                    $entriesByTag[$normalizedTag] = [
                        'tag' => $normalizedTag,
                        'name' => $existing['name'] !== '' ? $existing['name'] : $entryName,
                        'descriptions' => $mergedDescriptions,
                        'search_text' => $this->searchText(
                            $normalizedTag,
                            $existing['name'] !== '' ? $existing['name'] : $entryName,
                            $mergedDescriptions,
                        ),
                    ];

                    return;
                }

                $entriesByTag[$normalizedTag] = [
                    'tag' => $normalizedTag,
                    'name' => $entryName,
                    'descriptions' => $descriptions,
                    'search_text' => $searchText,
                ];
            };

            if ($type === 'language') {
                $subtag = $this->recordString($record, 'Subtag');
                if ($subtag !== '') {
                    $register($subtag);
                }

                continue;
            }

            $subtag = $this->recordString($record, 'Subtag');
            $prefixes = $this->recordList($record, 'Prefix');
            foreach ($prefixes as $prefix) {
                if ($subtag === '' || trim($prefix) === '') {
                    continue;
                }

                $register($prefix.'-'.$subtag);
            }

            continue;
        }

        foreach ($commonTags as $commonTag) {
            if (isset($entriesByTag[$commonTag])) {
                continue;
            }

            $entryName = $this->normalizeUtf8(
                $languageTokenService->humanReadableTag($commonTag, $commonTag)
            );

            $entriesByTag[$commonTag] = [
                'tag' => $commonTag,
                'name' => $entryName,
                'descriptions' => [$entryName],
                'search_text' => $this->searchText($commonTag, $entryName, [$entryName]),
            ];
        }

        $entries = array_values($entriesByTag);
        usort($entries, static function (array $left, array $right) use ($commonLookup): int {
            $leftTier = isset($commonLookup[$left['tag']]) ? 0 : 1;
            $rightTier = isset($commonLookup[$right['tag']]) ? 0 : 1;

            if ($leftTier !== $rightTier) {
                return $leftTier <=> $rightTier;
            }

            $nameCompare = strcasecmp($left['name'], $right['name']);
            if ($nameCompare !== 0) {
                return $nameCompare;
            }

            return strcmp($left['tag'], $right['tag']);
        });

        return $entries;
    }

    /**
     * @param array<string, string|list<string>> $record
     */
    private function isExcludedLanguageScope(array $record): bool
    {
        $scope = mb_strtolower($this->recordString($record, 'Scope'));

        return in_array($scope, ['collection', 'special', 'private-use'], true);
    }

    /**
     * @param list<string> $descriptions
     */
    private function isSignLanguageEntry(string $tag, string $name, array $descriptions): bool
    {
        $lowerTag = mb_strtolower($tag);
        if (str_starts_with($lowerTag, 'sgn-') || str_contains($lowerTag, '-sgnw')) {
            return true;
        }

        $text = mb_strtolower(trim($name.' '.implode(' ', $descriptions)));
        if ($text === '') {
            return false;
        }

        return preg_match('/\bsign(?:\s+language(?:s)?|\s*writing)?\b/u', $text) === 1;
    }

    /**
     * @param list<array<string, string|list<string>>> $records
     */
    private function extractRegistryFileDate(array $records): string
    {
        foreach ($records as $record) {
            $fileDate = $this->recordString($record, 'File-Date');
            if ($fileDate !== '') {
                return $fileDate;
            }
        }

        throw new RuntimeException('Registry file date missing from source data.');
    }

    /**
     * @return list<string>
     */
    private function normalizeCommonTags(LanguageTokenService $languageTokenService): array
    {
        $tags = array_values(array_unique(array_map(
            static fn (string $tag): string => $languageTokenService->normalizeLanguageTag($tag),
            self::COMMON_TAGS,
        )));

        sort($tags);

        return $tags;
    }

    /**
     * @param list<string> $descriptions
     */
    private function searchText(string $tag, string $name, array $descriptions): string
    {
        $parts = array_values(array_unique(array_filter([
            $tag,
            str_replace('-', ' ', $tag),
            $name,
            ...$descriptions,
        ], static fn (string $value): bool => trim($value) !== '')));

        return mb_strtolower(implode(' ', $parts));
    }

    /**
     * @param array<string, string|list<string>> $record
     */
    private function recordString(array $record, string $key): string
    {
        $value = $record[$key] ?? null;

        if (is_string($value)) {
            return trim($this->normalizeUtf8($value));
        }

        if (is_array($value) && isset($value[0])) {
            return trim($this->normalizeUtf8($value[0]));
        }

        return '';
    }

    /**
     * @param array<string, string|list<string>> $record
     * @return list<string>
     */
    private function recordList(array $record, string $key): array
    {
        $value = $record[$key] ?? null;

        if (is_string($value)) {
            return [trim($this->normalizeUtf8($value))];
        }

        if (is_array($value)) {
            return array_values(array_filter(
                array_map(fn (string $item): string => trim($this->normalizeUtf8($item)), $value),
                static fn (string $item): bool => $item !== '',
            ));
        }

        return [];
    }

    /**
     * @return list<array<string, string|list<string>>>
     */
    private function parseRegistryRecords(string $registry): array
    {
        $chunks = preg_split('/^%%\s*$/m', trim($registry));
        if (! is_array($chunks)) {
            return [];
        }

        $records = [];
        foreach ($chunks as $chunk) {
            $trimmedChunk = trim($chunk);
            if ($trimmedChunk === '') {
                continue;
            }

            $lines = preg_split('/\R/', $trimmedChunk);
            if (! is_array($lines)) {
                continue;
            }

            /** @var array<string, string|list<string>> $record */
            $record = [];
            $currentKey = null;

            foreach ($lines as $line) {
                if ($line === '') {
                    continue;
                }

                if (str_starts_with($line, ' ') && $currentKey !== null) {
                    $continuation = trim($this->normalizeUtf8($line));
                    $existing = $record[$currentKey];

                    if (is_string($existing)) {
                        $record[$currentKey] = trim($existing.' '.$continuation);
                        continue;
                    }

                    if ($existing === []) {
                        continue;
                    }

                    $lastIndex = count($existing) - 1;
                    $existing[$lastIndex] = trim($existing[$lastIndex].' '.$continuation);
                    $record[$currentKey] = $existing;

                    continue;
                }

                $parts = explode(':', $line, 2);
                if (count($parts) !== 2) {
                    continue;
                }

                $key = trim($parts[0]);
                $value = trim($this->normalizeUtf8($parts[1]));
                $currentKey = $key;

                if (! array_key_exists($key, $record)) {
                    $record[$key] = $value;
                    continue;
                }

                $existing = $record[$key];
                if (is_string($existing)) {
                    $record[$key] = [$existing, $value];
                    continue;
                }

                $existing[] = $value;
                $record[$key] = $existing;
            }

            if ($record !== []) {
                $records[] = $record;
            }
        }

        return $records;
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
