<?php

namespace App\Modules\Projects\Data;

use Spatie\LaravelData\Resource;

class ProjectReferenceData extends Resource
{
    public function __construct(
        public string $id,
        public string $name,
        public string $slug,
    ) {}
}
