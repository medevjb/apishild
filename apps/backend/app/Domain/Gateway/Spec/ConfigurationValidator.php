<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Spec;

use App\Domain\Gateway\Destinations\DestinationReason;
use App\Domain\Gateway\Destinations\DestinationValidator;
use App\Domain\Gateway\Destinations\UpstreamHost;
use App\Domain\Gateway\Rendering\CanonicalJson;
use App\Domain\Gateway\Rendering\EnvoyFragmentRenderer;
use App\Domain\JwtIssuers\JwksInvalid;
use App\Domain\JwtIssuers\JwksNormalizer;
use App\Domain\Policies\PolicyConfig;
use App\Http\Errors\ApiException;
use App\Models\GatewayPolicy;
use App\Models\JwtIssuer;

/**
 * Full domain validation of a spec (draft or rolled-back snapshot, upgraded to
 * schema_version 2): structure, field grammar, references, route collisions, limits,
 * destination rules with live DNS, and the Phase 3 rules (DOMAIN_MODEL §6.10). Returns
 * problems; an empty list means the spec can be rendered safely.
 *
 * @phpstan-import-type SpecArray from Spec
 * @phpstan-import-type RouteArray from Spec
 * @phpstan-import-type JwtIssuerArray from Spec
 * @phpstan-import-type PolicyArray from Spec
 */
final class ConfigurationValidator
{
    public function __construct(private readonly DestinationValidator $destinations) {}

    /**
     * @param  array<mixed>  $spec
     * @return list<ConfigurationProblem>
     */
    public function validate(array $spec): array
    {
        $spec = Spec::upgrade($spec);
        $environmentId = is_array($spec['environment'] ?? null) && is_string($spec['environment']['id'] ?? null)
            ? $spec['environment']['id'] : '00000000-0000-0000-0000-000000000000';

        if (! SpecShape::isValid($spec)) {
            return [new ConfigurationProblem('validation_failed', 'The configuration snapshot is malformed.', 'environment', $environmentId, null)];
        }

        /** @var SpecArray $spec */
        $problems = [];

        if (count($spec['services']) > Limits::SERVICES) {
            $problems[] = new ConfigurationProblem('limit_exceeded', 'An environment can have at most '.Limits::SERVICES.' services.', 'environment', $environmentId, 'services');
        }

        if (count($spec['routes']) > Limits::ROUTES) {
            $problems[] = new ConfigurationProblem('limit_exceeded', 'An environment can have at most '.Limits::ROUTES.' routes.', 'environment', $environmentId, 'routes');
        }

        $services = [];

        foreach ($spec['services'] as $service) {
            $services[$service['id']] = $service;
            array_push($problems, ...$this->serviceProblems($service));
        }

        $serviceIds = array_fill_keys(array_keys($services), true);
        $issuers = [];

        foreach ($spec['jwt_issuers'] as $issuer) {
            $issuers[$issuer['id']] = $issuer;
            array_push($problems, ...self::issuerProblems($issuer));
        }

        $policies = [];

        foreach ($spec['policies'] as $policy) {
            $policies[$policy['id']] = $policy;
            array_push($problems, ...self::policyProblems($policy));
        }

        array_push($problems, ...self::foreignReferences($environmentId, array_keys($issuers), array_keys($policies)));

        foreach ($spec['routes'] as $route) {
            $id = $route['id'];
            $add = static function (string $code, string $message, ?string $field) use (&$problems, $id): void {
                $problems[] = new ConfigurationProblem($code, $message, 'route', $id, $field);
            };

            if (! isset($serviceIds[$route['service_id']])) {
                $add('reference_invalid', 'The route targets a service that is not part of this environment.', 'service_id');
            }

            if (($error = RouteGrammar::methodsError($route['methods'])) !== null) {
                $add('validation_failed', $error, 'methods');
            }

            if (! in_array($route['path_match'], ['prefix', 'exact'], true)) {
                $add('validation_failed', 'path_match must be "prefix" or "exact".', 'path_match');
            } elseif (($error = RouteGrammar::pathError($route['path'], $route['path_match'])) !== null) {
                $add('validation_failed', $error, 'path');
            } elseif (($error = RouteGrammar::rewriteError($route['prefix_rewrite'], $route['path_match'], $route['path'])) !== null) {
                $add('validation_failed', $error, 'prefix_rewrite');
            }

            if ($route['priority'] < 0 || $route['priority'] > 1000) {
                $add('validation_failed', 'priority must be between 0 and 1000.', 'priority');
            }

            if (! self::validName($route['name'])) {
                $add('validation_failed', 'The name must be 1 to 120 characters.', 'name');
            }

            foreach (self::securityProblems($route, $services[$route['service_id']] ?? null, $issuers, $policies) as [$code, $message, $field]) {
                $add($code, $message, $field);
            }
        }

        array_push($problems, ...self::collisions($spec['routes']));

        return ConfigurationProblem::sort($problems);
    }

    /**
     * @param  array{id: string, name: string, protocol: string, connect_timeout_ms: int, request_timeout_ms: int, health_check: array{path: string, interval_seconds: int, timeout_ms: int, healthy_threshold: int, unhealthy_threshold: int}|null, targets: list<array{host: string, port: int, weight: int}>}  $service
     * @return list<ConfigurationProblem>
     */
    private function serviceProblems(array $service): array
    {
        $problems = [];
        $id = $service['id'];
        $add = static function (string $code, string $message, ?string $field, ?DestinationReason $reason = null) use (&$problems, $id): void {
            $problems[] = new ConfigurationProblem($code, $message, 'service', $id, $field, $reason);
        };

        if (! self::validName($service['name'])) {
            $add('validation_failed', 'The name must be 1 to 120 characters.', 'name');
        }

        if ($service['protocol'] !== 'http1') {
            $add('validation_failed', 'protocol must be "http1".', 'protocol');
        }

        if ($service['connect_timeout_ms'] < 100 || $service['connect_timeout_ms'] > 10000) {
            $add('validation_failed', 'connect_timeout_ms must be between 100 and 10000.', 'connect_timeout_ms');
        }

        if ($service['request_timeout_ms'] < 100 || $service['request_timeout_ms'] > 300000) {
            $add('validation_failed', 'request_timeout_ms must be between 100 and 300000.', 'request_timeout_ms');
        }

        if (($error = self::healthCheckError($service['health_check'])) !== null) {
            $add('validation_failed', $error[1], $error[0]);
        }

        $targets = $service['targets'];

        if ($targets === []) {
            $add('validation_failed', 'A service needs at least one target.', 'targets');
        } elseif (count($targets) > Limits::TARGETS) {
            $add('limit_exceeded', 'A service can have at most '.Limits::TARGETS.' targets.', 'targets');
        }

        $seen = [];

        foreach ($targets as $i => $target) {
            $key = $target['host'].':'.$target['port'];

            if (isset($seen[$key])) {
                $add('validation_failed', 'Targets must be unique by host and port.', "targets.{$i}.host");
            }

            $seen[$key] = true;

            if ($target['weight'] < 1 || $target['weight'] > 100) {
                $add('validation_failed', 'weight must be between 1 and 100.', "targets.{$i}.weight");
            }

            if (! UpstreamHost::isValid($target['host'])) {
                $add('validation_failed', DestinationReason::Syntax->message(), "targets.{$i}.host");

                continue;
            }

            $reason = $this->destinations->check($target['host'], $target['port']);

            if ($reason !== null) {
                $add('destination_not_allowed', $reason->message(), "targets.{$i}.".$reason->field(), $reason);
            }
        }

        return $problems;
    }

    /**
     * Route collision rule (DOMAIN_MODEL §5.3), applied to the whole snapshot.
     *
     * @param  list<RouteArray>  $routes
     * @return list<ConfigurationProblem>
     */
    private static function collisions(array $routes): array
    {
        $problems = [];

        foreach ($routes as $i => $a) {
            foreach ($routes as $j => $b) {
                if ($i === $j || $a['priority'] !== $b['priority'] || $a['path_match'] !== $b['path_match'] || $a['path'] !== $b['path']) {
                    continue;
                }

                if (RouteGrammar::overlap($a['methods'], $b['methods']) !== []) {
                    $problems[] = new ConfigurationProblem('route_conflict', "Matches the same requests as route {$b['id']}.", 'route', $a['id'], 'path');
                }
            }
        }

        return $problems;
    }

    private static function validName(string $name): bool
    {
        return trim($name) !== '' && mb_strlen($name) <= 120;
    }

    /**
     * Service health check (DOMAIN_MODEL §6.6). Returns [field, message] or null.
     *
     * @param  array{path: string, interval_seconds: int, timeout_ms: int, healthy_threshold: int, unhealthy_threshold: int}|null  $check
     * @return array{string, string}|null
     */
    public static function healthCheckError(?array $check): ?array
    {
        if ($check === null) {
            return null;
        }

        if (RouteGrammar::pathError($check['path'], 'exact') !== null) {
            return ['health_check.path', 'The health check path must be a route path such as /healthz.'];
        }

        foreach ([['interval_seconds', 5, 300], ['timeout_ms', 100, 10000], ['healthy_threshold', 1, 10], ['unhealthy_threshold', 1, 10]] as [$field, $min, $max]) {
            if ($check[$field] < $min || $check[$field] > $max) {
                return ["health_check.{$field}", "{$field} must be between {$min} and {$max}."];
            }
        }

        if ($check['timeout_ms'] >= $check['interval_seconds'] * 1000) {
            return ['health_check.timeout_ms', 'timeout_ms must be less than interval_seconds × 1000.'];
        }

        return null;
    }

    /**
     * Route auth, policy and retry rules (DOMAIN_MODEL §6.4, §6.7). Returns
     * [code, message, field] triples.
     *
     * @param  RouteArray  $route
     * @param  array{request_timeout_ms: int}|null  $service
     * @param  array<string, JwtIssuerArray>  $issuers
     * @param  array<string, PolicyArray>  $policies
     * @return list<array{string, string, string}>
     */
    private static function securityProblems(array $route, ?array $service, array $issuers, array $policies): array
    {
        $problems = [];
        $methods = Spec::canonicalMethods($route['methods']);

        if (! in_array($route['auth'], ['none', 'api_key', 'jwt'], true)) {
            $problems[] = ['validation_failed', 'auth must be none, api_key or jwt.', 'auth'];
        } elseif ($route['auth'] === 'jwt') {
            if ($route['jwt_issuer_id'] === null || ! isset($issuers[$route['jwt_issuer_id']])) {
                $problems[] = ['reference_invalid', 'The route references a JWT issuer that is not part of this configuration.', 'jwt_issuer_id'];
            }
        } elseif ($route['jwt_issuer_id'] !== null) {
            $problems[] = ['validation_failed', 'jwt_issuer_id must be null unless auth is jwt.', 'jwt_issuer_id'];
        }

        if (count($route['policy_ids']) !== count(array_unique($route['policy_ids'])) || count($route['policy_ids']) > 4) {
            $problems[] = ['validation_failed', 'policy_ids must be at most 4 distinct policies.', 'policy_ids'];
        }

        $types = [];

        foreach ($route['policy_ids'] as $policyId) {
            $policy = $policies[$policyId] ?? null;

            if ($policy === null) {
                $problems[] = ['reference_invalid', 'The route references a policy that is not part of this configuration.', 'policy_ids'];

                continue;
            }

            if (isset($types[$policy['type']])) {
                $problems[] = ['policy_type_conflict', 'A route can have at most one policy of each type.', 'policy_ids'];
            }

            $types[$policy['type']] = true;

            if ($policy['type'] === 'rate_limit' && ($policy['config']['key_by'] ?? null) === 'consumer' && $route['auth'] === 'none') {
                $problems[] = ['rate_limit_requires_auth', 'A rate limit keyed by consumer needs a route with api_key or jwt authentication.', 'policy_ids'];
            }

            if ($policy['type'] === 'cors' && ! Spec::acceptsPreflight($methods)) {
                $problems[] = ['cors_requires_options', 'A CORS policy needs a route that accepts OPTIONS (or any method).', 'policy_ids'];
            }
        }

        $retries = $route['retries'];

        if ($retries !== null) {
            if (! Spec::safeMethods($methods)) {
                $problems[] = ['retries_require_safe_methods', 'Retries are only allowed on routes whose methods are a subset of GET, HEAD and OPTIONS.', 'retries'];
            }

            if ($retries['num_retries'] < 1 || $retries['num_retries'] > 3) {
                $problems[] = ['validation_failed', 'num_retries must be between 1 and 3.', 'retries.num_retries'];
            }

            if ($retries['per_try_timeout_ms'] < 100 || $retries['per_try_timeout_ms'] > 60000) {
                $problems[] = ['validation_failed', 'per_try_timeout_ms must be between 100 and 60000.', 'retries.per_try_timeout_ms'];
            } elseif ($service !== null && $retries['per_try_timeout_ms'] > $service['request_timeout_ms']) {
                $problems[] = ['validation_failed', "per_try_timeout_ms must not exceed the service's request_timeout_ms.", 'retries.per_try_timeout_ms'];
            }
        }

        return $problems;
    }

    /**
     * @param  JwtIssuerArray  $issuer
     * @return list<ConfigurationProblem>
     */
    private static function issuerProblems(array $issuer): array
    {
        $problems = [];
        $add = static function (string $code, string $message, string $field) use (&$problems, $issuer): void {
            $problems[] = new ConfigurationProblem($code, $message, 'jwt_issuer', $issuer['id'], $field);
        };

        if (preg_match('/^[\x21-\x7E]{1,512}$/', $issuer['issuer']) !== 1) {
            $add('validation_failed', 'The issuer must be 1 to 512 printable ASCII characters.', 'issuer');
        }

        $audiences = $issuer['audiences'];

        if ($audiences === [] || count($audiences) > 5 || count(array_unique($audiences)) !== count($audiences)
            || array_filter($audiences, static fn (string $a): bool => preg_match('/^[\x21-\x7E]{1,256}$/', $a) !== 1) !== []) {
            $add('validation_failed', 'audiences must be 1 to 5 distinct printable ASCII strings.', 'audiences');
        }

        $algorithms = $issuer['algorithms'];

        if ($algorithms === [] || array_diff($algorithms, ['ES256', 'ES384', 'PS256', 'RS256', 'RS384', 'RS512']) !== [] || count(array_unique($algorithms)) !== count($algorithms)) {
            $add('validation_failed', 'algorithms must be distinct values of RS256, RS384, RS512, ES256, ES384, PS256.', 'algorithms');
        }

        if ($issuer['clock_skew_seconds'] < 0 || $issuer['clock_skew_seconds'] > 300) {
            $add('validation_failed', 'clock_skew_seconds must be between 0 and 300.', 'clock_skew_seconds');
        }

        // The stored JWKS must already be in normalised form (re-checked because a
        // rolled-back snapshot is data, not trusted code).
        try {
            $normalized = JwksNormalizer::normalize($issuer['jwks']);

            if (CanonicalJson::encode($normalized['jwks']) !== CanonicalJson::encode($issuer['jwks']) || $normalized['dropped'] !== 0) {
                $add('validation_failed', 'The stored JWKS is not in normalised form.', 'jwks');
            } elseif (! hash_equals($normalized['digest'], $issuer['jwks_digest'])) {
                $add('validation_failed', 'The JWKS digest does not match the keys.', 'jwks_digest');
            } elseif (EnvoyFragmentRenderer::renderedKeys($issuer) === []) {
                $add('jwks_no_usable_keys', 'No key of the JWKS can verify any of the allowed algorithms.', 'jwks');
            }
        } catch (JwksInvalid) {
            $add('validation_failed', 'The stored JWKS has no usable keys.', 'jwks');
        }

        return $problems;
    }

    /**
     * @param  PolicyArray  $policy
     * @return list<ConfigurationProblem>
     */
    private static function policyProblems(array $policy): array
    {
        if (! in_array($policy['type'], PolicyConfig::TYPES, true)) {
            return [new ConfigurationProblem('validation_failed', 'The policy type must be rate_limit, ip, cors or webhook_signature.', 'policy', $policy['id'], 'type')];
        }

        try {
            $canonical = PolicyConfig::canonical($policy['type'], $policy['config']);
        } catch (ApiException $e) {
            $field = array_key_first($e->fields) ?? 'config';

            return [new ConfigurationProblem('validation_failed', 'The policy config is invalid.', 'policy', $policy['id'], (string) $field)];
        }

        if (CanonicalJson::encode($canonical) !== CanonicalJson::encode($policy['config'])) {
            return [new ConfigurationProblem('validation_failed', 'The policy config is not in canonical form.', 'policy', $policy['id'], 'config')];
        }

        return [];
    }

    /**
     * Issuers and policies in a spec must belong to its environment (provider names are
     * global in jwt.json, so a foreign issuer would collide across tenants).
     *
     * @param  list<string>  $issuerIds
     * @param  list<string>  $policyIds
     * @return list<ConfigurationProblem>
     */
    private static function foreignReferences(string $environmentId, array $issuerIds, array $policyIds): array
    {
        $problems = [];

        if ($issuerIds !== []) {
            $own = JwtIssuer::withTrashed()->where('environment_id', $environmentId)->whereKey($issuerIds)->pluck('id')->all();

            foreach (array_diff($issuerIds, $own) as $id) {
                $problems[] = new ConfigurationProblem('reference_invalid', 'The JWT issuer is not an issuer of this environment.', 'jwt_issuer', (string) $id, 'id');
            }
        }

        if ($policyIds !== []) {
            $own = GatewayPolicy::withTrashed()->where('environment_id', $environmentId)->whereKey($policyIds)->pluck('id')->all();

            foreach (array_diff($policyIds, $own) as $id) {
                $problems[] = new ConfigurationProblem('reference_invalid', 'The policy is not a policy of this environment.', 'policy', (string) $id, 'id');
            }
        }

        return $problems;
    }
}
