<?php

namespace App\Modules\CliAuth\Data;

use Spatie\LaravelData\Data;

class CliTokenTeamData extends Data
{
    public function __construct(
        public string $id,
        public string $name,
    ) {}
}
