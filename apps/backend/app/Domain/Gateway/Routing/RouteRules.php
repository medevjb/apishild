<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Routing;

use App\Domain\Audit\Snapshot;
use App\Domain\Gateway\Spec\RouteGrammar;
use App\Domain\Gateway\Spec\Spec;
use App\Http\Errors\ApiException;
use App\Models\GatewayPolicy;
use App\Models\GatewayRoute;
use App\Models\JwtIssuer;
use App\Models\RoutePolicy;
use App\Models\Service;
use Illuminate\Support\Str;

/**
 * Route invariants checked under the environment routes advisory lock: the service
 * reference, name uniqueness, field grammar of the resulting state, and the
 * deterministic collision rule (DOMAIN_MODEL §5.3, GW-FWD-03), and the Phase 3 auth,
 * policy and retry rules (DOMAIN_MODEL §6.4, §6.7, API.md §14).
 *
 * @phpstan-type RouteState array{name: string, description: string|null, service_id: string, methods: list<string>, path_match: string, path: string, priority: int, prefix_rewrite: string|null, auth: string, jwt_issuer_id: string|null, retries: array{num_retries: int, per_try_timeout_ms: int}|null, policy_ids: list<string>}
 */
final class RouteRules
{
    public const SERVICE_MESSAGE = 'The selected service is not a service of this environment.';

    public const ISSUER_MESSAGE = 'The selected JWT issuer is not an issuer of this environment.';

    public const POLICY_MESSAGE = 'Every policy must be a policy of this environment.';

    /**
     * Identical message for unknown, deleted, other-environment and other-tenant IDs
     * (T-API-02).
     */
    public static function assertServiceInEnvironment(string $environmentId, string $serviceId): void
    {
        $exists = Str::isUuid($serviceId) && Service::query()
            ->whereKey($serviceId)
            ->where('environment_id', $environmentId)
            ->exists();

        if (! $exists) {
            throw ApiException::fieldInvalid('service_id', self::SERVICE_MESSAGE);
        }
    }

    public static function assertNameAvailable(string $environmentId, string $name, ?string $exceptId = null): void
    {
        $taken = GatewayRoute::query()
            ->where('environment_id', $environmentId)
            ->whereRaw('lower(name) = lower(?)', [$name])
            ->when($exceptId !== null, static fn ($q) => $q->whereKeyNot($exceptId))
            ->exists();

        if ($taken) {
            throw ApiException::fieldInvalid('name', 'A route with this name already exists in the environment.');
        }
    }

    /**
     * @param  RouteState  $state
     */
    public static function assertGrammar(array $state): void
    {
        if (($error = RouteGrammar::methodsError($state['methods'])) !== null) {
            throw ApiException::fieldInvalid('methods', $error);
        }

        if (($error = RouteGrammar::pathError($state['path'], $state['path_match'])) !== null) {
            throw ApiException::fieldInvalid('path', $error);
        }

        if (($error = RouteGrammar::rewriteError($state['prefix_rewrite'], $state['path_match'], $state['path'])) !== null) {
            throw ApiException::fieldInvalid('prefix_rewrite', $error);
        }
    }

    /**
     * 409 route_conflict when another non-deleted route of the environment has the same
     * priority, path_match and byte-equal path with overlapping methods.
     *
     * @param  RouteState  $state
     */
    public static function assertNoCollision(string $environmentId, array $state, ?string $exceptId = null): void
    {
        $conflicts = self::collisions($environmentId, $state, $exceptId);

        if ($conflicts !== []) {
            throw ApiException::routeConflict($conflicts);
        }
    }

    /**
     * The routes that the state would collide with (the `route_conflict` details items),
     * sorted by route id. Used by assertNoCollision() and by the OpenAPI import preview.
     *
     * @param  array{methods: list<string>, path_match: string, path: string, priority: int}  $state
     * @return list<array{route_id: string, name: string, priority: int, path_match: string, path: string, overlapping_methods: list<string>}>
     */
    public static function collisions(string $environmentId, array $state, ?string $exceptId = null): array
    {
        $candidates = GatewayRoute::query()
            ->where('environment_id', $environmentId)
            ->where('priority', $state['priority'])
            ->where('path_match', $state['path_match'])
            ->whereRaw('path = ?::varchar COLLATE "C"', [$state['path']])
            ->when($exceptId !== null, static fn ($q) => $q->whereKeyNot($exceptId))
            ->orderBy('id')
            ->get();

        $conflicts = [];

        foreach ($candidates as $other) {
            $overlap = RouteGrammar::overlap($state['methods'], $other->methods);

            if ($overlap !== []) {
                $conflicts[] = [
                    'route_id' => $other->id,
                    'name' => $other->name,
                    'priority' => $other->priority,
                    'path_match' => $other->path_match,
                    'path' => $other->path,
                    'overlapping_methods' => $overlap,
                ];
            }
        }

        return $conflicts;
    }

    /**
     * Auth, retry and policy rules on the resulting state (under the environment routes
     * lock). Returns the attached policies (id => type) for syncPolicies().
     *
     * @param  RouteState  $state
     * @param  list<string>  $changedFields  request fields, to attribute errors
     * @return array<string, string>
     */
    public static function assertSecurity(string $environmentId, array $state, ?string $routeId, array $changedFields): array
    {
        $routeIds = $routeId === null ? [] : [$routeId];
        $methods = Spec::canonicalMethods($state['methods']);

        if ($state['auth'] === 'jwt') {
            $issuerId = $state['jwt_issuer_id'];
            $exists = is_string($issuerId) && Str::isUuid($issuerId) && JwtIssuer::query()
                ->whereKey($issuerId)
                ->where('environment_id', $environmentId)
                ->exists();

            if (! $exists) {
                throw ApiException::fieldInvalid('jwt_issuer_id', self::ISSUER_MESSAGE);
            }
        } elseif ($state['jwt_issuer_id'] !== null) {
            throw ApiException::fieldInvalid('jwt_issuer_id', 'jwt_issuer_id must be null unless auth is jwt.');
        }

        if ($state['retries'] !== null) {
            if (! Spec::safeMethods($methods)) {
                throw ApiException::rule(422, 'retries_require_safe_methods', 'retries');
            }

            $timeout = Service::query()->whereKey($state['service_id'])->value('request_timeout_ms');

            if (is_numeric($timeout) && $state['retries']['per_try_timeout_ms'] > (int) $timeout) {
                throw ApiException::fieldInvalid('retries.per_try_timeout_ms', "per_try_timeout_ms must not exceed the service's request_timeout_ms ({$timeout}).");
            }
        }

        $ids = $state['policy_ids'];

        if ($ids === []) {
            return [];
        }

        foreach ($ids as $id) {
            if (! Str::isUuid($id)) {
                throw ApiException::fieldInvalid('policy_ids', self::POLICY_MESSAGE);
            }
        }

        $policies = GatewayPolicy::query()
            ->where('environment_id', $environmentId)
            ->whereKey($ids)
            ->orderBy('id')
            ->get();

        if ($policies->count() !== count(array_unique($ids))) {
            throw ApiException::fieldInvalid('policy_ids', self::POLICY_MESSAGE);
        }

        $types = [];

        foreach ($policies as $policy) {
            if (isset($types[$policy->type])) {
                throw ApiException::rule(422, 'policy_type_conflict', 'policy_ids', ['type' => $policy->type]);
            }

            $types[$policy->type] = $policy->id;
        }

        $policyField = in_array('policy_ids', $changedFields, true) ? 'policy_ids' : null;

        foreach ($policies as $policy) {
            if ($policy->type === 'rate_limit' && ($policy->config['key_by'] ?? null) === 'consumer' && $state['auth'] === 'none') {
                throw ApiException::rule(422, 'rate_limit_requires_auth', $policyField ?? (in_array('auth', $changedFields, true) ? 'auth' : 'policy_ids'), ['route_ids' => $routeIds]);
            }

            if ($policy->type === 'cors' && ! Spec::acceptsPreflight($methods)) {
                throw ApiException::rule(422, 'cors_requires_options', $policyField ?? (in_array('methods', $changedFields, true) ? 'methods' : 'policy_ids'), ['route_ids' => $routeIds]);
            }
        }

        $attached = [];

        foreach ($policies as $policy) {
            $attached[$policy->id] = $policy->type;
        }

        return $attached;
    }

    /**
     * Replaces the route's policy set (route_policies rows are hard-deleted).
     *
     * @param  array<string, string>  $policies  id => type
     */
    public static function syncPolicies(GatewayRoute $route, array $policies): void
    {
        RoutePolicy::query()->where('route_id', $route->id)->delete();

        foreach ($policies as $id => $type) {
            RoutePolicy::query()->create([
                'route_id' => $route->id,
                'policy_id' => $id,
                'policy_type' => $type,
                'organization_id' => $route->organization_id,
                'environment_id' => $route->environment_id,
            ]);
        }
    }

    /**
     * Audit snapshot: the route's attributes plus its sorted policy ids.
     *
     * @return array<string, mixed>
     */
    public static function snapshot(GatewayRoute $route): array
    {
        $route->load('policyLinks');

        return Snapshot::of($route) + ['policy_ids' => $route->policyIds()];
    }
}
