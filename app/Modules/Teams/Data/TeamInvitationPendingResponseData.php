<?php

namespace App\Modules\Teams\Data;

use Spatie\LaravelData\Resource;

class TeamInvitationPendingResponseData extends Resource
{
    public function __construct(
        public ?TeamInvitationDetailData $data,
    ) {}
}
