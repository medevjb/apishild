<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Rendering;

use App\Domain\Gateway\FragmentRenderer;
use App\Domain\Gateway\Spec\Spec;
use LogicException;

/**
 * The canonical renderer (GATEWAY_CONTRACT §5.2). Pure and deterministic: the output
 * depends only on the spec. Every user-controlled value that reaches the output has a
 * strict grammar enforced before rendering; names and descriptions never appear.
 *
 * @phpstan-import-type SpecArray from Spec
 * @phpstan-import-type ServiceArray from Spec
 * @phpstan-import-type RouteArray from Spec
 */
final class EnvoyFragmentRenderer implements FragmentRenderer
{
    public const VERSION = 1;

    public const CLUSTER_TYPE = 'type.googleapis.com/envoy.config.cluster.v3.Cluster';

    public function version(): int
    {
        return self::VERSION;
    }

    public function render(array $spec): RenderedFragment
    {
        $services = [];

        foreach ($spec['services'] as $service) {
            $services[$service['id']] = $service;
        }

        $clusters = array_map(self::cluster(...), array_values($services));
        usort($clusters, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $routes = $spec['routes'];
        usort($routes, self::compareRoutes(...));

        $virtualHost = null;

        if ($routes !== []) {
            $host = $spec['environment']['hostname'];
            $domains = [$host, $host.':8080'];
            sort($domains, SORT_STRING);

            $virtualHost = [
                'domains' => $domains,
                'name' => ResourceNames::virtualHost($spec['environment']['id']),
                'routes' => array_map(static function (array $route) use ($services): array {
                    $service = $services[$route['service_id']] ?? throw new LogicException('Route references a service outside the spec.');

                    return self::route($route, $service);
                }, $routes),
            ];
        }

        return new RenderedFragment(CanonicalJson::encode([
            'clusters' => $clusters,
            'virtual_host' => $virtualHost,
        ]));
    }

    /**
     * Total, deterministic evaluation order (contract §5.2): priority desc, exact before
     * prefix, longer path first, id ascending.
     *
     * @param  RouteArray  $a
     * @param  RouteArray  $b
     */
    public static function compareRoutes(array $a, array $b): int
    {
        return [$b['priority'], $a['path_match'] === 'exact' ? 0 : 1, strlen($b['path']), strtolower($a['id'])]
            <=> [$a['priority'], $b['path_match'] === 'exact' ? 0 : 1, strlen($a['path']), strtolower($b['id'])];
    }

    /**
     * @param  ServiceArray  $service
     * @return array{name: string}&array<string, mixed>
     */
    private static function cluster(array $service): array
    {
        $name = ResourceNames::cluster($service['id']);
        $targets = $service['targets'];
        usort($targets, static fn (array $a, array $b): int => [$a['host'], $a['port']] <=> [$b['host'], $b['port']]);

        return [
            '@type' => self::CLUSTER_TYPE,
            'connect_timeout' => Duration::fromMilliseconds($service['connect_timeout_ms']),
            'dns_lookup_family' => 'V4_ONLY',
            'lb_policy' => 'ROUND_ROBIN',
            'load_assignment' => [
                'cluster_name' => $name,
                'endpoints' => [[
                    'lb_endpoints' => array_map(static fn (array $target): array => [
                        'endpoint' => ['address' => ['socket_address' => [
                            'address' => $target['host'],
                            'port_value' => $target['port'],
                        ]]],
                        'load_balancing_weight' => $target['weight'],
                    ], $targets),
                ]],
            ],
            'name' => $name,
            'type' => 'STRICT_DNS',
        ];
    }

    /**
     * @param  RouteArray  $route
     * @param  ServiceArray  $service
     * @return array<string, mixed>
     */
    private static function route(array $route, array $service): array
    {
        $path = $route['path'];
        $match = match (true) {
            $route['path_match'] === 'exact' => ['path' => $path],
            $path === '/' => ['prefix' => '/'],
            default => ['path_separated_prefix' => $path],
        };

        $methods = Spec::canonicalMethods($route['methods']);

        if ($methods !== ['*']) {
            $match['headers'] = [[
                'name' => ':method',
                'string_match' => count($methods) === 1
                    ? ['exact' => $methods[0]]
                    : ['safe_regex' => ['regex' => '^('.implode('|', $methods).')$']],
            ]];
        }

        $action = [
            'cluster' => ResourceNames::cluster($service['id']),
            'timeout' => Duration::fromMilliseconds($service['request_timeout_ms']),
        ];

        $rewrite = $route['prefix_rewrite'];

        if ($rewrite !== null) {
            if ($path === '/') {
                $action['prefix_rewrite'] = $rewrite.'/';
            } elseif ($rewrite === '/') {
                $action['regex_rewrite'] = [
                    'pattern' => ['regex' => '^'.str_replace('.', '\\.', $path).'/?'],
                    'substitution' => '/',
                ];
            } else {
                $action['prefix_rewrite'] = $rewrite;
            }
        }

        return [
            'match' => $match,
            'name' => ResourceNames::route($route['id']),
            'route' => $action,
        ];
    }
}
