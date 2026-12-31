<?php

namespace App\Modules\Translations\Services\Qa;

use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\AiUsage\Data\AiTokenUsage;
use App\Modules\Translations\Enums\TranslationQaCheck;
use App\Modules\Translations\Enums\TranslationQaConfidence;

/**
 * Deterministic mock gateway for tests and local mock mode.
 */
class MockAiQaGateway implements AiQaGateway
{
    public function evaluate(AiProviderCredentials $credentials, array $items, array $context, int $timeoutSeconds): array
    {
        $findings = [];

        foreach ($items as $item) {
            $source = trim($item['source']);
            $target = trim($item['target']);

            if ($source !== '' && $source === $target && str_word_count($source) >= 2) {
                $findings[] = [
                    'id' => $item['id'],
                    'check' => TranslationQaCheck::Untranslated,
                    'confidence' => TranslationQaConfidence::High,
                    'expected' => null,
                ];
            }

            if (str_contains($target, '[WRONG]')) {
                $findings[] = [
                    'id' => $item['id'],
                    'check' => TranslationQaCheck::MeaningMismatch,
                    'confidence' => TranslationQaConfidence::High,
                    'expected' => null,
                ];
            }

            foreach ($item['glossary_terms'] as $index => $glossaryTerm) {
                $allowed = $glossaryTerm['translations'];
                if ($allowed === []) {
                    continue;
                }

                $lowerTarget = mb_strtolower($target);
                $matchedAny = false;
                foreach ($allowed as $candidate) {
                    if ($candidate !== '' && str_contains($lowerTarget, mb_strtolower($candidate))) {
                        $matchedAny = true;
                        break;
                    }
                }

                if (! $matchedAny) {
                    $findings[] = [
                        'id' => $item['id'],
                        'check' => TranslationQaCheck::TerminologyInconsistency,
                        'confidence' => TranslationQaConfidence::High,
                        'expected' => implode(' / ', $allowed),
                        'glossary_index' => $index,
                    ];
                }
            }
        }

        return [
            'findings' => $findings,
            'usage' => new AiTokenUsage(inputTokens: max(1, count($items) * 20), outputTokens: 0),
            'provider_request_id' => 'mock',
        ];
    }
}
