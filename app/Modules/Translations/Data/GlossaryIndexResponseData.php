<?php

namespace App\Modules\Translations\Data;

use Spatie\LaravelData\Resource;

class GlossaryIndexResponseData extends Resource
{
    /** @var array<int, GlossaryEntryData> */
    public array $data;

    /**
     * @param  array<int, GlossaryEntryData>  $data
     */
    public function __construct(
        array $data,
        public PaginationMetaData $meta,
    ) {
        $this->data = $data;
    }
}
