<?php

namespace App\Modules\Benchmarks\Enums;

enum BenchmarkVerdict: string
{
    case Acceptable = 'acceptable';
    case Minor = 'minor';
    case Major = 'major';
    case Critical = 'critical';
    case NeedsContext = 'needs_context';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $verdict): string => $verdict->value, self::cases());
    }

    public static function fromSeverity(?BenchmarkErrorSeverity $severity): self
    {
        return match ($severity) {
            null => self::Acceptable,
            BenchmarkErrorSeverity::Minor => self::Minor,
            BenchmarkErrorSeverity::Major => self::Major,
            BenchmarkErrorSeverity::Critical => self::Critical,
        };
    }

    public function isMajorOrCritical(): bool
    {
        return $this === self::Major || $this === self::Critical;
    }
}
