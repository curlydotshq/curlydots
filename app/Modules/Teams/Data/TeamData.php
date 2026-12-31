<?php

namespace App\Modules\Teams\Data;

use App\Models\Team;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\Optional;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class TeamData extends Data
{
    public function __construct(
        public string $id,
        public string $name,
        public string $slug,
        public string|Optional $role,
        public string $created_at,
    ) {}

    public static function fromModel(Team $team): self
    {
        return new self(
            id: $team->public_id,
            name: $team->name,
            slug: $team->slug,
            role: $team->pivot->role ?? Optional::create(),
            created_at: $team->created_at->toIso8601String(),
        );
    }

    /**
     * @param  iterable<Team>  $teams
     * @return DataCollection<int, self>
     */
    public static function collect(mixed $teams, ?string $into = null): DataCollection
    {
        $items = [];
        foreach ($teams as $team) {
            $items[] = self::fromModel($team);
        }

        return new DataCollection(self::class, $items);
    }
}
