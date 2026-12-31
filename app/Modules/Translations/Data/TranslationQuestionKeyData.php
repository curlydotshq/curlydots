<?php

namespace App\Modules\Translations\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class TranslationQuestionKeyData extends Data
{
    /** @var list<TranslationQuestionTranslationData> */
    public array $translations;

    /**
     * @param  list<TranslationQuestionTranslationData>  $translations
     */
    public function __construct(
        public string $id,
        public string $key,
        public string $source_value,
        public ?string $context,
        array $translations,
    ) {
        $this->translations = $translations;
    }
}
