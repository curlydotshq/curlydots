<?php

namespace App\Modules\Benchmarks\Enums;

enum BenchmarkResultStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function isTerminal(): bool
    {
        return ! in_array($this, [self::Pending, self::Processing], true);
    }
}
