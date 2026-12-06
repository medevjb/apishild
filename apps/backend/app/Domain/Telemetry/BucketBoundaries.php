<?php

declare(strict_types=1);

namespace App\Domain\Telemetry;

use InvalidArgumentException;

/**
 * Histogram bucket boundary set 1 (DOMAIN_MODEL §7.3, ADR-0017 §25). The same constant
 * lives in the Go receiver; the shared test vector (TEL-17, TEL-18) must give identical
 * bucket indexes in both codebases. A new set is a new CHECK value and a new ADR.
 */
final class BucketBoundaries
{
    public const VERSION = 1;

    /** Inclusive upper bounds in microseconds; index 24 is the overflow bucket. */
    public const UPPER_US = [
        250, 500, 1_000, 2_000, 3_000, 5_000, 7_500, 10_000, 15_000, 20_000, 30_000, 50_000,
        75_000, 100_000, 150_000, 200_000, 300_000, 500_000, 750_000, 1_000_000, 2_000_000,
        5_000_000, 10_000_000, 30_000_000,
    ];

    /** Bounded buckets plus the overflow bucket. */
    public const BUCKETS = 25;

    public const OVERFLOW = 24;

    /**
     * The smallest i with d ≤ upper[i], else the overflow bucket.
     */
    public static function indexOf(int $durationUs): int
    {
        foreach (self::UPPER_US as $i => $upper) {
            if ($durationUs <= $upper) {
                return $i;
            }
        }

        return self::OVERFLOW;
    }

    /**
     * Lower bound (µs, exclusive except for bucket 0) of bucket $index.
     */
    public static function lowerUs(int $index): int
    {
        if ($index < 0 || $index > self::OVERFLOW) {
            throw new InvalidArgumentException("No bucket {$index}.");
        }

        return $index === 0 ? 0 : self::UPPER_US[$index - 1];
    }

    /**
     * Upper bound (µs, inclusive) of bucket $index, null for the overflow bucket.
     */
    public static function upperUs(int $index): ?int
    {
        return self::UPPER_US[$index] ?? null;
    }

    /**
     * openapi `BoundarySet`.
     *
     * @return array{version: int, upper_bounds_ms: list<int|float>}
     */
    public static function describe(): array
    {
        return [
            'version' => self::VERSION,
            'upper_bounds_ms' => array_map(static fn (int $us): int|float => self::ms($us), self::UPPER_US),
        ];
    }

    /**
     * µs → ms with µs precision, as an int when whole (`1000` → `1`, `250` → `0.25`).
     */
    public static function ms(int $us): int|float
    {
        return $us % 1000 === 0 ? intdiv($us, 1000) : $us / 1000;
    }
}
