<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Destinations;

/**
 * Resolves a hostname to its IPv4 (A) addresses. AAAA is ignored because clusters are
 * V4_ONLY (GATEWAY_CONTRACT §9 check 7). Implementations never cache.
 */
interface DnsResolver
{
    /**
     * @return list<string> IPv4 addresses; an empty list means NXDOMAIN / no records
     *
     * @throws DnsResolutionFailed on SERVFAIL or timeout
     */
    public function resolveIpv4(string $host): array;
}
