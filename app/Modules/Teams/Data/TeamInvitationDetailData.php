<?php

namespace App\Modules\Teams\Data;

use App\Modules\Teams\Models\TeamInvitation;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class TeamInvitationDetailData extends Data
{
    public function __construct(
        public string $id,
        public string $uuid,
        public string $email,
        public string $role,
        public string $token,
        public TeamInvitationTeamData $team,
        public TeamInvitationInviterData $inviter,
    ) {}

    public static function fromModel(TeamInvitation $invitation, string $token): self
    {
        return new self(
            id: (string) $invitation->id,
            uuid: $invitation->uuid,
            email: $invitation->email,
            role: $invitation->role,
            token: $token,
            team: TeamInvitationTeamData::fromModel($invitation->team),
            inviter: TeamInvitationInviterData::fromModel($invitation->inviter),
        );
    }
}
