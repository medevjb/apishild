<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Destinations;

/**
 * Upstream host grammar (GATEWAY_CONTRACT §9 check 1, openapi `UpstreamHost`): a
 * lower-case RFC 1123 hostname (labels 1–63, total ≤ 253, no trailing dot) or a
 * canonical dotted-quad IPv4 literal. When a dotted host's last label is all digits it
 * must be exactly four decimal octets 0–255 without leading zeros, so `127.1`,
 * `0177.0.0.1` and `0x7f.1` are rejected. A single numeric label (`2130706433`) is
 * syntactically a name and is refused later as an internal (single-label) name.
 */
final class UpstreamHost
{
    public const PATTERN = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/D';

    private const OCTET = '(25[0-5]|2[0-4][0-9]|1[0-9][0-9]|[1-9][0-9]|[0-9])';

    public static function isValid(string $host): bool
    {
        if ($host === '' || strlen($host) > 253 || preg_match(self::PATTERN, $host) !== 1) {
            return false;
        }

        if (! str_contains($host, '.')) {
            return true;
        }

        $labels = explode('.', $host);

        if (ctype_digit((string) end($labels))) {
            return self::isIpv4Literal($host);
        }

        return true;
    }

    public static function isIpv4Literal(string $host): bool
    {
        $octet = self::OCTET;

        return preg_match("/^{$octet}\\.{$octet}\\.{$octet}\\.{$octet}$/D", $host) === 1;
    }
}
