<?php

declare(strict_types=1);

namespace Tests\Support\Gateway;

/**
 * GATEWAY_CONTRACT §13.11 (CFG-04/CFG-19 golden fixture for renderer version 2): one
 * environment with an api_key route under a consumer rate limit, a jwt route with
 * retries, and an ip + cors route. Digests are the documented values.
 */
final class GoldenFixtureV2
{
    public const ENV = '01938f4e-1a00-7000-8000-00000000a003';

    public const FRAGMENT_BYTES = 4396;

    public const FRAGMENT_DIGEST = 'af3f8f69e23ba81ad7d095d9dcedd540d8390595e5ee6b5456abcd676713d43c';

    public const COMPOSITION_DIGEST = 'f4a8d07b5a228be10d47718bec864e670e0d4bfcee5d6bc014f27746d94ba7eb';

    public const JWT_SHA256 = 'd573a29b8772671e34bfa5d359a99d6817c649b9dc301d330d1bbb2af306c291';

    public const EMPTY_JWT = '{"resources":[{"@type":"type.googleapis.com/envoy.config.core.v3.TypedExtensionConfig","name":"envoy.filters.http.jwt_authn","typed_config":{"@type":"type.googleapis.com/envoy.extensions.filters.http.jwt_authn.v3.JwtAuthentication"}}],"version_info":"e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855"}';

    public const EMPTY_JWT_SHA256 = 'ccf76d1ba7bd973200c476f799ab564746078293662f0cde5ea46cdc4d159273';

    public const RSA_N = 'sH3BW-jSMNJkcTMLzfbnU8Rgakmx6FnTxepgJnxyDYE2DuojPzhK0ThJsuAJrvTWqmhQJ-S2A3gV6-dW63C4yJahvuU1gxFzWtfKeaKPPXYPn0a6pCyOfSb8EfoXEGskSgN5apMTxGLCRBTRIja1uPLfQDnuHevZKnKRD9sTQXjSW4DDIlDKeVh2iZWvuiWlS-SPksZNaAkY6tZnilk45FoYW48uwgx7BNfthOsdG0oADoWkl2CflYvLSf99V2cEwzqqgsv9cte9Jvjry4UJaor8m4eOB9tzVZbJGQevesg-hpd8rmXKaXk_S_UeMR1LmImVoe-msHYjh5-2Q2GN9Q';

    /**
     * @return array<string, mixed>
     */
    public static function jwks(): array
    {
        return ['keys' => [['alg' => 'RS256', 'e' => 'AQAB', 'kid' => 'k1', 'kty' => 'RSA', 'n' => self::RSA_N, 'use' => 'sig']]];
    }

    /**
     * @return array<string, mixed>
     */
    public static function spec(): array
    {
        $id = static fn (string $suffix): string => '01938f4e-1a00-7000-8000-00000000'.$suffix;
        $jwks = self::jwks();

        return [
            'schema_version' => 2,
            'environment' => ['id' => self::ENV, 'hostname' => 'dev.storefront.acme.localhost'],
            'services' => [[
                'id' => $id('b003'),
                'name' => 'Store API',
                'protocol' => 'http1',
                'connect_timeout_ms' => 2000,
                'request_timeout_ms' => 15000,
                'health_check' => ['path' => '/healthz', 'interval_seconds' => 10, 'timeout_ms' => 1000, 'healthy_threshold' => 2, 'unhealthy_threshold' => 3],
                'targets' => [
                    ['host' => 'upstream-rest-a', 'port' => 8080, 'weight' => 50],
                    ['host' => 'upstream-rest-b', 'port' => 8080, 'weight' => 50],
                ],
            ]],
            'routes' => [
                [
                    'id' => $id('c010'), 'name' => 'items', 'service_id' => $id('b003'), 'methods' => ['GET', 'POST'],
                    'path_match' => 'prefix', 'path' => '/v1/items', 'priority' => 0, 'prefix_rewrite' => null,
                    'auth' => 'api_key', 'jwt_issuer_id' => null, 'policy_ids' => [$id('d001')], 'retries' => null,
                ],
                [
                    'id' => $id('c011'), 'name' => 'echo', 'service_id' => $id('b003'), 'methods' => ['GET'],
                    'path_match' => 'prefix', 'path' => '/v1/echo', 'priority' => 0, 'prefix_rewrite' => null,
                    'auth' => 'jwt', 'jwt_issuer_id' => $id('e001'), 'policy_ids' => [], 'retries' => ['num_retries' => 2, 'per_try_timeout_ms' => 2000],
                ],
                [
                    'id' => $id('c012'), 'name' => 'status', 'service_id' => $id('b003'), 'methods' => ['GET', 'OPTIONS'],
                    'path_match' => 'exact', 'path' => '/v1/status/200', 'priority' => 0, 'prefix_rewrite' => null,
                    'auth' => 'none', 'jwt_issuer_id' => null, 'policy_ids' => [$id('d002'), $id('d003')], 'retries' => null,
                ],
            ],
            'jwt_issuers' => [[
                'id' => $id('e001'), 'name' => 'Store IdP', 'issuer' => 'https://idp.example.com/',
                'audiences' => ['storefront-api'], 'algorithms' => ['RS256'], 'clock_skew_seconds' => 60,
                'jwks' => $jwks, 'jwks_digest' => hash('sha256', (string) json_encode($jwks, JSON_UNESCAPED_SLASHES)),
            ]],
            'policies' => [
                ['id' => $id('d001'), 'name' => '100 per minute', 'type' => 'rate_limit', 'config' => ['key_by' => 'consumer', 'requests' => 100, 'window_seconds' => 60]],
                ['id' => $id('d002'), 'name' => 'office', 'type' => 'ip', 'config' => ['allow' => ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'], 'deny' => ['172.30.1.0/24']]],
                ['id' => $id('d003'), 'name' => 'app', 'type' => 'cors', 'config' => [
                    'allow_credentials' => false, 'allow_headers' => ['content-type'], 'allow_methods' => ['GET'],
                    'allow_origins' => ['https://app.example.com'], 'expose_headers' => ['x-request-id'], 'max_age_seconds' => 600,
                ]],
            ],
        ];
    }
}
