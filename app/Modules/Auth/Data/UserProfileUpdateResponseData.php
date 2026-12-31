<?php

namespace App\Modules\Auth\Data;

use Spatie\LaravelData\Resource;

class UserProfileUpdateResponseData extends Resource
{
    public function __construct(
        public AuthenticatedUserData $data,
        public string $message,
    ) {}
}
