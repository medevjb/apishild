<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Destinations;

/**
 * Uses the system resolver (getaddrinfo via gethostbynamel), which is what Envoy's
 * STRICT_DNS lookups see as well (resolv.conf and /etc/hosts). PHP cannot bound the
 * lookup itself; a lookup slower than the configured timeout is treated as failed
 * (`unresolvable`), so the contract's 2 s rule holds for the decision even though the
 * call may take longer to return. Known limitation, recorded here.
 */
final class SystemDnsResolver implements DnsResolver
{
    public function __construct(private readonly int $timeoutSeconds = 2) {}

    public function resolveIpv4(string $host): array
    {
        $started = hrtime(true);
        $addresses = gethostbynamel($host);
        $elapsedSeconds = (hrtime(true) - $started) / 1_000_000_000;

        if ($elapsedSeconds > $this->timeoutSeconds) {
            throw new DnsResolutionFailed('DNS lookup timed out.');
        }

        if ($addresses === false) {
            return [];
        }

        return array_values(array_filter(
            $addresses,
            static fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false,
        ));
    }
}
