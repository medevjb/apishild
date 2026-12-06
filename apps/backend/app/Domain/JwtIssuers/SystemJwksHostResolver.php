<?php

declare(strict_types=1);

namespace App\Domain\JwtIssuers;

use App\Domain\Gateway\Destinations\DnsResolutionFailed;

/**
 * A + AAAA lookup through the system resolver configuration (dns_get_record). Like the
 * upstream resolver, PHP cannot bound the lookup itself; a lookup slower than the
 * timeout is treated as failed.
 */
final class SystemJwksHostResolver implements JwksHostResolver
{
    public function __construct(private readonly int $timeoutSeconds = 2) {}

    public function resolve(string $host): array
    {
        $started = hrtime(true);
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);

        if ((hrtime(true) - $started) / 1_000_000_000 > $this->timeoutSeconds) {
            throw new DnsResolutionFailed('DNS lookup timed out.');
        }

        if ($records === false) {
            throw new DnsResolutionFailed('DNS lookup failed.');
        }

        $addresses = [];

        foreach ($records as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;

            if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                $addresses[] = $ip;
            }
        }

        return array_values(array_unique($addresses));
    }
}
