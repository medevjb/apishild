<?php

declare(strict_types=1);

namespace App\Domain\Telemetry;

use InvalidArgumentException;

/**
 * Latency percentiles from summed histogram bucket counts (DOMAIN_MODEL §7.3, API.md §15.5,
 * ADR-0017 §26): rank r = ceil(q × N), the first bucket whose cumulative count reaches r,
 * linear interpolation inside it. Below MIN_SAMPLES observations every percentile is null
 * with reason `insufficient_samples` (never 0).
 */
final class Percentiles
{
    public const MIN_SAMPLES = 100;

    public const QUANTILES = ['p50' => 0.50, 'p95' => 0.95, 'p99' => 0.99];

    /**
     * @param  list<int>  $counts  25 summed bucket counts
     * @return array{p50: array<string, int|float|string|null>, p95: array<string, int|float|string|null>, p99: array<string, int|float|string|null>} openapi `PercentileSet`
     */
    public static function compute(array $counts): array
    {
        if (count($counts) !== BucketBoundaries::BUCKETS) {
            throw new InvalidArgumentException('Expected '.BucketBoundaries::BUCKETS.' bucket counts.');
        }

        $total = array_sum($counts);
        $result = [];

        foreach (self::QUANTILES as $name => $q) {
            $result[$name] = $total < self::MIN_SAMPLES ? self::insufficient() : self::estimate($counts, $total, $q);
        }

        /** @var array{p50: array<string, int|float|string|null>, p95: array<string, int|float|string|null>, p99: array<string, int|float|string|null>} $result */
        return $result;
    }

    /**
     * @return array{value_ms: null, lower_ms: null, upper_ms: null, reason: string}
     */
    public static function insufficient(): array
    {
        return ['value_ms' => null, 'lower_ms' => null, 'upper_ms' => null, 'reason' => 'insufficient_samples'];
    }

    /**
     * @param  list<int>  $counts
     * @return array{value_ms: int|float, lower_ms: int|float, upper_ms: int|float|null, reason: null}
     */
    private static function estimate(array $counts, int $total, float $q): array
    {
        // Integer rank: ceil(q × N) without float error (q has two decimals).
        $rank = intdiv((int) round($q * 100) * $total + 99, 100);
        $cumulative = 0;

        foreach ($counts as $k => $count) {
            $previous = $cumulative;
            $cumulative += $count;

            if ($count === 0 || $cumulative < $rank) {
                continue;
            }

            $lower = BucketBoundaries::lowerUs($k);
            $upper = BucketBoundaries::upperUs($k);

            if ($upper === null) {
                return ['value_ms' => BucketBoundaries::ms($lower), 'lower_ms' => BucketBoundaries::ms($lower), 'upper_ms' => null, 'reason' => null];
            }

            $value = $lower + ($upper - $lower) * ($rank - $previous) / $count;

            return [
                'value_ms' => BucketBoundaries::ms((int) round($value, 0, PHP_ROUND_HALF_UP)),
                'lower_ms' => BucketBoundaries::ms($lower),
                'upper_ms' => BucketBoundaries::ms($upper),
                'reason' => null,
            ];
        }

        // Unreachable when sum(counts) = total ≥ rank.
        throw new InvalidArgumentException('Bucket counts do not add up.');
    }
}
