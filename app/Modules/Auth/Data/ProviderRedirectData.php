<?php

namespace App\Modules\Auth\Data;

use Spatie\LaravelData\Resource;

class ProviderRedirectData extends Resource
{
    public function __construct(
        public string $url,
    ) {}
}
