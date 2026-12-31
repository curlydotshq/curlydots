<?php

namespace App\Modules\Teams\Data;

use Spatie\LaravelData\Resource;

class TeamMemberUpdateRoleResponseData extends Resource
{
    public function __construct(
        public TeamMemberData $data,
        public string $message,
    ) {}
}
