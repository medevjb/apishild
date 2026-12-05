<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Rendering;

/**
 * proto3 JSON duration from milliseconds (GATEWAY_CONTRACT §5.1):
 * 2000 → "2s", 1500 → "1.500s", 250 → "0.250s".
 */
final class Duration
{
    public static function fromMilliseconds(int $ms): string
    {
        if ($ms % 1000 === 0) {
            return intdiv($ms, 1000).'s';
        }

        return sprintf('%d.%03ds', intdiv($ms, 1000), $ms % 1000);
    }
}
