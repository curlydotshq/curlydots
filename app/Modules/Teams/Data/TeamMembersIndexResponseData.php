<?php

namespace App\Modules\Teams\Data;

use Spatie\LaravelData\Resource;

class TeamMembersIndexResponseData extends Resource
{
    /** @var array{members: array<int, TeamMemberData>, invitations: array<int, TeamInvitationData>} */
    public array $data;

    /**
     * @param  array{members: array<int, TeamMemberData>, invitations: array<int, TeamInvitationData>}  $data
     */
    public function __construct(array $data)
    {
        $this->data = $data;
    }
}
