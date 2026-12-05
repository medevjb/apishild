<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Destinations;

/**
 * Upstream destination rules (GATEWAY_CONTRACT §9), applied in order; the first failure
 * is the reason. Used at write time, at validate/publish/rollback and at render time
 * (fresh resolution every call, no cache).
 */
final class DestinationValidator
{
    /** Denied upstream ports (contract §9 check 2). */
    public const DENIED_PORTS = [22, 23, 25, 2375, 2376, 3000, 5432, 6379, 8000, 9901];

    public function __construct(
        private readonly DestinationPolicy $policy,
        private readonly DnsResolver $resolver,
    ) {}

    public function check(string $host, int $port): ?DestinationReason
    {
        // 1. Syntax (no normalisation: mixed case is an error, SSRF-07).
        if (! UpstreamHost::isValid($host)) {
            return DestinationReason::Syntax;
        }

        // 2. Port.
        if ($port < 1 || $port > 65535 || in_array($port, self::DENIED_PORTS, true)) {
            return DestinationReason::PortDenied;
        }

        $isIpv4 = UpstreamHost::isIpv4Literal($host);

        // 3. Internal names, and any single-label name that is not allowlisted.
        if (DestinationPolicy::isReservedName($host) || (! str_contains($host, '.') && ! $this->policy->isAllowlisted($host))) {
            return DestinationReason::InternalName;
        }

        // 4. Allowlisted hosts skip the address checks (demo upstreams are private).
        if (! $isIpv4 && $this->policy->isAllowlisted($host)) {
            return null;
        }

        // 5. Local mode: only allowlisted hosts.
        if (! $this->policy->allowPublic) {
            return DestinationReason::NotOnAllowlist;
        }

        // 6. IPv4 literal ranges.
        if ($isIpv4) {
            return IpRanges::isDenied($host) ? DestinationReason::IpDeniedRange : null;
        }

        // 7. Every A record must be public.
        try {
            $addresses = $this->resolver->resolveIpv4($host);
        } catch (DnsResolutionFailed) {
            return DestinationReason::Unresolvable;
        }

        if ($addresses === []) {
            return DestinationReason::Unresolvable;
        }

        foreach ($addresses as $address) {
            if (IpRanges::isDenied($address)) {
                return DestinationReason::ResolvesToDeniedRange;
            }
        }

        return null;
    }
}
