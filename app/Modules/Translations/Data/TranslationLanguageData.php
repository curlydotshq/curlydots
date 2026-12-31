<?php

namespace App\Modules\Translations\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class TranslationLanguageData extends Data
{
    /** @var list<TranslationValueHistoryData> */
    public array $value_history;

    /** @var list<TranslationQaFindingData> */
    public array $qa_findings;

    /**
     * @param  list<TranslationValueHistoryData>  $value_history
     * @param  list<TranslationQaFindingData>  $qa_findings
     */
    public function __construct(
        public string $language_code,
        public string $language_name,
        public string $value,
        public int $latest_version,
        public ?string $latest_created_at,
        public bool $latest_is_ai_translation,
        public ?string $updated_at,
        array $value_history,
        array $qa_findings = [],
    ) {
        $this->value_history = $value_history;
        $this->qa_findings = $qa_findings;
    }
}
