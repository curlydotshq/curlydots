<?php

namespace App\Modules\Projects\Data;

use Spatie\LaravelData\Data;

class LanguageCatalogEntryData extends Data
{
    /** @var list<string> */
    public array $descriptions;

    /**
     * @param list<string> $descriptions
     */
    public function __construct(
        public string $tag,
        public string $name,
        array $descriptions,
        public string $search_text,
    ) {
        $this->descriptions = $descriptions;
    }
}
