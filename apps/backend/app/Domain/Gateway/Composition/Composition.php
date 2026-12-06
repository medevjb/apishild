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

    public const EXTENSION_CONFIG_TYPE = 'type.googleapis.com/envoy.config.core.v3.TypedExtensionConfig';

    public const JWT_AUTHENTICATION_TYPE = 'type.googleapis.com/envoy.extensions.filters.http.jwt_authn.v3.JwtAuthentication';

    public const JWT_FILTER_NAME = 'envoy.filters.http.jwt_authn';

    /**
     * @param  list<array{environment_id: string, digest: string}>  $entries  sorted by environment_id
     * @param  array<string, array<string, mixed>>  $clusters  name => cluster, sorted by name
     * @param  list<array<string, mixed>>  $virtualHosts  sorted by name
     * @param  array<string, array<string, mixed>>  $providers  JWT provider name => JwtProvider, sorted by name
     */
    public function __construct(
        public array $entries,
        public string $digest,
        public array $clusters,
        public array $virtualHosts,
        public array $providers = [],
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
     * The ECDS document `jwt.json` (contract §13.3): one TypedExtensionConfig for the
     * jwt_authn filter with every provider and a requirement of the same name each.
     */
    public function jwtBytes(): string
    {
        return self::jwt($this->providers, $this->digest);
    }

    /**
     * Union JWT document for a mixed provider change: previous providers plus this
     * composition's (this definition wins), version_info "t:" + digest.
     *
     * @param  array<string, array<string, mixed>>  $previousProviders
     */
    public function transitionalJwtBytes(array $previousProviders): string
    {
        $union = array_replace($previousProviders, $this->providers);
        ksort($union, SORT_STRING);

        return self::jwt($union, 't:'.$this->digest);
    }

    /**
     * @return list<string>
     */
    public function providerNames(): array
    {
        return array_map('strval', array_keys($this->providers));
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

    /**
     * @param  array<string, array<string, mixed>>  $providers
     */
    private static function jwt(array $providers, string $versionInfo): string
    {
        $config = ['@type' => self::JWT_AUTHENTICATION_TYPE];

        if ($providers !== []) {
            $config['providers'] = $providers;
            $config['requirement_map'] = [];

            foreach (array_keys($providers) as $name) {
                $config['requirement_map'][(string) $name] = ['provider_name' => (string) $name];
            }
        }

        return CanonicalJson::encode([
            'resources' => [[
                '@type' => self::EXTENSION_CONFIG_TYPE,
                'name' => self::JWT_FILTER_NAME,
                'typed_config' => $config,
            ]],
            'version_info' => $versionInfo,
        ]);
    }
}
