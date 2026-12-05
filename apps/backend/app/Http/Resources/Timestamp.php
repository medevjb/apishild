<?php

declare(strict_types=1);

namespace App\Http\Resources;

use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * RFC 3339 UTC with millisecond precision and `Z` (ADR-0005).
 */
final class Timestamp
{
    public static function format(?DateTimeInterface $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return Carbon::instance($value)->utc()->format('Y-m-d\TH:i:s.v\Z');
    }
}
