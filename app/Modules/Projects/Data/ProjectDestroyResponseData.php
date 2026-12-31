<?php

namespace App\Modules\Projects\Data;

use Spatie\LaravelData\Resource;

class ProjectDestroyResponseData extends Resource
{
    public function __construct(
        public string $message,
    ) {}
}
