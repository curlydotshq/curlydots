<?php

namespace App\Modules\Projects\Data;

use Spatie\LaravelData\Resource;

class ProjectStoreResponseData extends Resource
{
    public function __construct(
        public ProjectData $data,
        public string $message,
    ) {}
}
