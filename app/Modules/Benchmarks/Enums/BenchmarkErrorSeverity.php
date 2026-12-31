<?php

namespace App\Modules\Benchmarks\Enums;

enum BenchmarkErrorSeverity: string
{
    case Minor = 'minor';
    case Major = 'major';
    case Critical = 'critical';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $severity): string => $severity->value, self::cases());
    }

    public function rank(): int
    {
        return match ($this) {
            self::Minor => 1,
            self::Major => 2,
            self::Critical => 3,
        };
    }

    /**
     * @param  iterable<self>  $severities
     */
    public static function highest(iterable $severities): ?self
    {
        $highest = null;

        foreach ($severities as $severity) {
            if ($highest === null || $severity->rank() > $highest->rank()) {
                $highest = $severity;
            }
        }

        return $highest;
    }
}
