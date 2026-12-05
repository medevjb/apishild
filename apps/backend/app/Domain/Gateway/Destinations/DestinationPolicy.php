<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Destinations;

use InvalidArgumentException;

/**
 * Platform destination policy (GATEWAY_CONTRACT §9): an exact-hostname allowlist plus the
 * allow-public switch. Built from configuration only; refuses invalid allowlist entries
 * so a misconfiguration stops the app from booting.
 */
final readonly class DestinationPolicy
{
    /** Compose service names that are never upstreams (contract §9 check 3). */
    public const INTERNAL_NAMES = ['backend', 'horizon', 'scheduler', 'dashboard', 'postgres', 'redis', 'envoy', 'policy', 'localhost'];

    /** @var list<string> */
    public array $allowedHosts;

    /**
     * @param  list<string>  $allowedHosts
     */
    public function __construct(array $allowedHosts, public bool $allowPublic)
    {
        foreach ($allowedHosts as $host) {
            if (! UpstreamHost::isValid($host) || UpstreamHost::isIpv4Literal($host)) {
                throw new InvalidArgumentException('APISHIELD_UPSTREAM_ALLOWED_HOSTS contains an invalid hostname.');
            }

            if (self::isReservedName($host)) {
                throw new InvalidArgumentException('APISHIELD_UPSTREAM_ALLOWED_HOSTS contains an internal or reserved name.');
            }
        }

        $this->allowedHosts = array_values(array_unique($allowedHosts));
    }

    public function isAllowlisted(string $host): bool
    {
        return in_array($host, $this->allowedHosts, true);
    }

    /**
     * Reserved names regardless of the allowlist: localhost, *.localhost, *.local,
     * *.internal and the Compose service names.
     */
    public static function isReservedName(string $host): bool
    {
        if (in_array($host, self::INTERNAL_NAMES, true)) {
            return true;
        }

        foreach (['.localhost', '.local', '.internal'] as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }

        return false;
    }
}
