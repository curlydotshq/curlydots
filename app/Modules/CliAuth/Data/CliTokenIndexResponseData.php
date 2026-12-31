<?php

namespace App\Modules\CliAuth\Data;

use Spatie\LaravelData\Resource;

class CliTokenIndexResponseData extends Resource
{
    /** @var array<int, CliTokenData> */
    public array $data;

    /**
     * @param  array<int, CliTokenData>  $data
     */
    public function __construct(array $data, public PaginationMetaData $meta)
    {
        $this->data = $data;
    }
}
