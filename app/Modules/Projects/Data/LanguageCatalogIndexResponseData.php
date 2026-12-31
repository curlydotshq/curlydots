<?php

namespace App\Modules\Projects\Data;

use Spatie\LaravelData\Resource;

class LanguageCatalogIndexResponseData extends Resource
{
    /** @var list<LanguageCatalogEntryData> */
    public array $data;

    /**
     * @param list<LanguageCatalogEntryData> $data
     */
    public function __construct(
        array $data,
    ) {
        $this->data = $data;
    }
}
