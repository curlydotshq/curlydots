<?php

namespace App\Modules\Translations\Data;

use App\Modules\Translations\Models\TranslationQaFinding;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class TranslationQaFindingData extends Data
{
    public function __construct(
        public string $id,
        public string $check,
        public string $severity,
        public string $confidence,
        public string $message,
        public bool $was_correction_attempted,
        public bool $is_dismissed,
        public int $source_version,
        public int $target_version,
        public ?GlossaryEntryData $glossary_entry,
    ) {}

    public static function fromModel(TranslationQaFinding $finding, ?GlossaryEntryData $glossaryEntry): self
    {
        return new self(
            id: $finding->public_id,
            check: $finding->check_type->value,
            severity: $finding->severity->value,
            confidence: $finding->confidence->value,
            message: $finding->check_type->message($finding->expected, $finding->actual),
            was_correction_attempted: $finding->repair_attempted_at !== null,
            is_dismissed: $finding->isDismissed(),
            source_version: (int) $finding->sourceValue->version,
            target_version: (int) $finding->targetValue->version,
            glossary_entry: $glossaryEntry,
        );
    }
}
