<?php

namespace App\Modules\Translations\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class GlossaryEntryData extends Data
{
    /** @var list<GlossarySenseData> */
    public array $senses;

    /**
     * @param  string  $origin  "user" once a person wrote or edited the entry, otherwise "generated"
     * @param  list<GlossarySenseData>  $senses
     */
    public function __construct(
        public string $source_language,
        public string $target_language,
        public string $term,
        public string $origin,
        array $senses,
    ) {
        $this->senses = $senses;
    }
}
