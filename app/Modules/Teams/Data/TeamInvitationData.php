<?php

namespace App\Modules\Teams\Data;

use App\Modules\Teams\Models\TeamInvitation;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class TeamInvitationData extends Data
{
    public function __construct(
        public string $id,
        public string $uuid,
        public string $email,
        public string $role,
        public string $invited_by,
        public string $invited_at,
    ) {}

    public static function fromModel(TeamInvitation $invitation): self
    {
        return new self(
            id: (string) $invitation->id,
            uuid: $invitation->uuid,
            email: $invitation->email,
            role: $invitation->role,
            invited_by: $invitation->inviter->name,
            invited_at: $invitation->created_at?->toIso8601String() ?? '',
        );
    }

    /**
     * @param  iterable<TeamInvitation>  $invitations
     * @return DataCollection<int, self>
     */
    public static function collect(mixed $invitations, ?string $into = null): DataCollection
    {
        $items = [];
        foreach ($invitations as $invitation) {
            $items[] = self::fromModel($invitation);
        }

        return new DataCollection(self::class, $items);
    }
}
