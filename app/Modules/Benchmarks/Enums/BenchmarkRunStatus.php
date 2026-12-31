<?php

namespace App\Modules\Benchmarks\Enums;

enum BenchmarkRunStatus: string
{
    case Pending = 'pending';
    case Running = 'running';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function isActive(): bool
    {
        return $this === self::Pending || $this === self::Running;
    }
}
