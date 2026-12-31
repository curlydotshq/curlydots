<?php

namespace App\Modules\Teams\Data;

use Spatie\LaravelData\Resource;

class TeamUpdateResponseData extends Resource
{
    public function __construct(
        public TeamData $data,
        public string $message,
    ) {}
}
