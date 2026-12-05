<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Spec;

/**
 * Domain-level configuration snapshot, schema_version 1 (DOMAIN_MODEL §5.5). Services and
 * routes sorted by id, targets by (host, port), methods alphabetically. Contains no Envoy
 * structure and no descriptions.
 *
 * @phpstan-type TargetArray array{host: string, port: int, weight: int}
 * @phpstan-type ServiceArray array{id: string, name: string, protocol: string, connect_timeout_ms: int, request_timeout_ms: int, targets: list<TargetArray>}
 * @phpstan-type RouteArray array{id: string, name: string, service_id: string, methods: list<string>, path_match: string, path: string, priority: int, prefix_rewrite: string|null}
 * @phpstan-type SpecArray array{schema_version: int, environment: array{id: string, hostname: string}, services: list<ServiceArray>, routes: list<RouteArray>}
 */
final class Spec
{
    public const SCHEMA_VERSION = 1;

    public const METHOD_ORDER = ['DELETE', 'GET', 'HEAD', 'OPTIONS', 'PATCH', 'POST', 'PUT'];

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
        ];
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
}
