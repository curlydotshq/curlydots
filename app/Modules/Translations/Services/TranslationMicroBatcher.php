<?php

namespace App\Modules\Translations\Services;

use App\Modules\Translations\Models\TranslationKey;

/**
 * Packs closely related short UI translation keys into bounded micro-batches so one
 * LLM request translates sibling strings together (improving tone, parallelism, and
 * consistency while cutting prompt overhead). Long texts, revisions, keys with prior
 * truncation cutoffs, and keys with clarification answers stay solo.
 */
class TranslationMicroBatcher
{
    /**
     * Groups candidate items into micro-batches.
     *
     * @template TItem of array{key: TranslationKey, source_value: string, batchable: bool}
     *
     * @param  list<TItem>  $items
     * @return list<non-empty-list<TItem>>
     */
    public function group(array $items): array
    {
        if ($items === []) {
            return [];
        }

        $enabled = (bool) config('ai_translation.micro_batch.enabled', true);
        $maxKeys = max(1, (int) config('ai_translation.micro_batch.max_keys', 10));
        $maxSourceChars = max(1, (int) config('ai_translation.micro_batch.max_source_chars', 2000));
        $maxSingleChars = max(1, (int) config('ai_translation.micro_batch.max_single_source_chars', 400));

        if (! $enabled || $maxKeys <= 1) {
            return array_map(static fn (array $item): array => [$item], $items);
        }

        $sectionBuckets = [];
        $soloGroups = [];
        /** @var list<string> $sectionOrder */
        $sectionOrder = [];

        foreach ($items as $item) {
            if ($this->staysAlone($item, min($maxSingleChars, $maxSourceChars))) {
                $soloGroups[] = [$item];

                continue;
            }

            $sectionPrefix = $this->sectionPrefix($item['key']->key);

            if ($sectionPrefix === '') {
                $soloGroups[] = [$item];

                continue;
            }

            $bucketKey = $item['key']->project_id.':'.$sectionPrefix;

            if (! array_key_exists($bucketKey, $sectionBuckets)) {
                $sectionBuckets[$bucketKey] = [];
                $sectionOrder[] = $bucketKey;
            }

            $sectionBuckets[$bucketKey][] = $item;
        }

        $groups = [];

        foreach ($sectionOrder as $bucketKey) {
            $bucket = $sectionBuckets[$bucketKey];
            usort($bucket, static fn (array $a, array $b): int => strnatcmp($a['key']->key, $b['key']->key));

            foreach ($this->packBalanced($bucket, $maxKeys, $maxSourceChars) as $packed) {
                $groups[] = $packed;
            }
        }

        foreach ($soloGroups as $solo) {
            $groups[] = $solo;
        }

        return $groups;
    }

    /**
     * @param  array{key: TranslationKey, source_value: string, batchable: bool}  $item
     */
    private function staysAlone(array $item, int $maxSourceChars): bool
    {
        return ! $item['batchable'] || mb_strlen($item['source_value']) > $maxSourceChars;
    }

    /**
     * Derives a UI-section prefix from a hierarchical translation key.
     *
     * Examples:
     *   "nav.home" -> "nav"
     *   "home.hero.title" -> "home.hero"
     *   "home.features.items.context.title" -> "home.features"
     *   "checkout:payment:submit" -> "checkout:payment"
     *   "welcome" -> ""
     */
    public function sectionPrefix(string $key): string
    {
        $delimiter = match (true) {
            str_contains($key, '.') => '.',
            str_contains($key, ':') => ':',
            str_contains($key, '/') => '/',
            default => null,
        };

        if ($delimiter === null) {
            return '';
        }

        $segments = array_values(array_filter(explode($delimiter, $key), static fn (string $segment): bool => $segment !== ''));

        if (count($segments) <= 1) {
            return '';
        }

        if (count($segments) === 2) {
            return $segments[0];
        }

        return $segments[0].$delimiter.$segments[1];
    }

    /**
     * Splits a section bucket into balanced chunks respecting both key count and source char caps,
     * avoiding lonely 1-key tails when a section slightly exceeds $maxKeys (e.g. 11 keys -> 6 + 5).
     *
     * @template TItem of array{key: TranslationKey, source_value: string, batchable: bool}
     *
     * @param  list<TItem>  $bucket
     * @return list<non-empty-list<TItem>>
     */
    private function packBalanced(array $bucket, int $maxKeys, int $maxSourceChars): array
    {
        $count = count($bucket);

        if ($count === 0) {
            return [];
        }

        $targetChunks = (int) ceil($count / $maxKeys);
        $targetMaxPerChunk = (int) ceil($count / $targetChunks);

        $chunks = [];
        $current = [];
        $currentChars = 0;

        foreach ($bucket as $item) {
            $itemChars = mb_strlen($item['source_value']);

            if ($current !== [] && (count($current) >= $targetMaxPerChunk || ($currentChars + $itemChars) > $maxSourceChars)) {
                $chunks[] = $current;
                $current = [];
                $currentChars = 0;
            }

            $current[] = $item;
            $currentChars += $itemChars;
        }

        $chunks[] = $current;

        return $chunks;
    }
}
