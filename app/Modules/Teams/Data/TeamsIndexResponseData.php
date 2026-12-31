<?php

namespace App\Modules\Teams\Data;

use Spatie\LaravelData\Resource;

class TeamsIndexResponseData extends Resource
{
    /** @var array<int, TeamData> */
    public array $data;

    /**
     * @param array<int, TeamData> $data
     */
    public function __construct(array $data)
    {
        $this->data = $data;
    }
}
