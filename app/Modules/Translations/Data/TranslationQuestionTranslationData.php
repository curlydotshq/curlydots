<?php

namespace App\Modules\Translations\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The current translation of a key a question covers. effect is what the answer did to it:
 * pending (waits for its renewal), changed (from previous_value to answer_value; value may
 * have changed again since), unchanged (the AI confirmed the text), kept (a person wrote
 * it) or superseded (a newer answer applies). It is null while there is no answer.
 */
#[TypeScript]
class TranslationQuestionTranslationData extends Data
{
    public function __construct(
        public string $language_code,
        public string $value,
        public bool $is_ai_translation,
        public ?string $effect,
        public ?string $previous_value,
        public ?string $answer_value,
    ) {}
}
