<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Rendering;

use InvalidArgumentException;

/**
 * Canonical JSON (GATEWAY_CONTRACT §5.1): object keys sorted by byte value at every
 * level, no insignificant whitespace, `/` and non-ASCII unescaped, integers only. Output
 * is byte-identical to Python's json.dumps(o, sort_keys=True, separators=(',', ':'),
 * ensure_ascii=False) for these documents.
 */
final class CanonicalJson
{
    public static function encode(mixed $value): string
    {
        return json_encode(self::normalize($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private static function normalize(mixed $value): mixed
    {
        if (is_float($value)) {
            throw new InvalidArgumentException('Canonical JSON does not allow floats.');
        }

        if (! is_array($value)) {
            if ($value !== null && ! is_scalar($value)) {
                throw new InvalidArgumentException('Canonical JSON only encodes arrays and scalars.');
            }

            return $value;
        }

        if ($value !== [] && array_is_list($value)) {
            return array_map(self::normalize(...), $value);
        }

        if ($value === []) {
            // Lists may be empty; empty objects are never emitted (contract §5.1).
            return [];
        }

        $normalized = [];

        foreach ($value as $key => $item) {
            $normalized[(string) $key] = self::normalize($item);
        }

        ksort($normalized, SORT_STRING);

        return $normalized;
    }
}
