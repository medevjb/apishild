<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Composition;

use App\Domain\Gateway\Rendering\CanonicalJson;
use App\Domain\Gateway\Rendering\ResourceNames;

/**
 * The gateway-wide documents built from the included environment fragments
 * (GATEWAY_CONTRACT §5.4). Immutable value.
 */
final readonly class Composition
{
    public const ROUTE_CONFIGURATION_TYPE = 'type.googleapis.com/envoy.config.route.v3.RouteConfiguration';

    /**
     * @param  list<array{environment_id: string, digest: string}>  $entries  sorted by environment_id
     * @param  array<string, array<string, mixed>>  $clusters  name => cluster, sorted by name
     * @param  list<array<string, mixed>>  $virtualHosts  sorted by name
     */
    public function __construct(
        public array $entries,
        public string $digest,
        public array $clusters,
        public array $virtualHosts,
    ) {}

    public function cdsBytes(): string
    {
        return self::cds(array_values($this->clusters), $this->digest);
    }

    public function rdsBytes(): string
    {
        return CanonicalJson::encode([
            'resources' => [[
                '@type' => self::ROUTE_CONFIGURATION_TYPE,
                'name' => ResourceNames::ROUTE_CONFIGURATION,
                'virtual_hosts' => $this->virtualHosts,
            ]],
            'version_info' => $this->digest,
        ]);
    }

    /**
     * Transitional CDS for a mixed change (contract §1.2): the union of the previous
     * clusters and this composition's (this definition wins for a name in both), with
     * version_info "t:" + this digest.
     *
     * @param  array<string, array<string, mixed>>  $previousClusters  name => cluster
     */
    public function transitionalCdsBytes(array $previousClusters): string
    {
        $union = array_replace($previousClusters, $this->clusters);
        ksort($union, SORT_STRING);

        return self::cds(array_values($union), 't:'.$this->digest);
    }

    /**
     * @return list<string>
     */
    public function clusterNames(): array
    {
        return array_map('strval', array_keys($this->clusters));
    }

    public function snapshotDigestFor(string $environmentId): ?string
    {
        foreach ($this->entries as $entry) {
            if ($entry['environment_id'] === $environmentId) {
                return $entry['digest'];
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $clusters
     */
    private static function cds(array $clusters, string $versionInfo): string
    {
        return CanonicalJson::encode(['resources' => $clusters, 'version_info' => $versionInfo]);
    }
}
