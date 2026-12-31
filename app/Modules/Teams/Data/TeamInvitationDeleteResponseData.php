<?php

namespace App\Modules\Teams\Data;

use Spatie\LaravelData\Resource;

class TeamInvitationDeleteResponseData extends Resource
{
    /** @var array{invitation_id: string} */
    public array $data;

    /** @param array{invitation_id: string} $data */
    public function __construct(array $data, public string $message)
    {
        $this->data = $data;
    }
}
