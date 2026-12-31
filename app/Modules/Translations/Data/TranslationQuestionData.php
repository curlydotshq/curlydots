<?php

namespace App\Modules\Translations\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class TranslationQuestionData extends Data
{
    /** @var list<string> */
    public array $suggested_answers;

    /** @var list<TranslationQuestionKeyData> */
    public array $keys;

    /** @var list<string> */
    public array $kept_languages;

    /**
     * @param  list<string>  $suggested_answers
     * @param  list<TranslationQuestionKeyData>  $keys
     * @param  list<string>  $kept_languages  languages with a translation a person wrote, which an answer never changes
     * @param  int  $affected_translations  AI translations of the covered keys, which an answer renews with AI credit
     */
    public function __construct(
        public string $id,
        public string $term,
        public string $question,
        array $suggested_answers,
        public string $status,
        public ?string $answer,
        public ?string $answered_by,
        public ?string $answered_via,
        public ?string $answered_at,
        array $keys,
        array $kept_languages,
        public int $affected_translations,
    ) {
        $this->suggested_answers = $suggested_answers;
        $this->keys = $keys;
        $this->kept_languages = $kept_languages;
    }
}
