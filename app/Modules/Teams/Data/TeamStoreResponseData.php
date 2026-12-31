<?php

namespace App\Modules\Teams\Data;

use Spatie\LaravelData\Resource;

class TeamStoreResponseData extends Resource
{
    public function __construct(
        public TeamData $data,
        public string $message,
    ) {}
}
