<?php

namespace App\Modules\Teams\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class TeamInvitationDecisionData extends Data
{
    public function __construct(
        public string $team_slug,
    ) {}
}
