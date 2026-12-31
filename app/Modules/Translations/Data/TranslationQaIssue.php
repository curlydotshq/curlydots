<?php

namespace App\Modules\Translations\Data;

use App\Modules\Translations\Enums\TranslationQaCheck;
use App\Modules\Translations\Enums\TranslationQaConfidence;
use App\Modules\Translations\Enums\TranslationQaSeverity;

/**
 * One discrepancy between a source text and its translation. Severity, confidence and
 * repairability are independent: a lost trailing space is certain and yet nothing the
 * model can correct, because its output is trimmed.
 */
final readonly class TranslationQaIssue
{
    public function __construct(
        public TranslationQaCheck $check,
        public TranslationQaSeverity $severity,
        public TranslationQaConfidence $confidence,
        public bool $repairable,
        public ?string $expected = null,
        public ?string $actual = null,
    ) {}

    /**
     * Identifies the discrepancy across versions of the texts. What an AI check reports as
     * actual is its explanation, which is worded differently each time.
     */
    public function fingerprint(): string
    {
        return sha1((string) json_encode([$this->check->value, $this->expected, $this->check->isAiCheck() ? null : $this->actual], JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Whether it is certain and correctable enough to pay for a correction.
     */
    public function isAutoRepairable(): bool
    {
        return $this->repairable && $this->confidence === TranslationQaConfidence::High;
    }

    public function message(): string
    {
        return $this->check->message($this->expected, $this->actual);
    }
}
