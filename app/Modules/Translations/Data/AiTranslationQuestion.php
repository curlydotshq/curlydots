<?php

namespace App\Modules\Translations\Data;

use Prism\Prism\Schema\ArraySchema;
use Prism\Prism\Schema\NumberSchema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;

/**
 * The question a model attached to its translation because the source text has more
 * than one plausible meaning.
 */
final readonly class AiTranslationQuestion
{
    public const MAX_ANSWERS = 6;

    public const MAX_TEXT_LENGTH = 500;

    public const MAX_MEANING_LENGTH = 200;

    /**
     * @param  list<string>  $answers  the possible meanings, most likely first
     */
    private function __construct(
        public string $term,
        public string $text,
        public array $answers,
        public int $topLikelihood,
    ) {}

    /**
     * Reads the question from a model response. A malformed question is dropped, never
     * the translation it came with. So is one whose meanings all lead to the same
     * translation: its answer would change nothing. Likelihoods of at most 1 are
     * fractions instead of percentages and count as malformed, as do overlong texts,
     * because questions and answers end up in later prompts.
     */
    public static function fromPayload(mixed $payload): ?self
    {
        if (! is_array($payload) || ! is_array($payload['answers'] ?? null)) {
            return null;
        }

        $term = is_string($payload['term'] ?? null) ? trim($payload['term']) : '';
        $text = is_string($payload['text'] ?? null) ? trim($payload['text']) : '';
        $likelihoods = [];
        $translations = [];

        foreach (array_slice($payload['answers'], 0, self::MAX_ANSWERS) as $answer) {
            if (! is_array($answer) || ! is_string($answer['meaning'] ?? null) || ! is_string($answer['translated_value'] ?? null) || ! is_numeric($answer['likelihood'] ?? null)) {
                return null;
            }

            $meaning = trim($answer['meaning']);
            if ($meaning === '' || mb_strlen($meaning) > self::MAX_MEANING_LENGTH) {
                return null;
            }

            $likelihoods[$meaning] = max(0, min(100, (int) ceil((float) $answer['likelihood'])));
            $translations[mb_strtolower(trim($answer['translated_value']))] = true;
        }

        if ($term === '' || mb_strlen($term) > 255 || $text === '' || mb_strlen($text) > self::MAX_TEXT_LENGTH || count($likelihoods) < 2 || count($translations) < 2 || max($likelihoods) <= 1) {
            return null;
        }

        arsort($likelihoods);

        return new self(
            term: $term,
            text: $text,
            answers: array_map(strval(...), array_keys($likelihoods)),
            topLikelihood: (int) max($likelihoods),
        );
    }

    /**
     * @return array{term: string, text: string, answers: list<string>, topLikelihood: int}
     */
    public function toArray(): array
    {
        return ['term' => $this->term, 'text' => $this->text, 'answers' => $this->answers, 'topLikelihood' => $this->topLikelihood];
    }

    /**
     * @param  array{term: string, text: string, answers: list<string>, topLikelihood: int}  $question  from toArray()
     */
    public static function fromArray(array $question): self
    {
        return new self($question['term'], $question['text'], $question['answers'], $question['topLikelihood']);
    }

    public static function schema(): ObjectSchema
    {
        return new ObjectSchema(
            name: 'question',
            description: 'A question about an ambiguous source text, or null.',
            properties: [
                new StringSchema('term', 'The ambiguous word or phrase from the source text'),
                new StringSchema('text', 'One short question in English'),
                new ArraySchema('answers', 'Two to four possible meanings', new ObjectSchema(
                    name: 'answer',
                    description: 'One possible meaning',
                    properties: [
                        new StringSchema('meaning', 'The meaning, in English'),
                        new StringSchema('translated_value', 'The full translation if this meaning is right'),
                        new NumberSchema('likelihood', 'Percentage chance that this meaning is intended'),
                    ],
                    requiredFields: ['meaning', 'translated_value', 'likelihood'],
                )),
            ],
            requiredFields: ['term', 'text', 'answers'],
            nullable: true,
        );
    }
}
