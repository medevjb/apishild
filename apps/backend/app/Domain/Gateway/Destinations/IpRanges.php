<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Destinations;

/**
 * Non-public address ranges (GATEWAY_CONTRACT §9 check 6, THREAT_MODEL SSRF-01). IPv6 is
 * covered as well, including IPv4-mapped, IPv4-compatible, NAT64 and 6to4 forms (their
 * embedded IPv4 address is checked against the IPv4 list). Upstream literals can only be
 * IPv4 (the host grammar rejects IPv6), but resolvers may return anything.
 */
final class IpRanges
{
    /** @var list<string> */
    public const DENIED_IPV4 = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24',
        '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4', '255.255.255.255/32',
    ];

    /** @var list<string> */
    public const DENIED_IPV6 = [
        '::/128', '::1/128', '100::/64', '2001::/23', '2001:db8::/32', 'fc00::/7', 'fe80::/10',
        'fec0::/10', 'ff00::/8',
    ];

    /**
     * True when the address is not a public unicast address (or is not an IP at all).
     */
    public static function isDenied(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return self::inAny(self::packed($ip), self::DENIED_IPV4);
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return true;
        }

        $packed = self::packed($ip);

        if (self::inAny($packed, self::DENIED_IPV6)) {
            return true;
        }

        // Forms that embed an IPv4 address: ::ffff:a.b.c.d (mapped), ::a.b.c.d
        // (compatible), 64:ff9b::/96 (NAT64) → last 32 bits; 2002::/16 (6to4) → bits 16–47.
        $embedded = [];

        if (self::in($packed, '::ffff:0:0/96') || self::in($packed, '::/96') || self::in($packed, '64:ff9b::/96') || self::in($packed, '64:ff9b:1::/48')) {
            $embedded[] = substr($packed, 12, 4);
        }

        if (self::in($packed, '2002::/16')) {
            $embedded[] = substr($packed, 2, 4);
        }

        foreach ($embedded as $v4) {
            $text = inet_ntop($v4);

            if ($text === false || self::isDenied($text)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $cidrs
     */
    private static function inAny(string $packed, array $cidrs): bool
    {
        foreach ($cidrs as $cidr) {
            if (self::in($packed, $cidr)) {
                return true;
            }
        }

        return false;
    }

    private static function in(string $packed, string $cidr): bool
    {
        [$network, $bits] = explode('/', $cidr);
        $net = self::packed($network);

        if (strlen($net) !== strlen($packed)) {
            return false;
        }

        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);

        if (strncmp($packed, $net, $bytes) !== 0) {
            return false;
        }

        $rest = $bits % 8;

        if ($rest === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($packed[$bytes]) & $mask) === (ord($net[$bytes]) & $mask);
    }

    private static function packed(string $ip): string
    {
        $packed = inet_pton($ip);

        return $packed === false ? '' : $packed;
    }
}
