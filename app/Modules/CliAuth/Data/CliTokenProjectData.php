<?php

namespace App\Modules\CliAuth\Data;

use Spatie\LaravelData\Data;

class CliTokenProjectData extends Data
{
    public function __construct(
        public string $id,
        public string $name,
    ) {}
}
