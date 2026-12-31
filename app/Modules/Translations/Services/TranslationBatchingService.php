<?php

namespace App\Modules\Translations\Services;

use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use Illuminate\Support\Collection;
use InvalidArgumentException;

class TranslationBatchingService
{
    public function __construct(
        private NounExtractionService $nounExtractionService,
        private TranslationValueRepository $translationValueRepository,
    ) {
    }

    /**
     * @param Collection<int, TranslationKey> $translationKeys
     * @return array{batches: list<list<int>>, skipped: list<int>}
     */
    public function groupTranslationKeys(Collection $translationKeys, string $defaultLanguage): array
    {
        if ($translationKeys->isEmpty()) {
            return ['batches' => [], 'skipped' => []];
        }

        $this->assertSingleProject($translationKeys);

        /** @var list<int> $translationKeyIds */
        $translationKeyIds = array_values(
            $translationKeys
                ->pluck('id')
                ->all(),
        );

        $latestValues = $this->translationValueRepository
            ->getLatestValuesForKeysByLanguage($translationKeyIds, $defaultLanguage)
            ->keyBy('translation_key_id');

        $skipped = [];
        $nounsByKey = [];

        foreach ($translationKeys as $translationKey) {
            $translationValue = $latestValues->get($translationKey->id);

            if ($translationValue === null) {
                $skipped[] = $translationKey->id;
                continue;
            }

            $sourceValue = (string) $translationValue->translation_value;
            $nounsByKey[$translationKey->id] = $this->nounExtractionService->extract($sourceValue, $defaultLanguage);
        }

        if (count($nounsByKey) === 0) {
            return ['batches' => [], 'skipped' => $skipped];
        }

        $parent = [];
        $rank = [];
        foreach (array_keys($nounsByKey) as $translationKeyId) {
            $parent[$translationKeyId] = $translationKeyId;
            $rank[$translationKeyId] = 0;
        }

        /**
         * Build a noun-to-keys map so any shared noun connects those keys into the same batch.
         */
        $nounMap = [];
        foreach ($nounsByKey as $translationKeyId => $nouns) {
            foreach ($nouns as $noun) {
                $nounMap[$noun][] = $translationKeyId;
            }
        }

        /**
         * Union all keys that share a noun so transitive overlaps end up in the same group.
         */
        foreach ($nounMap as $translationKeyIdsForNoun) {
            $first = $translationKeyIdsForNoun[0];

            foreach ($translationKeyIdsForNoun as $translationKeyId) {
                $this->union($parent, $rank, $first, $translationKeyId);
            }
        }

        /**
         * Collapse union-find parents into concrete batches keyed by root.
         */
        $groups = [];
        foreach (array_keys($nounsByKey) as $translationKeyId) {
            $root = $this->find($parent, $translationKeyId);

            if (! array_key_exists($root, $groups)) {
                $groups[$root] = [];
            }

            $groups[$root][] = $translationKeyId;
        }

        return ['batches' => array_values($groups), 'skipped' => $skipped];
    }

    /**
     * @param Collection<int, TranslationKey> $translationKeys
     */
    private function assertSingleProject(Collection $translationKeys): void
    {
        $projectIds = $translationKeys->pluck('project_id')->unique()->values();

        if ($projectIds->count() > 1) {
            throw new InvalidArgumentException('All translation keys must belong to the same project.');
        }
    }

    /**
     * We keep a union-find tree where each translation key points to a parent key.
     * Keys that resolve to the same root form a single group (batch).
     * The group leader is that root key ID; it represents the batch for all keys below it.
     *
     * Example: 3 keys with values "Blue car", "Red car", "Green house".
     * Nouns become {car, car, house}. The two "car" keys are unioned into one group,
     * so one becomes the root (group leader) and the other points to it.
     * The "house" key stays as its own root. The union-find tree looks like:
     *
     *   Key A ("Blue car")   Key C ("Green house")
     *          │                     │
     *          ▼                     ▼
     *   Key B ("Red car")         Key C
     *     (root/leader)          (root/leader)
     *
     * This yields two groups (batches): {A,B} and {C}.
     *
     * Rank is a small integer stored per root that estimates tree height.
     * When unioning two roots, we attach the smaller-rank tree under the larger-rank
     * root to keep lookups fast. If ranks are equal, we pick one root and increment
     * its rank.
     *
     * @param array<int, int> $parent Tracks the current group leader for each key ID
     *                                 (parent pointer in the union-find structure).
     * @param array<int, int> $rank Holds a small tree-height hint per group leader
     *                               so we attach smaller trees under larger ones.
     * @param int $first Translation key ID to merge into the same group as $second.
     * @param int $second Translation key ID to merge into the same group as $first.
     */
    private function union(array &$parent, array &$rank, int $first, int $second): void
    {
        $firstRoot = $this->find($parent, $first);
        $secondRoot = $this->find($parent, $second);

        if ($firstRoot === $secondRoot) {
            return;
        }

        if ($rank[$firstRoot] < $rank[$secondRoot]) {
            $parent[$firstRoot] = $secondRoot;
            return;
        }

        if ($rank[$firstRoot] > $rank[$secondRoot]) {
            $parent[$secondRoot] = $firstRoot;
            return;
        }

        $parent[$secondRoot] = $firstRoot;
        $rank[$firstRoot]++;
    }

    /**
     * @param array<int, int> $parent
     */
    private function find(array &$parent, int $node): int
    {
        if ($parent[$node] !== $node) {
            $parent[$node] = $this->find($parent, $parent[$node]);
        }

        return $parent[$node];
    }
}
