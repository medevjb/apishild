<?php

declare(strict_types=1);

namespace Tests\Support\Gateway;

/**
 * WH-11 golden fixture (GATEWAY_CONTRACT §16.2 as amended 2026-12-09, renderer version 2):
 * one environment with a GitHub webhook route (auth none, no rate limit: the main ext_authz
 * stays disabled, the `apishield.webhook_authz` entry has no `wh_tolerance_s`) and a Stripe
 * webhook route that also has api_key auth and an ip rate limit (the main ext_authz carries
 * exactly the §13.4.4 api_key + rl_* context; the wh_* context lives only in the webhook
 * entry, which sorts first). The expected bytes are written out by hand from §5.1, §13.4
 * and §16.2, not captured from the renderer.
 */
final class GoldenFixtureWebhook
{
    public const ENV = '01938f4e-1a00-7000-8000-00000000a004';

    public const FRAGMENT = '{"clusters":[{"@type":"type.googleapis.com/envoy.config.cluster.v3.Cluster","connect_timeout":"2s","dns_lookup_family":"V4_ONLY","lb_policy":"ROUND_ROBIN","load_assignment":{"cluster_name":"svc_01938f4e1a007000800000000000b004","endpoints":[{"lb_endpoints":[{"endpoint":{"address":{"socket_address":{"address":"upstream-webhook","port_value":8080}}},"load_balancing_weight":100}]}]},"name":"svc_01938f4e1a007000800000000000b004","type":"STRICT_DNS"}],'
        .'"virtual_host":{"domains":["dev.hooks.acme.localhost","dev.hooks.acme.localhost:8080"],"name":"env_01938f4e1a007000800000000000a004","routes":['
        .'{"match":{"headers":[{"name":":method","string_match":{"exact":"POST"}}],"path":"/hooks/github"},"name":"rt_01938f4e1a007000800000000000c020","route":{"cluster":"svc_01938f4e1a007000800000000000b004","timeout":"15s"},'
        .'"typed_per_filter_config":{"apishield.webhook_authz":{"@type":"type.googleapis.com/envoy.extensions.filters.http.ext_authz.v3.ExtAuthzPerRoute","check_settings":{"context_extensions":{"auth":"none","env":"01938f4e-1a00-7000-8000-00000000a004","route":"01938f4e-1a00-7000-8000-00000000c020","wh_policy":"01938f4e-1a00-7000-8000-00000000d020","wh_provider":"github"},"with_request_body":{"max_request_bytes":1048576}}},"envoy.filters.http.ext_authz":{"@type":"type.googleapis.com/envoy.extensions.filters.http.ext_authz.v3.ExtAuthzPerRoute","disabled":true}}},'
        .'{"match":{"headers":[{"name":":method","string_match":{"exact":"POST"}}],"path":"/hooks/stripe"},"name":"rt_01938f4e1a007000800000000000c021","request_headers_to_remove":["x-api-key"],"route":{"cluster":"svc_01938f4e1a007000800000000000b004","timeout":"15s"},'
        .'"typed_per_filter_config":{"apishield.webhook_authz":{"@type":"type.googleapis.com/envoy.extensions.filters.http.ext_authz.v3.ExtAuthzPerRoute","check_settings":{"context_extensions":{"auth":"none","env":"01938f4e-1a00-7000-8000-00000000a004","route":"01938f4e-1a00-7000-8000-00000000c021","wh_policy":"01938f4e-1a00-7000-8000-00000000d021","wh_provider":"stripe","wh_tolerance_s":"300"},"with_request_body":{"max_request_bytes":65536}}},"envoy.filters.http.ext_authz":{"@type":"type.googleapis.com/envoy.extensions.filters.http.ext_authz.v3.ExtAuthzPerRoute","check_settings":{"context_extensions":{"auth":"api_key","env":"01938f4e-1a00-7000-8000-00000000a004","rl_key_by":"ip","rl_limit":"10","rl_policy":"01938f4e-1a00-7000-8000-00000000d022","rl_window_s":"1","route":"01938f4e-1a00-7000-8000-00000000c021"}}}}}'
        .']}}';

    /**
     * @return array<string, mixed>
     */
    public static function spec(): array
    {
        $id = static fn (string $suffix): string => '01938f4e-1a00-7000-8000-00000000'.$suffix;
        $route = static fn (string $suffix, string $name, string $path, string $auth, array $policies): array => [
            'id' => $id($suffix), 'name' => $name, 'service_id' => $id('b004'), 'methods' => ['POST'],
            'path_match' => 'exact', 'path' => $path, 'priority' => 0, 'prefix_rewrite' => null,
            'auth' => $auth, 'jwt_issuer_id' => null, 'policy_ids' => $policies, 'retries' => null,
        ];

        return [
            'schema_version' => 2,
            'environment' => ['id' => self::ENV, 'hostname' => 'dev.hooks.acme.localhost'],
            'services' => [[
                'id' => $id('b004'), 'name' => 'Hooks', 'protocol' => 'http1', 'connect_timeout_ms' => 2000,
                'request_timeout_ms' => 15000, 'health_check' => null,
                'targets' => [['host' => 'upstream-webhook', 'port' => 8080, 'weight' => 100]],
            ]],
            'routes' => [
                $route('c020', 'GitHub', '/hooks/github', 'none', [$id('d020')]),
                $route('c021', 'Stripe', '/hooks/stripe', 'api_key', [$id('d021'), $id('d022')]),
            ],
            'jwt_issuers' => [],
            'policies' => [
                ['id' => $id('d020'), 'name' => 'GitHub', 'type' => 'webhook_signature', 'config' => ['max_body_bytes' => 1048576, 'provider' => 'github', 'tolerance_seconds' => null]],
                ['id' => $id('d021'), 'name' => 'Stripe', 'type' => 'webhook_signature', 'config' => ['max_body_bytes' => 65536, 'provider' => 'stripe', 'tolerance_seconds' => 300]],
                ['id' => $id('d022'), 'name' => 'Per IP', 'type' => 'rate_limit', 'config' => ['key_by' => 'ip', 'requests' => 10, 'window_seconds' => 1]],
            ],
        ];
    }
}
