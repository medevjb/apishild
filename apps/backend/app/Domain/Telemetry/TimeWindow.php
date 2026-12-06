<?php

declare(strict_types=1);

namespace App\Domain\Telemetry;

use App\Http\Errors\ApiException;
use Carbon\CarbonImmutable;

/**
 * A half-open time window [from, to) in UTC (API.md §15.2). `from` must be before `to` and
 * the span must not exceed the endpoint's maximum, otherwise 422 invalid_time_range.
 */
final readonly class TimeWindow
{
    /** RFC 3339 with any offset; at most microsecond precision. */
    public const PATTERN = '/^\d{4}-\d{2}-\d{2}[Tt]\d{2}:\d{2}:\d{2}(\.\d{1,6})?([Zz]|[+-]\d{2}:\d{2})$/';

    public function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $to,
    ) {}

    /**
     * @throws ApiException invalid_time_range
     */
    public static function checked(CarbonImmutable $from, CarbonImmutable $to, int $maxDays, string $field = 'from'): self
    {
        if ($from->greaterThanOrEqualTo($to)) {
            throw ApiException::invalidTimeRange($field, '"from" must be before "to".', $maxDays);
        }

        if ($from->addDays($maxDays)->lessThan($to)) {
            throw ApiException::invalidTimeRange($field, "The time range must not exceed {$maxDays} days.", $maxDays);
        }

        return new self($from->utc(), $to->utc());
    }

    public static function parse(string $value): CarbonImmutable
    {
        return CarbonImmutable::parse($value)->utc();
    }

    /**
     * Microsecond-precision text, used in cursors and cursor fingerprints.
     */
    public static function exact(CarbonImmutable $value): string
    {
        return $value->utc()->format('Y-m-d\TH:i:s.u\Z');
    }

    public function seconds(): int
    {
        return (int) $this->from->diffInSeconds($this->to, true);
    }
}
