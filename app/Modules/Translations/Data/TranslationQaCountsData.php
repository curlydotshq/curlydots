<?php

namespace App\Modules\Translations\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Unresolved findings, of one language or, without one, of a whole project.
 */
#[TypeScript]
class TranslationQaCountsData extends Data
{
    public function __construct(
        public ?string $language,
        public int $errors,
        public int $warnings,
    ) {}
}
