<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Spec;

use App\Models\Environment;
use App\Models\GatewayPolicy;
use App\Models\GatewayRoute;
use App\Models\JwtIssuer;
use App\Models\Service;

/**
 * Builds the spec of an environment's current draft (non-deleted services and routes,
 * plus the issuers and policies those routes reference), in canonical order
 * (DOMAIN_MODEL §6.10).
 *
 * @phpstan-import-type SpecArray from Spec
 * @phpstan-import-type HealthCheckArray from Spec
 * @phpstan-import-type RetriesArray from Spec
 * @phpstan-import-type JwtIssuerArray from Spec
 * @phpstan-import-type PolicyArray from Spec
 */
final class SpecBuilder
{
    /**
     * @return SpecArray
     */
    public function fromDraft(Environment $environment): array
    {
        $services = [];

        foreach (Service::query()->where('environment_id', $environment->id)->with('targets')->orderBy('id')->get() as $service) {
            $targets = [];

            foreach ($service->targets as $t) {
                $targets[] = ['host' => $t->host, 'port' => $t->port, 'weight' => $t->weight];
            }

            $services[] = [
                'id' => $service->id,
                'name' => $service->name,
                'protocol' => $service->protocol,
                'connect_timeout_ms' => $service->connect_timeout_ms,
                'request_timeout_ms' => $service->request_timeout_ms,
                'health_check' => self::healthCheck($service->health_check),
                'targets' => $targets,
            ];
        }

        $routes = [];
        $issuerIds = [];
        $policyIds = [];

        foreach (GatewayRoute::query()->where('environment_id', $environment->id)->with('policyLinks')->orderBy('id')->get() as $route) {
            $attached = $route->policyIds();

            $routes[] = [
                'id' => $route->id,
                'name' => $route->name,
                'service_id' => $route->service_id,
                'methods' => Spec::canonicalMethods($route->methods),
                'path_match' => $route->path_match,
                'path' => $route->path,
                'priority' => $route->priority,
                'prefix_rewrite' => $route->prefix_rewrite,
                'auth' => $route->auth,
                'jwt_issuer_id' => $route->jwt_issuer_id,
                'policy_ids' => $attached,
                'retries' => self::retries($route->retries),
            ];

            if ($route->jwt_issuer_id !== null) {
                $issuerIds[$route->jwt_issuer_id] = true;
            }

            foreach ($attached as $id) {
                $policyIds[$id] = true;
            }
        }

        return [
            'schema_version' => Spec::SCHEMA_VERSION,
            'environment' => ['id' => $environment->id, 'hostname' => $environment->gatewayHostname()],
            'services' => $services,
            'routes' => $routes,
            'jwt_issuers' => $this->issuers($environment->id, array_keys($issuerIds)),
            'policies' => $this->policies($environment->id, array_keys($policyIds)),
        ];
    }

    /**
     * Issuer snapshot (DOMAIN_MODEL §6.10): only what rendering needs, plus the name.
     *
     * @return JwtIssuerArray
     */
    public static function issuerSnapshot(JwtIssuer $issuer): array
    {
        $audiences = $issuer->audiences;
        sort($audiences, SORT_STRING);
        $algorithms = $issuer->algorithms;
        sort($algorithms, SORT_STRING);

        return [
            'id' => $issuer->id,
            'name' => $issuer->name,
            'issuer' => $issuer->issuer,
            'audiences' => $audiences,
            'algorithms' => $algorithms,
            'clock_skew_seconds' => $issuer->clock_skew_seconds,
            'jwks' => $issuer->jwks,
            'jwks_digest' => $issuer->jwks_digest,
        ];
    }

    /**
     * @return PolicyArray
     */
    public static function policySnapshot(GatewayPolicy $policy): array
    {
        return [
            'id' => $policy->id,
            'name' => $policy->name,
            'type' => $policy->type,
            'config' => $policy->config,
        ];
    }

    /**
     * @param  array<mixed>|null  $value
     * @return HealthCheckArray|null
     */
    public static function healthCheck(?array $value): ?array
    {
        if ($value === null) {
            return null;
        }

        return [
            'path' => (string) ($value['path'] ?? ''),
            'interval_seconds' => self::int($value['interval_seconds'] ?? null),
            'timeout_ms' => self::int($value['timeout_ms'] ?? null),
            'healthy_threshold' => self::int($value['healthy_threshold'] ?? null),
            'unhealthy_threshold' => self::int($value['unhealthy_threshold'] ?? null),
        ];
    }

    /**
     * @param  array<mixed>|null  $value
     * @return RetriesArray|null
     */
    public static function retries(?array $value): ?array
    {
        if ($value === null) {
            return null;
        }

        return [
            'num_retries' => self::int($value['num_retries'] ?? null),
            'per_try_timeout_ms' => self::int($value['per_try_timeout_ms'] ?? null),
        ];
    }

    /**
     * @param  list<string>  $ids
     * @return list<JwtIssuerArray>
     */
    private function issuers(string $environmentId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        // Referenced issuers cannot be deleted (409 resource_in_use), so none is trashed.
        return array_values(JwtIssuer::query()
            ->where('environment_id', $environmentId)
            ->whereKey($ids)
            ->orderBy('id')
            ->get()
            ->map(static fn (JwtIssuer $issuer): array => self::issuerSnapshot($issuer))
            ->all());
    }

    /**
     * @param  list<string>  $ids
     * @return list<PolicyArray>
     */
    private function policies(string $environmentId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_values(GatewayPolicy::query()
            ->where('environment_id', $environmentId)
            ->whereKey($ids)
            ->orderBy('id')
            ->get()
            ->map(static fn (GatewayPolicy $policy): array => self::policySnapshot($policy))
            ->all());
    }

    private static function int(mixed $value): int
    {
        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : -1);
    }
}
