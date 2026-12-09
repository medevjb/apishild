<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Rendering;

use App\Domain\Gateway\FragmentRenderer;
use App\Domain\Gateway\Spec\Spec;
use App\Domain\JwtIssuers\RenderedJwks;
use App\Domain\Policies\Cidr;
use LogicException;

/**
 * The canonical renderer, version 2 (GATEWAY_CONTRACT §5.2 amended by §13.4). Pure and
 * deterministic: the output depends only on the spec. Every user-controlled value that
 * reaches the output has a strict grammar enforced before rendering; names and
 * descriptions never appear. Before returning, the fragment passes the §13.4.5 invariant
 * self-check (CFG-16).
 *
 * @phpstan-import-type SpecArray from Spec
 * @phpstan-import-type ServiceArray from Spec
 * @phpstan-import-type RouteArray from Spec
 * @phpstan-import-type JwtIssuerArray from Spec
 * @phpstan-import-type PolicyArray from Spec
 */
final class EnvoyFragmentRenderer implements FragmentRenderer
{
    public const VERSION = 2;

    public const CLUSTER_TYPE = 'type.googleapis.com/envoy.config.cluster.v3.Cluster';

    public const EXT_AUTHZ = 'envoy.filters.http.ext_authz';

    public const JWT_AUTHN = 'envoy.filters.http.jwt_authn';

    public const RBAC = 'envoy.filters.http.rbac';

    public const CORS = 'envoy.filters.http.cors';

    public const EXT_AUTHZ_PER_ROUTE = 'type.googleapis.com/envoy.extensions.filters.http.ext_authz.v3.ExtAuthzPerRoute';

    public const JWT_PER_ROUTE = 'type.googleapis.com/envoy.extensions.filters.http.jwt_authn.v3.PerRouteConfig';

    public const RBAC_PER_ROUTE = 'type.googleapis.com/envoy.extensions.filters.http.rbac.v3.RBACPerRoute';

    public const CORS_POLICY = 'type.googleapis.com/envoy.extensions.filters.http.cors.v3.CorsPolicy';

    public const RETRY_ON = '5xx,reset,connect-failure';

    /** Keys that must never appear anywhere in a fragment (§13.4.5 invariant 3). */
    private const FORBIDDEN_KEYS = ['failure_mode_allow', 'allow_missing', 'allow_missing_or_failed', 'from_params', 'remote_jwks', 'bypass_cors_preflight'];

    /** Members that would carry webhook secret material (§16.2 invariant 8). */
    private const SECRET_KEYS = ['secret', 'secrets', 'ciphertext', 'fingerprint', 'secret_id'];

    public const WEBHOOK_PROVIDERS = ['github', 'stripe', 'slack', 'standard_webhooks'];

    private const DECIMAL = '/\A[1-9][0-9]*\z/';

    public function version(): int
    {
        return self::VERSION;
    }

    public function render(array $spec): RenderedFragment
    {
        /** @var SpecArray $spec schema_version 1 input gets the documented defaults */
        $spec = Spec::upgrade($spec);
        $services = [];

        foreach ($spec['services'] as $service) {
            $services[$service['id']] = $service;
        }

        $issuers = [];

        foreach ($spec['jwt_issuers'] as $issuer) {
            $issuers[$issuer['id']] = $issuer;
        }

        $policies = [];

        foreach ($spec['policies'] as $policy) {
            $policies[$policy['id']] = $policy;
        }

        $clusters = array_map(self::cluster(...), array_values($services));
        usort($clusters, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $routes = $spec['routes'];
        usort($routes, self::compareRoutes(...));

        $environmentId = $spec['environment']['id'];
        $virtualHost = null;
        $providers = [];

        if ($routes !== []) {
            $host = $spec['environment']['hostname'];
            $domains = [$host, $host.':8080'];
            sort($domains, SORT_STRING);

            $rendered = [];

            foreach ($routes as $route) {
                $service = $services[$route['service_id']] ?? throw new LogicException('Route references a service outside the spec.');
                $rendered[] = self::route($route, $service, $environmentId, $policies);

                if ($route['auth'] === 'jwt') {
                    $issuer = $issuers[(string) $route['jwt_issuer_id']] ?? throw new LogicException('Route references a JWT issuer outside the spec.');
                    $name = ResourceNames::jwtProvider($issuer['id']);
                    $providers[$name] = ['name' => $name, 'provider' => self::provider($issuer)];
                }
            }

            $virtualHost = [
                'domains' => $domains,
                'name' => ResourceNames::virtualHost($environmentId),
                'routes' => $rendered,
            ];
        }

        ksort($providers, SORT_STRING);

        $fragment = ['clusters' => $clusters, 'virtual_host' => $virtualHost];

        if ($providers !== []) {
            $fragment['jwt_providers'] = array_values($providers);
        }

        self::assertInvariants($fragment, $spec);

        return new RenderedFragment(CanonicalJson::encode($fragment));
    }

    /**
     * Total, deterministic evaluation order (contract §5.2): priority desc, exact before
     * prefix, longer path first, id ascending.
     *
     * @param  array{id: string, path_match: string, path: string, priority: int}  $a
     * @param  array{id: string, path_match: string, path: string, priority: int}  $b
     */
    public static function compareRoutes(array $a, array $b): int
    {
        return [$b['priority'], $a['path_match'] === 'exact' ? 0 : 1, strlen($b['path']), strtolower($a['id'])]
            <=> [$a['priority'], $b['path_match'] === 'exact' ? 0 : 1, strlen($a['path']), strtolower($b['id'])];
    }

    /**
     * The JWKS rendered for an issuer: stored keys filtered by its algorithms (§13.4.6).
     * An empty list is the configuration problem `jwks_no_usable_keys`.
     *
     * @param  JwtIssuerArray  $issuer
     * @return list<array<string, string>>
     */
    public static function renderedKeys(array $issuer): array
    {
        return RenderedJwks::keys($issuer['jwks']['keys'], $issuer['algorithms']);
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

        $cluster = [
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

        $check = $service['health_check'];

        if ($check !== null) {
            $interval = Duration::fromMilliseconds($check['interval_seconds'] * 1000);
            $cluster['health_checks'] = [[
                'healthy_threshold' => $check['healthy_threshold'],
                'http_health_check' => ['path' => $check['path']],
                'interval' => $interval,
                'no_traffic_interval' => $interval,
                'timeout' => Duration::fromMilliseconds($check['timeout_ms']),
                'unhealthy_threshold' => $check['unhealthy_threshold'],
            ]];
        }

        return $cluster;
    }

    /**
     * @param  RouteArray  $route
     * @param  ServiceArray  $service
     * @param  array<string, PolicyArray>  $policies
     * @return array<string, mixed>
     */
    private static function route(array $route, array $service, string $environmentId, array $policies): array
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

        if ($route['retries'] !== null) {
            $action['retry_policy'] = [
                'num_retries' => $route['retries']['num_retries'],
                'per_try_timeout' => Duration::fromMilliseconds($route['retries']['per_try_timeout_ms']),
                'retry_on' => self::RETRY_ON,
            ];
        }

        $rendered = [
            'match' => $match,
            'name' => ResourceNames::route($route['id']),
            'route' => $action,
            'typed_per_filter_config' => self::perFilterConfig($route, $environmentId, $policies),
        ];

        if ($route['auth'] === 'api_key') {
            $rendered['request_headers_to_remove'] = ['x-api-key'];
        }

        return $rendered;
    }

    /**
     * §13.4.4 (amended by §16.2): ext_authz always (enabled for api_key, a rate limit or a
     * webhook signature policy); jwt_authn for auth=jwt; rbac for an ip policy; cors for a
     * cors policy.
     *
     * @param  RouteArray  $route
     * @param  array<string, PolicyArray>  $policies
     * @return array<string, mixed>
     */
    private static function perFilterConfig(array $route, string $environmentId, array $policies): array
    {
        $byType = [];

        foreach ($route['policy_ids'] as $policyId) {
            $policy = $policies[$policyId] ?? throw new LogicException('Route references a policy outside the spec.');
            $byType[$policy['type']] = $policy;
        }

        $rateLimit = $byType['rate_limit'] ?? null;
        $webhook = $byType['webhook_signature'] ?? null;

        if ($route['auth'] === 'api_key' || $rateLimit !== null || $webhook !== null) {
            $context = [
                'auth' => $route['auth'],
                'env' => strtolower($environmentId),
                'route' => strtolower($route['id']),
            ];

            if ($rateLimit !== null) {
                $config = $rateLimit['config'];
                $context['rl_key_by'] = (string) self::scalar($config['key_by'] ?? null);
                $context['rl_limit'] = (string) self::scalar($config['requests'] ?? null);
                $context['rl_policy'] = strtolower($rateLimit['id']);
                $context['rl_window_s'] = (string) self::scalar($config['window_seconds'] ?? null);
            }

            $checkSettings = ['context_extensions' => $context];

            // §16.2: a webhook_signature policy always enables ext_authz (any auth) and
            // buffers exactly this route's body, sent as raw bytes.
            if ($webhook !== null) {
                $config = $webhook['config'];
                $provider = (string) self::scalar($config['provider'] ?? null);
                $checkSettings['context_extensions']['wh_policy'] = strtolower($webhook['id']);
                $checkSettings['context_extensions']['wh_provider'] = $provider;

                if ($provider !== 'github') {
                    $checkSettings['context_extensions']['wh_tolerance_s'] = (string) self::scalar($config['tolerance_seconds'] ?? null);
                }

                $checkSettings['with_request_body'] = [
                    'max_request_bytes' => self::integer($config['max_body_bytes'] ?? null),
                    'pack_as_bytes' => true,
                ];
            }

            $extAuthz = ['@type' => self::EXT_AUTHZ_PER_ROUTE, 'check_settings' => $checkSettings];
        } else {
            $extAuthz = ['@type' => self::EXT_AUTHZ_PER_ROUTE, 'disabled' => true];
        }

        $config = [self::EXT_AUTHZ => $extAuthz];

        if ($route['auth'] === 'jwt') {
            $config[self::JWT_AUTHN] = [
                '@type' => self::JWT_PER_ROUTE,
                'requirement_name' => ResourceNames::jwtProvider((string) $route['jwt_issuer_id']),
            ];
        }

        if (isset($byType['ip'])) {
            $config[self::RBAC] = self::rbac($byType['ip']['config']);
        }

        if (isset($byType['cors'])) {
            $config[self::CORS] = self::cors($byType['cors']['config']);
        }

        return $config;
    }

    /**
     * §13.4.7.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private static function rbac(array $config): array
    {
        $principal = static function (string $cidr): array {
            [$address, $length] = Cidr::split($cidr);

            return ['remote_ip' => ['address_prefix' => $address, 'prefix_len' => $length]];
        };

        $allow = self::strings($config['allow'] ?? []);
        $deny = self::strings($config['deny'] ?? []);
        sort($allow, SORT_STRING);
        sort($deny, SORT_STRING);

        $allowIds = array_map($principal, $allow);
        $denyIds = array_map($principal, $deny);

        if ($deny === []) {
            $rules = ['action' => 'ALLOW', 'principals' => $allowIds];
        } elseif ($allow === []) {
            $rules = ['action' => 'DENY', 'principals' => $denyIds];
        } else {
            $rules = ['action' => 'ALLOW', 'principals' => [[
                'and_ids' => ['ids' => [
                    ['or_ids' => ['ids' => $allowIds]],
                    ['not_id' => ['or_ids' => ['ids' => $denyIds]]],
                ]],
            ]]];
        }

        return [
            '@type' => self::RBAC_PER_ROUTE,
            'rbac' => ['rules' => [
                'action' => $rules['action'],
                'policies' => ['ip' => [
                    'permissions' => [['any' => true]],
                    'principals' => $rules['principals'],
                ]],
            ]],
        ];
    }

    /**
     * §13.4.8.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private static function cors(array $config): array
    {
        $origins = self::strings($config['allow_origins'] ?? []);
        sort($origins, SORT_STRING);
        $methods = self::strings($config['allow_methods'] ?? []);
        sort($methods, SORT_STRING);
        $allowHeaders = self::strings($config['allow_headers'] ?? []);
        sort($allowHeaders, SORT_STRING);
        $exposeHeaders = self::strings($config['expose_headers'] ?? []);
        sort($exposeHeaders, SORT_STRING);

        $policy = [
            '@type' => self::CORS_POLICY,
            'allow_credentials' => ($config['allow_credentials'] ?? false) === true,
            'allow_methods' => implode(',', $methods),
            'allow_origin_string_match' => $origins === ['*']
                ? [['safe_regex' => ['regex' => '.*']]]
                : array_map(static fn (string $origin): array => ['exact' => $origin], $origins),
            'forward_not_matching_preflights' => true,
        ];

        if ($allowHeaders !== []) {
            $policy['allow_headers'] = implode(',', $allowHeaders);
        }

        if ($exposeHeaders !== []) {
            $policy['expose_headers'] = implode(',', $exposeHeaders);
        }

        $maxAge = $config['max_age_seconds'] ?? null;

        if (is_int($maxAge)) {
            $policy['max_age'] = (string) $maxAge;
        }

        return $policy;
    }

    /**
     * §13.4.6.
     *
     * @param  JwtIssuerArray  $issuer
     * @return array<string, mixed>
     */
    private static function provider(array $issuer): array
    {
        $audiences = array_values(array_unique($issuer['audiences']));
        sort($audiences, SORT_STRING);

        return [
            'audiences' => $audiences,
            'claim_to_headers' => [['claim_name' => 'sub', 'header_name' => 'x-apishield-jwt-sub']],
            'clock_skew_seconds' => $issuer['clock_skew_seconds'],
            'forward' => false,
            'from_headers' => [['name' => 'Authorization', 'value_prefix' => 'Bearer ']],
            'issuer' => $issuer['issuer'],
            'local_jwks' => ['inline_string' => CanonicalJson::encode(['keys' => self::renderedKeys($issuer)])],
            'payload_in_metadata' => 'jwt_payload',
        ];
    }

    /**
     * CFG-16: the §13.4.5 invariants, checked structurally on the built document (never
     * by substring search, because paths and issuers are user text).
     *
     * @param  array<string, mixed>  $fragment
     * @param  SpecArray  $spec
     */
    private static function assertInvariants(array $fragment, array $spec): void
    {
        $environmentId = strtolower($spec['environment']['id']);
        $routes = [];

        foreach ($spec['routes'] as $route) {
            $routes[ResourceNames::route($route['id'])] = $route;
        }

        $providerNames = array_column($fragment['jwt_providers'] ?? [], 'name');

        foreach ($fragment['virtual_host']['routes'] ?? [] as $rendered) {
            $route = $routes[$rendered['name']] ?? throw new RendererInvariantViolated('A rendered route has no source route.');
            $config = $rendered['typed_per_filter_config'] ?? [];
            $extAuthz = $config[self::EXT_AUTHZ] ?? throw new RendererInvariantViolated('A route has no ext_authz per-route config.');

            // 1. ext_authz is disabled, or names this environment and this route.
            if (! (($extAuthz['disabled'] ?? null) === true && ! isset($extAuthz['check_settings']))) {
                $context = $extAuthz['check_settings']['context_extensions'] ?? null;

                if (! is_array($context) || ($context['env'] ?? null) !== $environmentId || ($context['route'] ?? null) !== strtolower($route['id']) || isset($extAuthz['disabled'])) {
                    throw new RendererInvariantViolated('An ext_authz context does not name its environment and route.');
                }
            }

            // 2. auth=jwt ⇔ a requirement whose provider is in this fragment.
            $requirement = $config[self::JWT_AUTHN]['requirement_name'] ?? null;

            if (($route['auth'] === 'jwt') !== ($requirement !== null)
                || ($requirement !== null && ! in_array($requirement, $providerNames, true))) {
                throw new RendererInvariantViolated('A jwt route and its provider do not match.');
            }

            // 6 and 7 (§16.2): body buffering ⇔ a webhook policy, with a valid provider context.
            self::assertWebhookInvariants($extAuthz);

            // 4. Retries only on safe methods.
            if (isset($rendered['route']['retry_policy']) && ! Spec::safeMethods(Spec::canonicalMethods($route['methods']))) {
                throw new RendererInvariantViolated('A retry policy is attached to a route with unsafe methods.');
            }
        }

        // 3, 5 and 8: forbidden members anywhere, no API key and no webhook secret material.
        self::walk($fragment);
    }

    /**
     * §16.2 invariants 6 and 7 for one route's ext_authz entry.
     *
     * @param  array<string, mixed>  $extAuthz
     */
    private static function assertWebhookInvariants(array $extAuthz): void
    {
        $settings = is_array($extAuthz['check_settings'] ?? null) ? $extAuthz['check_settings'] : [];
        $context = is_array($settings['context_extensions'] ?? null) ? $settings['context_extensions'] : [];
        $body = $settings['with_request_body'] ?? null;
        $hasPolicy = array_key_exists('wh_policy', $context);

        // 6. with_request_body ⇔ wh_policy; pack_as_bytes, a bounded limit, never partial.
        if (($body !== null) !== $hasPolicy) {
            throw new RendererInvariantViolated('Request body buffering and the webhook policy context do not match.');
        }

        if ($body !== null) {
            $max = is_array($body) ? ($body['max_request_bytes'] ?? null) : null;

            if (! is_array($body) || ($body['pack_as_bytes'] ?? null) !== true || array_key_exists('allow_partial_message', $body)
                || ! is_int($max) || $max < 1024 || $max > 4194304 || count($body) !== 2) {
                throw new RendererInvariantViolated('A webhook route buffers its body outside the contract.');
            }
        }

        $whKeys = array_filter(array_keys($context), static fn (string|int $key): bool => is_string($key) && str_starts_with($key, 'wh_'));

        if (! $hasPolicy) {
            if ($whKeys !== []) {
                throw new RendererInvariantViolated('A route has webhook context keys without a webhook policy.');
            }

            return;
        }

        // 7. provider in the fixed set; tolerance present iff provider ≠ github, 30..3600.
        $provider = $context['wh_provider'] ?? null;
        $tolerance = $context['wh_tolerance_s'] ?? null;
        $expected = $provider === 'github' ? ['wh_policy', 'wh_provider'] : ['wh_policy', 'wh_provider', 'wh_tolerance_s'];
        sort($whKeys, SORT_STRING);

        if (! in_array($provider, self::WEBHOOK_PROVIDERS, true) || $whKeys !== $expected
            || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', (string) self::scalar($context['wh_policy'])) !== 1
            || ($provider !== 'github' && (! is_string($tolerance) || preg_match(self::DECIMAL, $tolerance) !== 1 || (int) $tolerance < 30 || (int) $tolerance > 3600))) {
            throw new RendererInvariantViolated('A webhook policy context is outside the contract.');
        }
    }

    private static function walk(mixed $node): void
    {
        if (is_string($node)) {
            if (preg_match('/ask_[0-9a-f]{8}_[0-9A-Za-z]{8}_/', $node) === 1) {
                throw new RendererInvariantViolated('The fragment contains API key material.');
            }

            // A Stripe / Standard Webhooks secret (`whsec_` + at least 16 secret characters).
            if (preg_match('/whsec_[A-Za-z0-9+\/=_-]{16,}/', $node) === 1) {
                throw new RendererInvariantViolated('The fragment contains webhook secret material.');
            }

            return;
        }

        if (! is_array($node)) {
            return;
        }

        foreach ($node as $key => $value) {
            if (is_string($key) && (in_array($key, self::FORBIDDEN_KEYS, true) || ($key === 'forward' && $value === true))) {
                throw new RendererInvariantViolated("The fragment contains the forbidden member {$key}.");
            }

            if (is_string($key) && in_array($key, self::SECRET_KEYS, true)) {
                throw new RendererInvariantViolated("The fragment contains the webhook secret member {$key}.");
            }

            self::walk($value);
        }
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }

    private static function integer(mixed $value): int
    {
        if (! is_int($value)) {
            throw new LogicException('A webhook policy has no integer max_body_bytes.');
        }

        return $value;
    }

    private static function scalar(mixed $value): string|int
    {
        return is_int($value) || is_string($value) ? $value : '';
    }
}
