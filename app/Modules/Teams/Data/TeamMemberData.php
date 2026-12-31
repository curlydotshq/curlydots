<?php

namespace App\Modules\Teams\Data;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class TeamMemberData extends Data
{
    public function __construct(
        public string $id,
        public string $name,
        public string $email,
        public string $role,
        public string $joined_at,
    ) {}

    public static function fromModel(User $user): self
    {
        $pivot = $user->getRelationValue('pivot');
        $role = '';
        $joinedAt = $user->created_at->toIso8601String();

        if ($pivot instanceof Model) {
            $role = (string) $pivot->getAttribute('role');
            $pivotCreatedAt = $pivot->getAttribute('created_at');
            if ($pivotCreatedAt instanceof Carbon) {
                $joinedAt = $pivotCreatedAt->toIso8601String();
            }
        }

        return new self(
            id: $user->public_id,
            name: $user->name,
            email: $user->email,
            role: $role,
            joined_at: $joinedAt,
        );
    }

    /**
     * @param  iterable<User>  $users
     * @return DataCollection<int, self>
     */
    public static function collect(mixed $users, ?string $into = null): DataCollection
    {
        $items = [];
        foreach ($users as $user) {
            $items[] = self::fromModel($user);
        }

        return new DataCollection(self::class, $items);
    }
}
