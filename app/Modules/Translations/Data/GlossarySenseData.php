<?php

namespace App\Modules\Translations\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class GlossarySenseData extends Data
{
    public function __construct(
        public string $translation,
        public ?string $meaning,
    ) {}
}
