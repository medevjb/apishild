<?php

declare(strict_types=1);

namespace App\Domain\Policies;

/**
 * Canonical CIDR rules (GATEWAY_CONTRACT §13.4.9): explicit prefix length, IPv4 dotted
 * decimal without leading zeros, IPv6 in RFC 5952 text, no host bits, no IPv4-mapped or
 * IPv4-compatible IPv6. Formatting is done here, not by inet_ntop, so the canonical text
 * does not depend on the platform's C library.
 */
final readonly class Cidr
{
    private function __construct(
        public string $input,
        public ?string $canonical,
        public bool $valid,
    ) {}

    public function isCanonical(): bool
    {
        return $this->valid && $this->canonical === $this->input;
    }

    /**
     * Parses any string. `valid` is false when the text is not an IP address or CIDR at
     * all; `canonical` is null when no canonical form exists (mapped addresses).
     */
    public static function parse(string $input): self
    {
        if (strlen($input) > 64) {
            return new self($input, null, false);
        }

        $parts = explode('/', $input);

        if (count($parts) > 2) {
            return new self($input, null, false);
        }

        $address = $parts[0];
        $lengthText = $parts[1] ?? null;

        if (preg_match('/^[0-9A-Fa-f:.]+\z/', $address) !== 1) {
            return new self($input, null, false);
        }

        $isV6 = str_contains($address, ':');

        $bytes = $isV6 ? self::parseV6($address) : self::parseV4($address);

        if ($bytes === null) {
            return new self($input, null, false);
        }

        $bits = strlen($bytes) * 8;

        if ($lengthText === null) {
            $length = $bits;
        } elseif (preg_match('/^[0-9]{1,3}\z/', $lengthText) === 1 && (int) $lengthText <= $bits) {
            $length = (int) $lengthText;
        } else {
            return new self($input, null, false);
        }

        if ($isV6 && self::isMappedOrCompatible($bytes)) {
            return new self($input, null, true);
        }

        $network = self::mask($bytes, $length);
        $canonical = ($isV6 ? self::formatV6($network) : self::formatV4($network)).'/'.$length;

        return new self($input, $canonical, true);
    }

    /**
     * Address and prefix length of a canonical CIDR (for rendering).
     *
     * @return array{0: string, 1: int}
     */
    public static function split(string $canonical): array
    {
        [$address, $length] = explode('/', $canonical, 2);

        return [$address, (int) $length];
    }

    private static function parseV4(string $address): ?string
    {
        $octets = explode('.', $address);

        if (count($octets) !== 4) {
            return null;
        }

        $bytes = '';

        foreach ($octets as $octet) {
            if (preg_match('/^[0-9]{1,3}\z/', $octet) !== 1 || (int) $octet > 255) {
                return null;
            }

            $bytes .= chr((int) $octet);
        }

        return $bytes;
    }

    private static function parseV6(string $address): ?string
    {
        if (str_contains($address, '.')) {
            // Embedded dotted quad (::ffff:1.2.3.4, ::1.2.3.4): only the mapped/compatible
            // forms use it, and both are rejected; parse to report them precisely.
            $lastColon = strrpos($address, ':');
            $v4 = self::parseV4(substr($address, $lastColon + 1));

            if ($v4 === null) {
                return null;
            }

            $hex = bin2hex($v4);
            $address = substr($address, 0, $lastColon + 1).substr($hex, 0, 4).':'.substr($hex, 4, 4);
        }

        if (substr_count($address, '::') > 1) {
            return null;
        }

        if (str_contains($address, '::')) {
            [$head, $tail] = explode('::', $address, 2);
            $headGroups = $head === '' ? [] : explode(':', $head);
            $tailGroups = $tail === '' ? [] : explode(':', $tail);
            $missing = 8 - count($headGroups) - count($tailGroups);

            if ($missing < 1) {
                return null;
            }

            $groups = [...$headGroups, ...array_fill(0, $missing, '0'), ...$tailGroups];
        } else {
            $groups = explode(':', $address);
        }

        if (count($groups) !== 8) {
            return null;
        }

        $bytes = '';

        foreach ($groups as $group) {
            if (preg_match('/^[0-9A-Fa-f]{1,4}\z/', $group) !== 1) {
                return null;
            }

            $bytes .= pack('n', hexdec($group));
        }

        return $bytes;
    }

    private static function isMappedOrCompatible(string $bytes): bool
    {
        $prefix = substr($bytes, 0, 10);

        if ($prefix !== str_repeat("\0", 10)) {
            return false;
        }

        $marker = substr($bytes, 10, 2);

        if ($marker === "\xff\xff") {
            return true;    // ::ffff:0:0/96
        }

        // IPv4-compatible ::a.b.c.d (deprecated): the last 32 bits form an address other
        // than :: and ::1.
        return $marker === "\0\0" && ord($bytes[12]) !== 0;
    }

    private static function mask(string $bytes, int $length): string
    {
        $out = '';

        for ($i = 0, $n = strlen($bytes); $i < $n; $i++) {
            $keep = max(0, min(8, $length - $i * 8));
            $mask = $keep === 0 ? 0 : (0xFF << (8 - $keep)) & 0xFF;
            $out .= chr(ord($bytes[$i]) & $mask);
        }

        return $out;
    }

    private static function formatV4(string $bytes): string
    {
        return implode('.', array_map('ord', str_split($bytes)));
    }

    /**
     * RFC 5952: lower-case, no leading zeros, the longest run (≥ 2) of zero groups
     * compressed, the first one on a tie.
     */
    private static function formatV6(string $bytes): string
    {
        /** @var array<int, int> $groups */
        $groups = array_values((array) unpack('n8', $bytes));

        $bestStart = -1;
        $bestLength = 0;

        for ($i = 0; $i < 8;) {
            if ($groups[$i] !== 0) {
                $i++;

                continue;
            }

            $start = $i;

            while ($i < 8 && $groups[$i] === 0) {
                $i++;
            }

            if ($i - $start > $bestLength) {
                $bestStart = $start;
                $bestLength = $i - $start;
            }
        }

        $hex = array_map(static fn (int $g): string => dechex($g), $groups);

        if ($bestLength < 2) {
            return implode(':', $hex);
        }

        $head = implode(':', array_slice($hex, 0, $bestStart));
        $tail = implode(':', array_slice($hex, $bestStart + $bestLength));

        return $head.'::'.$tail;
    }
}
