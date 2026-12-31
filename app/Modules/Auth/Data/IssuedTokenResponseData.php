<?php

namespace App\Modules\Auth\Data;

use Spatie\LaravelData\Resource;

class IssuedTokenResponseData extends Resource
{
    public function __construct(
        public string $token,
        public string $token_type,
    ) {}
}
