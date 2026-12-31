<?php

namespace App\Modules\Projects\Data;

use Spatie\LaravelData\Data;

class ProjectOutputTransformerTemplatesData extends Data
{
    public function __construct(
        public string $pull_request,
    ) {
    }
}
