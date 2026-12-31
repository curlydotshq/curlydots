<?php

namespace App\Modules\Auth\Data;

use Spatie\LaravelData\Resource;

class UserPasswordUpdateResponseData extends Resource
{
    public function __construct(
        public string $message,
    ) {}
}
