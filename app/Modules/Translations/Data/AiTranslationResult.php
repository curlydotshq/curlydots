<?php

namespace App\Modules\Translations\Data;

use App\Modules\AiUsage\Enums\AiProcessingMode;
use App\Modules\Translations\Models\TranslationKey;

/**
 * A translation the model returned, with what its prompt was built from.
 */
final readonly class AiTranslationResult
{
    public function __construct(
        public TranslationKey $translationKey,
        public string $sourceLanguage,
        public string $targetLanguage,
        public string $translatedValue,
        public int $targetVersion,
        public ?int $sourceValueId,
        public ?string $sourceContextHash,
        public ?int $answeredQuestionId,
        public ?AiTranslationQuestion $question,
        public AiProcessingMode $processingMode,
    ) {}
}
