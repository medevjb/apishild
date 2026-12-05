<?php

declare(strict_types=1);

namespace App\Models\Concerns;

/**
 * Persist timestamps into timestamptz(6) columns with microseconds and an explicit
 * UTC offset (ADR-0005).
 */
trait UsesMicrosecondTimestamps
{
    public function getDateFormat(): string
    {
        return 'Y-m-d H:i:s.uP';
    }
}
