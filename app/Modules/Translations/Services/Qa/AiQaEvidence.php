<?php

namespace App\Modules\Translations\Services\Qa;

use App\Models\Project;
use App\Modules\Projects\Services\LanguageCatalogService;
use App\Modules\Projects\Services\LanguageTokenService;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Repositories\TranslationValueRepository;

/**
 * What the rest of a project says about the meaning of one of its texts: the same text in
 * other languages, texts that share a word with it, and the keys next to it. Loads the
 * project's texts once, when the first text needs them.
 */
class AiQaEvidence
{
    private const MAX_OTHER_LANGUAGES = 3;

    private const MAX_RELATED_TEXTS = 5;

    private const NEIGHBOURS_PER_SIDE = 2;

    private const MAX_TEXT_LENGTH = 160;

    /** @var list<array{id: int, key: string, source: string, target: string, words: array<string, true>}>|null */
    private ?array $texts = null;

    /** @var array<int|string, int> in how many source texts a word occurs */
    private array $wordCounts = [];

    public function __construct(
        private TranslationValueRepository $values,
        private LanguageTokenService $languageTokens,
        private LanguageCatalogService $languageCatalog,
        private Project $project,
        private string $sourceLanguage,
        private string $targetLanguage,
    ) {}

    public function for(TranslationKey $translationKey): string
    {
        $texts = $this->texts();
        $position = array_search($translationKey->id, array_column($texts, 'id'), true);

        if ($position === false) {
            return '';
        }

        $first = max(0, $position - self::NEIGHBOURS_PER_SIDE);
        $neighbours = array_slice($texts, $first, $position - $first + 1 + self::NEIGHBOURS_PER_SIDE, true);
        unset($neighbours[$position]);

        return $this->section("Same text in the project's other languages (evidence for the meaning here; they can be wrong too):", $this->otherLanguages($translationKey))
            .$this->section("Other texts in this project that share a word with the source (evidence for the project's wording):", array_map(
                fn (array $text): string => "{$this->cut($text['source'])} → {$this->cut($text['target'])}",
                $this->related($texts, $position, $neighbours),
            ))
            .$this->section('Neighbouring keys:', array_map(
                fn (array $text): string => "`{$text['key']}`: {$this->cut($text['source'])} → {$this->cut($text['target'])}",
                $neighbours,
            ));
    }

    /**
     * @param  array<int, string>  $lines
     */
    private function section(string $title, array $lines): string
    {
        return $lines === [] ? '' : "**{$title}**\n".implode('', array_map(static fn (string $line): string => "- {$line}\n", $lines))."\n";
    }

    /**
     * @return list<string>
     */
    private function otherLanguages(TranslationKey $translationKey): array
    {
        $lines = [];

        foreach ($this->values->getLatestValuesForKey($translationKey)->toBase()->except([$this->sourceLanguage, $this->targetLanguage])->take(self::MAX_OTHER_LANGUAGES) as $language => $value) {
            $name = $this->languageCatalog->labelForTag($this->languageTokens->parseTokenOrLanguage($language)['l']);
            $lines[] = "{$name}: {$this->cut($value->translation_value)}";
        }

        return $lines;
    }

    /**
     * The texts that share the rarest words with the one at $position.
     *
     * @param  list<array{id: int, key: string, source: string, target: string, words: array<string, true>}>  $texts
     * @param  array<int, array{id: int, key: string, source: string, target: string, words: array<string, true>}>  $neighbours
     * @return list<array{id: int, key: string, source: string, target: string, words: array<string, true>}>
     */
    private function related(array $texts, int $position, array $neighbours): array
    {
        $rarities = [];

        foreach (array_diff_key($texts, $neighbours, [$position => true]) as $index => $text) {
            $shared = array_keys(array_intersect_key($texts[$position]['words'], $text['words']));

            if ($shared !== []) {
                $rarities[$index] = min(array_map(fn (int|string $word): int => $this->wordCounts[$word], $shared));
            }
        }

        asort($rarities);

        return array_map(static fn (int $index): array => $texts[$index], array_keys(array_slice($rarities, 0, self::MAX_RELATED_TEXTS, true)));
    }

    /**
     * @return list<array{id: int, key: string, source: string, target: string, words: array<string, true>}>
     */
    private function texts(): array
    {
        if ($this->texts !== null) {
            return $this->texts;
        }

        $keys = $this->project->translationKeys()->pluck('key', 'id');
        $targets = $this->values->getLatestValuesForProjectLanguageModels($this->project, $this->targetLanguage);
        $this->texts = [];

        foreach ($this->values->getLatestValuesForProjectLanguageModels($this->project, $this->sourceLanguage) as $keyId => $source) {
            $target = $targets->get($keyId);

            if ($target === null) {
                continue;
            }

            preg_match_all('/\w{4,}/u', mb_strtolower((string) preg_replace('/\{[^}]*\}/', '', $source->translation_value)), $matches);
            $words = array_fill_keys($matches[0], true);
            $this->texts[] = ['id' => $keyId, 'key' => (string) $keys->get($keyId), 'source' => $source->translation_value, 'target' => $target->translation_value, 'words' => $words];

            foreach ($words as $word => $_) {
                $this->wordCounts[$word] = ($this->wordCounts[$word] ?? 0) + 1;
            }
        }

        return $this->texts;
    }

    private function cut(string $text): string
    {
        return mb_substr($text, 0, self::MAX_TEXT_LENGTH);
    }
}
