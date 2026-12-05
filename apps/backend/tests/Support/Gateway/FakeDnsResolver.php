<?php

declare(strict_types=1);

namespace Tests\Support\Gateway;

use App\Domain\Gateway\Destinations\DnsResolutionFailed;
use App\Domain\Gateway\Destinations\DnsResolver;

/**
 * In-process DNS: host => A records, or a failure. Unknown hosts are NXDOMAIN ([]).
 * Records every lookup so tests can prove render-time re-resolution (no cache).
 */
final class FakeDnsResolver implements DnsResolver
{
    /** @var array<string, list<string>|DnsResolutionFailed> */
    private array $records = [];

    /** @var list<string> */
    public array $lookups = [];

    /**
     * @param  list<string>  $addresses
     */
    public function set(string $host, array $addresses): self
    {
        $this->records[$host] = $addresses;

        return $this;
    }

    public function fail(string $host): self
    {
        $this->records[$host] = new DnsResolutionFailed('SERVFAIL');

        return $this;
    }

    public function resolveIpv4(string $host): array
    {
        $this->lookups[] = $host;
        $record = $this->records[$host] ?? [];

        if ($record instanceof DnsResolutionFailed) {
            throw $record;
        }

        return $record;
    }
}
