<?php

declare(strict_types=1);

namespace App\Domain\Telemetry;

use App\Http\Errors\ApiException;
use App\Http\Errors\ErrorCatalog;
use Carbon\CarbonImmutable;

/**
 * A metrics window aligned to its granularity (API.md §15.5): UTC multiples of the step,
 * `from` floored and `to` ceiled; at most 1,440 points.
 */
final readonly class MetricsWindow
{
    public const GRANULARITIES = ['1m' => 60, '5m' => 300, '1h' => 3600, '1d' => 86400];

    public const MAX_POINTS = 1440;

    public function __construct(
        public TimeWindow $requested,
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public string $granularity,
        public int $step,
    ) {}

    /**
     * @throws ApiException too_many_points
     */
    public static function resolve(TimeWindow $requested, ?string $granularity): self
    {
        $granularity ??= self::defaultGranularity($requested->seconds());
        $step = self::GRANULARITIES[$granularity];

        $fromTs = $requested->from->getTimestamp();
        $toTs = $requested->to->getTimestamp() + ((int) $requested->to->format('u') > 0 ? 1 : 0);
        $alignedFrom = intdiv($fromTs, $step) * $step;
        $alignedTo = intdiv($toTs + $step - 1, $step) * $step;
        $points = intdiv($alignedTo - $alignedFrom, $step);

        if ($points > self::MAX_POINTS) {
            throw new ApiException(
                422,
                'too_many_points',
                ErrorCatalog::message('too_many_points'),
                ['points' => $points, 'max' => self::MAX_POINTS],
                ['granularity' => ["The window has {$points} points at this granularity; the maximum is ".self::MAX_POINTS.'.']],
            );
        }

        return new self(
            $requested,
            CarbonImmutable::createFromTimestampUTC($alignedFrom),
            CarbonImmutable::createFromTimestampUTC($alignedTo),
            $granularity,
            $step,
        );
    }

    /**
     * ≤ 1 h → 1m, ≤ 24 h → 5m, ≤ 7 d → 1h, else 1d.
     */
    public static function defaultGranularity(int $seconds): string
    {
        return match (true) {
            $seconds <= 3600 => '1m',
            $seconds <= 86400 => '5m',
            $seconds <= 604800 => '1h',
            default => '1d',
        };
    }

    public function points(): int
    {
        return intdiv($this->to->getTimestamp() - $this->from->getTimestamp(), $this->step);
    }

    public function window(): TimeWindow
    {
        return new TimeWindow($this->from, $this->to);
    }
}
