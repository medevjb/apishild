<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Spec;

use App\Models\Environment;
use App\Models\GatewayRoute;
use App\Models\Service;

/**
 * Builds the spec of an environment's current draft (non-deleted services and routes),
 * in canonical order (DOMAIN_MODEL §5.5).
 *
 * @phpstan-import-type SpecArray from Spec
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
                'targets' => $targets,
            ];
        }

        $routes = [];

        foreach (GatewayRoute::query()->where('environment_id', $environment->id)->orderBy('id')->get() as $route) {
            $routes[] = [
                'id' => $route->id,
                'name' => $route->name,
                'service_id' => $route->service_id,
                'methods' => Spec::canonicalMethods($route->methods),
                'path_match' => $route->path_match,
                'path' => $route->path,
                'priority' => $route->priority,
                'prefix_rewrite' => $route->prefix_rewrite,
            ];
        }

        return [
            'schema_version' => Spec::SCHEMA_VERSION,
            'environment' => ['id' => $environment->id, 'hostname' => $environment->gatewayHostname()],
            'services' => $services,
            'routes' => $routes,
        ];
    }
}
