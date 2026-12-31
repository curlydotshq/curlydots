<?php

namespace App\Modules\Teams\Data;

use Spatie\LaravelData\Resource;

class TeamInvitationShowResponseData extends Resource
{
    public function __construct(
        public TeamInvitationDetailData $data,
    ) {}
}
