<?php

namespace App\Modules\Translations\Services;

use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Repositories\TranslationValueRepository;

/**
 * Picks the existing translations that show the model which terminology a project already uses.
 *
 * Relevance decides first: nearly identical texts, then the best example for each term of the
 * text. Trust then weighs similarly relevant examples, so human translations win over AI ones.
 */
class TranslationContextService
{
    private const MAX_SIMILAR_TEXTS = 3;

    private const MIN_SIMILARITY = 0.75;

    private const PARTIAL_MATCH_WEIGHT = 0.6;

    private const MIN_PARTIAL_MATCH_LENGTH = 4;

    private const HUMAN_TRUST = 1.3;

    private const MAX_AI_AGE_BONUS = 0.15;

    private const AI_AGE_BONUS_DAYS = 90;

    public function __construct(
        private TranslationValueRepository $translationValueRepository,
        private TermExtractionService $termExtractionService,
        private TranslationGlossaryService $translationGlossaryService,
        private HumanTerminology $humanTerminology,
        private UserGlossary $userGlossary,
    ) {}

    /**
     * A person's translation of a term replaces its generated glossary suggestion, and a
     * person's glossary entry replaces both.
     *
     * @return array{terms: list<string>, examples: list<array{source_key: string, source_value: string, target_value: string, origin: 'human'|'ai'}>, suggestions: list<array{term: string, translation: string, meaning: string|null, origin?: 'user'}>}
     */
    public function buildExamples(TranslationKey $translationKey, string $sourceLanguage, string $targetLanguage, string $sourceValue): array
    {
        $project = $translationKey->project()->firstOrFail();
        $targetTranslations = $this->translationValueRepository
            ->getLatestTranslationsForProjectLanguage($project, $targetLanguage)
            ->forget($translationKey->key);
        $sourceTranslations = $this->translationValueRepository
            ->getLatestTranslationsForProjectLanguage($project, $sourceLanguage)
            ->forget($translationKey->key);

        $sourceTexts = $sourceTranslations
            ->map(static fn (TranslationValue $value): string => $value->translation_value)
            ->all();
        $entries = $this->userGlossary->entries($project, $sourceLanguage);
        $aliases = [];
        $texts = [$sourceValue, ...array_values($sourceTexts), ...$entries->pluck('term')->all()];
        $glossaryAliases = [];
        $glossaryRows = $this->termExtractionService->cachedGlossaryTerms($project, $texts, $sourceLanguage, $glossaryAliases);
        $glossaryTerms = array_shift($glossaryRows) ?? [];
        $glossaryByKey = $glossaryRows === [] ? [] : array_combine(array_keys($sourceTexts), array_slice($glossaryRows, 0, count($sourceTexts)));
        $termsByText = array_values($this->termExtractionService->extractForProject(
            $project,
            $texts,
            $sourceLanguage,
            $aliases,
        ));
        $terms = array_shift($termsByText) ?? [];
        $termsByEntry = array_splice($termsByText, count($sourceTexts));
        $termsByKey = array_combine(array_keys($sourceTexts), $termsByText);

        $now = now()->getTimestamp();
        $candidates = [];
        $humanTerms = [];
        $evidence = [];
        $wanted = array_flip([...$glossaryTerms, ...$terms]);
        foreach ($sourceTranslations as $key => $source) {
            $target = $targetTranslations->get($key);
            if ($target === null) {
                continue;
            }

            $words = $this->termExtractionService->words($source->translation_value);
            $createdAt = $target->created_at?->getTimestamp() ?? 0;
            $knownTerms = array_flip([...$termsByKey[$key], ...$words]);
            if (! $target->is_ai_translation) {
                $visible = array_flip([...$termsByKey[$key], ...($glossaryByKey[$key] ?? [])]);
                $humanTerms += $visible;
                if ($target->created_at >= $source->created_at) {
                    foreach (array_intersect_key($visible, $wanted) as $term => $_) {
                        $evidence[(string) $term][] = [$source->translation_value, $target->translation_value];
                    }
                }
            }

            $candidates[] = [
                'text' => mb_strtolower(trim($source->translation_value)),
                'words' => $words,
                'known_terms' => $knownTerms,
                'trust' => $this->trust($source, $target, $createdAt, $now),
                'created_at' => $createdAt,
                'example' => [
                    'source_key' => (string) $key,
                    'source_value' => $source->translation_value,
                    'target_value' => $target->translation_value,
                    'origin' => $target->is_ai_translation ? 'ai' : 'human',
                ],
            ];
        }

        $maxExamples = (int) config('ai_translation.max_context_examples', 10);
        $rankings = $this->rankByTerm($candidates, $terms);

        /** @var array<string, array{source_key: string, source_value: string, target_value: string, origin: 'human'|'ai'}> $examples */
        $examples = [];
        $similarTexts = array_slice($this->rankBySimilarity($candidates, $sourceValue), 0, min(self::MAX_SIMILAR_TEXTS, $maxExamples));
        foreach ($similarTexts as $index) {
            $examples[$this->pairKey($candidates[$index]['example'])] = $candidates[$index]['example'];
        }

        do {
            $countBeforeRound = count($examples);

            foreach ($rankings as $term => $ranking) {
                if (count($examples) >= $maxExamples) {
                    break;
                }

                while ($ranking !== []) {
                    $example = $candidates[array_shift($ranking)]['example'];
                    $pairKey = $this->pairKey($example);

                    if (! array_key_exists($pairKey, $examples)) {
                        $examples[$pairKey] = $example;
                        break;
                    }
                }

                $rankings[$term] = $ranking;
            }
        } while (count($examples) < $maxExamples && count($examples) > $countBeforeRound);

        $entries = $this->userGlossary->forTarget($entries, $targetLanguage);
        $matching = $this->userGlossary->matching($entries, $termsByEntry, $sourceValue, $terms, $sourceLanguage, $aliases);
        $replaced = $this->userGlossary->settledTerms($matching, $termsByEntry, $glossaryAliases);
        $settled = $humanTerms + $replaced + $this->userGlossary->settledTerms($entries, $termsByEntry, $glossaryAliases);

        $suggestions = $this->translationGlossaryService->suggestions(
            $project,
            $sourceLanguage,
            $targetLanguage,
            array_values(array_filter($glossaryTerms, static fn (string $term): bool => ! isset($settled[$term]))),
            $this->humanTerminology->preferences(array_diff_key($evidence, $replaced), $targetLanguage),
            $glossaryAliases,
            $matching,
        );

        return ['terms' => $terms, 'examples' => array_values($examples), 'suggestions' => $suggestions];
    }

    /**
     * AI translations earn trust while nobody corrects them, but never as much as human ones.
     */
    private function trust(TranslationValue $source, TranslationValue $target, int $targetCreatedAt, int $now): float
    {
        if (! $target->is_ai_translation) {
            return self::HUMAN_TRUST;
        }

        // Plain timestamps, because this runs for every translation of the project.
        $sourceCreatedAt = $source->created_at?->getTimestamp() ?? 0;
        if ($targetCreatedAt === 0 || $sourceCreatedAt > $targetCreatedAt) {
            return 1.0;
        }

        $ageInDays = max(0, $now - $targetCreatedAt) / 86400;

        return 1.0 + self::MAX_AI_AGE_BONUS * min(1, $ageInDays / self::AI_AGE_BONUS_DAYS);
    }

    /**
     * @param  list<array{text: string, words: list<string>, known_terms: array<array-key, int>, trust: float, created_at: int, example: array<string, string>}>  $candidates
     * @return list<int> Candidate indexes, best first.
     */
    private function rankBySimilarity(array $candidates, string $sourceValue): array
    {
        $text = mb_strtolower(trim($sourceValue));
        $words = $this->termExtractionService->words($sourceValue);
        $scores = [];

        foreach ($candidates as $index => $candidate) {
            if ($candidate['text'] === $text) {
                // Above every nearly identical text, whatever its trust.
                $scores[$index] = 2 * $candidate['trust'];

                continue;
            }

            $wordCount = count($words) + count($candidate['words']);
            if ($wordCount === 0) {
                continue;
            }

            $similarity = 2 * $this->countSharedWords($words, $candidate['words']) / $wordCount;
            if ($similarity >= self::MIN_SIMILARITY) {
                $scores[$index] = $similarity * $candidate['trust'];
            }
        }

        return $this->bestFirst($scores, $candidates);
    }

    /**
     * @param  list<string>  $words
     * @param  list<string>  $otherWords
     */
    private function countSharedWords(array $words, array $otherWords): int
    {
        $otherCounts = array_count_values($otherWords);
        $shared = 0;

        foreach (array_count_values($words) as $word => $count) {
            $shared += min($count, $otherCounts[$word] ?? 0);
        }

        return $shared;
    }

    /**
     * Ranks the candidates of each term. Rare terms come first, and candidates score higher when
     * they share more rare terms with the text and are short.
     *
     * @param  list<array{text: string, words: list<string>, known_terms: array<array-key, int>, trust: float, created_at: int, example: array<string, string>}>  $candidates
     * @param  list<string>  $terms
     * @return array<string, list<int>> Candidate indexes by term, best first.
     */
    private function rankByTerm(array $candidates, array $terms): array
    {
        $matches = [];
        $rarity = [];

        foreach ($terms as $term) {
            $allowPartial = mb_strlen($term) >= self::MIN_PARTIAL_MATCH_LENGTH;

            foreach ($candidates as $index => $candidate) {
                if (isset($candidate['known_terms'][$term])) {
                    $matches[$term][$index] = 1.0;
                } elseif ($allowPartial && str_contains($candidate['text'], $term)) {
                    $matches[$term][$index] = self::PARTIAL_MATCH_WEIGHT;
                }
            }

            if (isset($matches[$term])) {
                $rarity[$term] = log((count($candidates) + 1) / (count($matches[$term]) + 0.5));
            }
        }

        $sharedScores = [];
        foreach ($matches as $term => $weights) {
            foreach ($weights as $index => $weight) {
                $sharedScores[$index] = ($sharedScores[$index] ?? 0) + $weight * $rarity[$term];
            }
        }

        arsort($rarity);
        $rankings = [];
        foreach (array_keys($rarity) as $term) {
            $scores = [];
            foreach ($matches[$term] as $index => $weight) {
                $lengthPenalty = 1 + log(1 + count($candidates[$index]['words']) / 15);
                $scores[$index] = ($weight * $rarity[$term] + $sharedScores[$index]) / $lengthPenalty * $candidates[$index]['trust'];
            }

            $rankings[$term] = $this->bestFirst($scores, $candidates);
        }

        return $rankings;
    }

    /**
     * Equal scores go to the newer translation, so a later correction wins.
     *
     * @param  array<int, float>  $scores
     * @param  list<array{text: string, words: list<string>, known_terms: array<array-key, int>, trust: float, created_at: int, example: array<string, string>}>  $candidates
     * @return list<int>
     */
    private function bestFirst(array $scores, array $candidates): array
    {
        $indexes = array_keys($scores);
        usort($indexes, static fn (int $first, int $second): int => [$scores[$second], $candidates[$second]['created_at'], $first]
            <=> [$scores[$first], $candidates[$first]['created_at'], $second]);

        return $indexes;
    }

    /**
     * @param  array{source_key: string, source_value: string, target_value: string, origin: string}  $example
     */
    private function pairKey(array $example): string
    {
        return mb_strtolower(trim($example['source_value'])."\0".trim($example['target_value']));
    }
}
