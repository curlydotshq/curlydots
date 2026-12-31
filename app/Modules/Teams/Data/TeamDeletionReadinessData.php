<?php

namespace App\Modules\Teams\Data;

use App\Modules\Teams\Enums\TeamDeletionBlocker;
use Spatie\LaravelData\Resource;

class TeamDeletionReadinessData extends Resource
{
    /**
     * @param  list<array{code: string, message: string, page: string|null}>  $blockers
     */
    public function __construct(
        public bool $can_delete,
        /** @var list<array{code: string, message: string, page: string|null}> */
        public array $blockers,
    ) {}

    /**
     * @param  list<TeamDeletionBlocker>  $blockers
     */
    public static function fromBlockers(array $blockers): self
    {
        return new self(
            can_delete: $blockers === [],
            blockers: array_map(static fn (TeamDeletionBlocker $blocker): array => [
                'code' => $blocker->value,
                'message' => $blocker->message(),
                'page' => $blocker->page(),
            ], $blockers),
        );
    }
}
