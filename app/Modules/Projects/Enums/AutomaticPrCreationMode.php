<?php

namespace App\Modules\Projects\Enums;

enum AutomaticPrCreationMode: string
{
    case Never = 'never';
    case MergeMainBranch = 'merge_main_branch';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(
            static fn (self $mode): string => $mode->value,
            self::cases(),
        );
    }
}
