<?php

namespace App\Modules\Translations\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class TranslationValueHistoryData extends Data
{
    public function __construct(
        public int $version,
        public ?string $created_at,
        public string $value,
        public bool $is_ai_translation,
    ) {}
}
