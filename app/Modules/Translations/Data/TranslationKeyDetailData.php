<?php

namespace App\Modules\Translations\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class TranslationKeyDetailData extends Data
{
    /** @var list<string> */
    public array $languages;

    /** @var list<TranslationLanguageData> */
    public array $translations;

    /**
     * @param list<string> $languages
     * @param list<TranslationLanguageData> $translations
     */
    public function __construct(
        public string $id,
        public string $key,
        public int $languages_count,
        array $languages,
        public bool $has_context,
        public ?string $context,
        public ?string $created_at,
        array $translations,
    ) {
        $this->languages = $languages;
        $this->translations = $translations;
    }
}
