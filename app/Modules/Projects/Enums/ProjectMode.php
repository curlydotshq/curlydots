<?php

namespace App\Modules\Projects\Enums;

enum ProjectMode: int
{
    case Cdn = 1;
    case PullRequest = 2;

    /**
     * @return list<int>
     */
    public static function values(): array
    {
        return array_map(
            static fn (self $mode): int => $mode->value,
            self::cases(),
        );
    }
}
