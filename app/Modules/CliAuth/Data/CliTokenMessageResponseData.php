<?php

namespace App\Modules\CliAuth\Data;

use Spatie\LaravelData\Resource;

class CliTokenMessageResponseData extends Resource
{
    public function __construct(
        public string $message,
    ) {}
}
