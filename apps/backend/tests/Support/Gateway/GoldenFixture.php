<?php

declare(strict_types=1);

namespace Tests\Support\Gateway;

/**
 * GATEWAY_CONTRACT §6.2 (CFG-04 golden fixture): two environments in two organizations.
 */
final class GoldenFixture
{
    public const ENV_A = '01938f4e-1a00-7000-8000-00000000a001';

    public const ENV_B = '01938f4e-1a00-7000-8000-00000000a002';

    public const FRAGMENT_A = '{"clusters":[{"@type":"type.googleapis.com/envoy.config.cluster.v3.Cluster","connect_timeout":"2s","dns_lookup_family":"V4_ONLY","lb_policy":"ROUND_ROBIN","load_assignment":{"cluster_name":"svc_01938f4e1a007000800000000000b001","endpoints":[{"lb_endpoints":[{"endpoint":{"address":{"socket_address":{"address":"upstream-rest","port_value":8080}}},"load_balancing_weight":80},{"endpoint":{"address":{"socket_address":{"address":"upstream-rest-canary","port_value":8080}}},"load_balancing_weight":20}]}]},"name":"svc_01938f4e1a007000800000000000b001","type":"STRICT_DNS"}],"virtual_host":{"domains":["dev.payments.acme.localhost","dev.payments.acme.localhost:8080"],"name":"env_01938f4e1a007000800000000000a001","routes":[{"match":{"headers":[{"name":":method","string_match":{"safe_regex":{"regex":"^(GET|POST)$"}}}],"path_separated_prefix":"/api/users"},"name":"rt_01938f4e1a007000800000000000c001","route":{"cluster":"svc_01938f4e1a007000800000000000b001","prefix_rewrite":"/users","timeout":"15s"}},{"match":{"path":"/health"},"name":"rt_01938f4e1a007000800000000000c002","route":{"cluster":"svc_01938f4e1a007000800000000000b001","timeout":"15s"}}]}}';

    public const DIGEST_A = 'a3f77cb6180ab0d1fc19b77b7f2dc75df3eb2afdf8c6ca55bdfa927b8a31ea92';

    public const DIGEST_B = 'ede4045cc5238317ccb350fc84b4cdad5f64c9071274edb298bcd727d7ca339f';

    public const COMPOSITION_DIGEST = 'ed87c9f89dbe9a0ccbd134ade25887ff8973acedaa9fb3aa176d4d761d32ce09';

    public const CDS_SHA256 = '333aeb453d7e53a8171868ee077fb842e755237980b89cdc9d83ac3a0e7c3f59';

    public const EMPTY_COMPOSITION_DIGEST = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    public const EMPTY_CDS = '{"resources":[],"version_info":"e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855"}';

    public const EMPTY_RDS = '{"resources":[{"@type":"type.googleapis.com/envoy.config.route.v3.RouteConfiguration","name":"apishield_routes","virtual_hosts":[]}],"version_info":"e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855"}';

    /**
     * @return array<string, mixed>
     */
    public static function specA(): array
    {
        return [
            'schema_version' => 1,
            'environment' => ['id' => self::ENV_A, 'hostname' => 'dev.payments.acme.localhost'],
            'services' => [[
                'id' => '01938f4e-1a00-7000-8000-00000000b001',
                'name' => 'Users API',
                'protocol' => 'http1',
                'connect_timeout_ms' => 2000,
                'request_timeout_ms' => 15000,
                'targets' => [
                    ['host' => 'upstream-rest', 'port' => 8080, 'weight' => 80],
                    ['host' => 'upstream-rest-canary', 'port' => 8080, 'weight' => 20],
                ],
            ]],
            'routes' => [
                [
                    'id' => '01938f4e-1a00-7000-8000-00000000c001', 'name' => 'users',
                    'service_id' => '01938f4e-1a00-7000-8000-00000000b001', 'methods' => ['GET', 'POST'],
                    'path_match' => 'prefix', 'path' => '/api/users', 'priority' => 10, 'prefix_rewrite' => '/users',
                ],
                [
                    'id' => '01938f4e-1a00-7000-8000-00000000c002', 'name' => 'health',
                    'service_id' => '01938f4e-1a00-7000-8000-00000000b001', 'methods' => ['*'],
                    'path_match' => 'exact', 'path' => '/health', 'priority' => 0, 'prefix_rewrite' => null,
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function specB(): array
    {
        return [
            'schema_version' => 1,
            'environment' => ['id' => self::ENV_B, 'hostname' => 'staging.shop.globex.localhost'],
            'services' => [[
                'id' => '01938f4e-1a00-7000-8000-00000000b002',
                'name' => 'GraphQL',
                'protocol' => 'http1',
                'connect_timeout_ms' => 1500,
                'request_timeout_ms' => 30000,
                'targets' => [['host' => 'upstream-graphql', 'port' => 4000, 'weight' => 100]],
            ]],
            'routes' => [[
                'id' => '01938f4e-1a00-7000-8000-00000000c003', 'name' => 'gql',
                'service_id' => '01938f4e-1a00-7000-8000-00000000b002', 'methods' => ['POST'],
                'path_match' => 'prefix', 'path' => '/gql', 'priority' => 0, 'prefix_rewrite' => '/',
            ]],
        ];
    }
}
