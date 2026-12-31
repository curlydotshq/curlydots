<?php

namespace App\Modules\CliAuth\Data;

use App\Modules\CliAuth\Models\CliToken;
use Illuminate\Support\Str;
use Spatie\LaravelData\Data;

class CliTokenData extends Data
{
    public function __construct(
        public string $id,
        public string $type,
        public string $name,
        public string $secret_suffix,
        public string $created_by,
        public ?CliTokenTeamData $team,
        public ?CliTokenProjectData $project,
        public bool $is_deactivated,
        public ?string $last_used_at,
        public ?string $created_at,
    ) {}

    public static function fromModel(CliToken $token): self
    {
        return new self(
            id: $token->public_id,
            type: $token->type,
            name: $token->name,
            secret_suffix: Str::substr($token->secret_suffix, -4),
            created_by: $token->owner->name ?? '',
            team: $token->team
                ? new CliTokenTeamData(
                    id: $token->team->public_id,
                    name: $token->team->name,
                )
                : null,
            project: $token->project
                ? new CliTokenProjectData(
                    id: $token->project->public_id,
                    name: $token->project->name,
                )
                : null,
            is_deactivated: $token->deactivated_at !== null,
            last_used_at: $token->last_used_at?->toIso8601String(),
            created_at: $token->created_at?->toIso8601String(),
        );
    }
}
