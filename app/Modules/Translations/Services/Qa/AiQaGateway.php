<?php

namespace App\Modules\Translations\Services\Qa;

use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\AiUsage\Data\AiTokenUsage;
use App\Modules\Translations\Enums\TranslationQaCheck;
use App\Modules\Translations\Enums\TranslationQaConfidence;

interface AiQaGateway
{
    /**
     * Evaluates a batch of (source, target) translation pairs for high-impact quality issues.
     * What it finds of a check the provider has a judge for is only a suspicion, see AiQaJudge.
     *
     * @param  list<array{id: string, key: string, source: string, target: string, glossary_terms: list<array{term: string, translations: list<string>, meaning: ?string, meanings?: list<?string>, used?: list<string>}>, code_context?: string}>  $items
     * @param  array{source_language: string, target_language: string, source_language_name: string, target_language_name: string, project_context: ?string, language_rules: ?string}  $context
     * @return array{
     *     findings: list<array{id: string, check: TranslationQaCheck, confidence: TranslationQaConfidence, expected: ?string, glossary_index?: int}>,
     *     usage: AiTokenUsage,
     *     provider_request_id: ?string,
     * }
     */
    public function evaluate(AiProviderCredentials $credentials, array $items, array $context, int $timeoutSeconds): array;
}
