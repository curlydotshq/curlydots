<?php

namespace App\Modules\Teams\Data;

use App\Models\Team;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class TeamInvitationTeamData extends Data
{
    public function __construct(
        public string $id,
        public string $name,
        public string $slug,
    ) {}

    public static function fromModel(Team $team): self
    {
        return new self(
            id: $team->public_id,
            name: $team->name,
            slug: $team->slug,
        );
    }
}
