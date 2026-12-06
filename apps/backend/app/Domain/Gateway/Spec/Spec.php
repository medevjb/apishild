<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Spec;

/**
 * Domain-level configuration snapshot, schema_version 2 (DOMAIN_MODEL §6.10; v1 is §5.5).
 * Services, routes, issuers and policies sorted by id, targets by (host, port), methods
 * alphabetically, policy_ids sorted. Contains no Envoy structure, no descriptions and no
 * consumer or key material.
 *
 * @phpstan-type TargetArray array{host: string, port: int, weight: int}
 * @phpstan-type HealthCheckArray array{path: string, interval_seconds: int, timeout_ms: int, healthy_threshold: int, unhealthy_threshold: int}
 * @phpstan-type RetriesArray array{num_retries: int, per_try_timeout_ms: int}
 * @phpstan-type ServiceArray array{id: string, name: string, protocol: string, connect_timeout_ms: int, request_timeout_ms: int, health_check: HealthCheckArray|null, targets: list<TargetArray>}
 * @phpstan-type RouteArray array{id: string, name: string, service_id: string, methods: list<string>, path_match: string, path: string, priority: int, prefix_rewrite: string|null, auth: string, jwt_issuer_id: string|null, policy_ids: list<string>, retries: RetriesArray|null}
 * @phpstan-type JwkArray array<string, string>
 * @phpstan-type JwtIssuerArray array{id: string, name: string, issuer: string, audiences: list<string>, algorithms: list<string>, clock_skew_seconds: int, jwks: array{keys: list<JwkArray>}, jwks_digest: string}
 * @phpstan-type PolicyArray array{id: string, name: string, type: string, config: array<string, mixed>}
 * @phpstan-type SpecArray array{schema_version: int, environment: array{id: string, hostname: string}, services: list<ServiceArray>, routes: list<RouteArray>, jwt_issuers: list<JwtIssuerArray>, policies: list<PolicyArray>}
 */
final class Spec
{
    public const SCHEMA_VERSION = 2;

    public const METHOD_ORDER = ['DELETE', 'GET', 'HEAD', 'OPTIONS', 'PATCH', 'POST', 'PUT'];

    /** Methods a route with retries may have (DOMAIN_MODEL §6.7). */
    public const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    /**
     * @return SpecArray
     */
    public static function empty(string $environmentId, string $hostname): array
    {
        return [
            'schema_version' => self::SCHEMA_VERSION,
            'environment' => ['id' => $environmentId, 'hostname' => $hostname],
            'services' => [],
            'routes' => [],
            'jwt_issuers' => [],
            'policies' => [],
        ];
    }

    /**
     * Upgrades a schema_version 1 spec to 2 with the documented defaults (DOMAIN_MODEL
     * §6.10): no health checks, auth none, no policies, no retries, no issuers. Specs that
     * are already version 2 (or malformed) are returned unchanged; SpecShape decides.
     *
     * @param  array<mixed>  $spec
     * @return array<mixed>
     */
    public static function upgrade(array $spec): array
    {
        if (($spec['schema_version'] ?? null) !== 1) {
            return $spec;
        }

        $spec['schema_version'] = self::SCHEMA_VERSION;

        foreach (is_array($spec['services'] ?? null) ? $spec['services'] : [] as $i => $service) {
            if (is_array($service) && ! array_key_exists('health_check', $service)) {
                $spec['services'][$i]['health_check'] = null;
            }
        }

        foreach (is_array($spec['routes'] ?? null) ? $spec['routes'] : [] as $i => $route) {
            if (is_array($route)) {
                $spec['routes'][$i] += ['auth' => 'none', 'jwt_issuer_id' => null, 'policy_ids' => [], 'retries' => null];
            }
        }

        $spec += ['jwt_issuers' => [], 'policies' => []];

        return $spec;
    }

    /**
     * Canonical method set: `["*"]` or de-duplicated, alphabetically sorted methods.
     *
     * @param  list<string>  $methods
     * @return list<string>
     */
    public static function canonicalMethods(array $methods): array
    {
        if ($methods === ['*']) {
            return ['*'];
        }

        $methods = array_values(array_unique($methods));
        sort($methods, SORT_STRING);

        return $methods;
    }

    /**
     * True when the methods are a non-empty subset of GET, HEAD, OPTIONS (never `*`).
     *
     * @param  list<string>  $methods
     */
    public static function safeMethods(array $methods): bool
    {
        return $methods !== [] && array_diff($methods, self::SAFE_METHODS) === [];
    }

    /**
     * True when preflights can match: the methods include OPTIONS or are `*`.
     *
     * @param  list<string>  $methods
     */
    public static function acceptsPreflight(array $methods): bool
    {
        return $methods === ['*'] || in_array('OPTIONS', $methods, true);
    }
}
