<?php

namespace App\Modules\AiUsage\Data;

use App\Modules\AiUsage\Enums\AiUsageFeature;

/**
 * Who and what a provider request is for, as written to the usage ledger.
 */
final readonly class AiUsageContext
{
    public function __construct(
        public ?int $teamId,
        public ?int $projectId = null,
        public ?int $translationKeyId = null,
        public ?string $languageCode = null,
        public AiUsageFeature $feature = AiUsageFeature::Translation,
        public ?string $spendKey = null,
    ) {}

    public function withSpendKey(?string $spendKey): self
    {
        return new self($this->teamId, $this->projectId, $this->translationKeyId, $this->languageCode, $this->feature, $spendKey);
    }
}
