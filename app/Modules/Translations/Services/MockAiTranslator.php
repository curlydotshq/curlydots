<?php

namespace App\Modules\Translations\Services;

use App\Modules\AiUsage\Data\AiTokenUsage;

/**
 * Stands in for the provider in mock mode: echoes the source text with a prefix and
 * estimates tokens at four characters each, so the ledger gets realistic rows locally.
 * Texts with a word from MEANINGS raise a question until a person clarified it; the
 * clarified meaning is then echoed too, so an answer visibly changes the translation.
 * Texts with the word DEFECT lose their variables; the correction brings them back unless
 * the text also has the word LASTING.
 */
class MockAiTranslator
{
    private const DEFECT = 'glitch';

    private const LASTING = 'stubborn';

    private const MEANINGS = [
        'charge' => ['A payment that is collected', 'Charging a battery'],
        'book' => ['To reserve something', 'A book to read'],
    ];

    public function isBatchPrompt(string $prompt): bool
    {
        return str_contains($prompt, "\n  <items_to_translate>\n");
    }

    /**
     * @return array{translations: list<array{id: string, translated_value: string, question: array<string, mixed>|null}>, usage: AiTokenUsage}
     */
    public function translateBatch(string $prompt): array
    {
        $prefix = (string) config('external_services.ai_translation.mock_prefix', '[mock] ');
        $mayAsk = ! str_contains($prompt, 'Return null in question for every item.');
        $translations = [];
        $outputChars = 0;

        if (preg_match_all('/<item\s+id="([^"]+)"[^>]*>.*?<text_to_translate>(.*?)<\/text_to_translate>.*?<\/item>/su', $prompt, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $id = trim(html_entity_decode($match[1], ENT_QUOTES | ENT_XML1, 'UTF-8'));
                $text = trim(html_entity_decode($match[2], ENT_QUOTES | ENT_XML1, 'UTF-8'));
                $translatedValue = trim($prefix.($text !== '' ? $text : 'mock translation'));
                $question = $mayAsk ? $this->question($text, $prefix) : null;

                if (stripos($text, self::DEFECT) !== false) {
                    $translatedValue = (string) preg_replace('/\{+[^{}]*\}+/u', '…', $translatedValue);
                }

                $outputChars += mb_strlen($id) + mb_strlen($translatedValue);
                $translations[] = [
                    'id' => $id,
                    'translated_value' => $translatedValue,
                    'question' => $question,
                ];
            }
        }

        return [
            'translations' => $translations,
            'usage' => new AiTokenUsage(
                inputTokens: (int) ceil(mb_strlen($prompt) / 4),
                outputTokens: max(1, (int) ceil($outputChars / 4)),
            ),
        ];
    }

    /**
     * @return array{translated_value: string, usage: AiTokenUsage, question?: array<string, mixed>}
     */
    public function translate(string $prompt): array
    {
        $prefix = (string) config('external_services.ai_translation.mock_prefix', '[mock] ');
        $text = $this->textToTranslateFromPrompt($prompt);
        $clarified = preg_match('/<this_text>.*?<meaning>(.*?)<\/meaning>/su', $prompt, $matches) === 1
            ? html_entity_decode($matches[1], ENT_QUOTES | ENT_XML1, 'UTF-8')
            : null;
        $translatedValue = trim($prefix.$text.($clarified === null ? '' : " ({$clarified})"));
        $question = $clarified === null ? $this->question($text, $prefix) : null;

        if (stripos($text, self::DEFECT) !== false) {
            $translatedValue = (string) preg_replace('/\{+[^{}]*\}+/u', '…', $translatedValue);
        }

        return [
            'translated_value' => $translatedValue,
            ...$question === null ? [] : ['question' => $question],
            'usage' => new AiTokenUsage(
                inputTokens: (int) ceil(mb_strlen($prompt) / 4),
                outputTokens: (int) ceil(mb_strlen($translatedValue) / 4),
            ),
        ];
    }

    /**
     * The mock answer to a correction request.
     */
    public function correct(string $source, string $translation): string
    {
        return stripos($source, self::LASTING) === false
            ? trim(config('external_services.ai_translation.mock_prefix', '[mock] ').$source)
            : $translation;
    }

    /**
     * @return array{term: string, text: string, answers: list<array{meaning: string, translated_value: string, likelihood: int}>}|null
     */
    private function question(string $text, string $prefix): ?array
    {
        foreach (self::MEANINGS as $term => $meanings) {
            if (preg_match('/\b'.$term.'\b/i', $text, $matches) === 1) {
                return [
                    'term' => $matches[0],
                    'text' => "What does “{$matches[0]}” mean here?",
                    'answers' => array_map(static fn (string $meaning): array => [
                        'meaning' => $meaning,
                        'translated_value' => "{$prefix}{$text} ({$meaning})",
                        'likelihood' => 50,
                    ], $meanings),
                ];
            }
        }

        return null;
    }

    private function textToTranslateFromPrompt(string $prompt): string
    {
        $matches = [];
        $matched = preg_match('/<text_to_translate>(.*?)<\/text_to_translate>/su', $prompt, $matches);

        if ($matched !== 1) {
            return 'mock translation';
        }

        $text = html_entity_decode($matches[1], ENT_QUOTES | ENT_XML1, 'UTF-8');

        return trim($text) !== '' ? trim($text) : 'mock translation';
    }
}
