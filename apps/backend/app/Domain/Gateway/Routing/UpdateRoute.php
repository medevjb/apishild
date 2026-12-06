<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Routing;

use App\Domain\Audit\AuditLogger;
use App\Domain\Gateway\Spec\Spec;
use App\Http\Errors\ApiException;
use App\Models\GatewayRoute;
use App\Models\User;
use App\Support\Database\AdvisoryLock;
use App\Support\Database\OptimisticLock;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Updates a route; grammar and the collision rule are checked against the resulting
 * state.
 */
final class UpdateRoute
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $changes  subset of name, description, service_id, methods, path_match, path, priority, prefix_rewrite, auth, jwt_issuer_id, policy_ids, retries
     */
    public function handle(User $actor, GatewayRoute $route, array $changes, int $expectedVersion): GatewayRoute
    {
        if (isset($changes['methods']) && is_array($changes['methods'])) {
            /** @var list<string> $methods */
            $methods = array_values($changes['methods']);
            $changes['methods'] = Spec::canonicalMethods($methods);
        }

        try {
            /** @var GatewayRoute */
            return $this->db->transaction(function () use ($actor, $route, $changes, $expectedVersion): GatewayRoute {
                AdvisoryLock::environmentRoutes($this->db, $route->environment_id);
                /** @var GatewayRoute $locked */
                $locked = GatewayRoute::query()->whereKey($route->id)->lockForUpdate()->firstOrFail();

                if ($locked->version !== $expectedVersion) {
                    throw ApiException::staleVersion($locked->version);
                }

                $before = RouteRules::snapshot($locked);

                $locked->load('policyLinks');

                /** @var array{name: string, description: string|null, service_id: string, methods: list<string>, path_match: string, path: string, priority: int, prefix_rewrite: string|null, auth: string, jwt_issuer_id: string|null, retries: array{num_retries: int, per_try_timeout_ms: int}|null, policy_ids: list<string>} $state */
                $state = array_replace([
                    'name' => $locked->name,
                    'description' => $locked->description,
                    'service_id' => $locked->service_id,
                    'methods' => $locked->methods,
                    'path_match' => $locked->path_match,
                    'path' => $locked->path,
                    'priority' => $locked->priority,
                    'prefix_rewrite' => $locked->prefix_rewrite,
                    'auth' => $locked->auth,
                    'jwt_issuer_id' => $locked->jwt_issuer_id,
                    'retries' => $locked->retries,
                    'policy_ids' => $locked->policyIds(),
                ], $changes);

                RouteRules::assertGrammar($state);

                if (array_key_exists('service_id', $changes)) {
                    RouteRules::assertServiceInEnvironment($locked->environment_id, $state['service_id']);
                }

                if (array_key_exists('name', $changes)) {
                    RouteRules::assertNameAvailable($locked->environment_id, $state['name'], $locked->id);
                }

                RouteRules::assertNoCollision($locked->environment_id, $state, $locked->id);
                $policies = RouteRules::assertSecurity($locked->environment_id, $state, $locked->id, array_keys($changes));

                // The text[] and jsonb casts are applied by the model, so set attributes
                // through it. (Only the changed keys: a new model also carries its default
                // attributes.)
                $changed = array_intersect_key($state, $changes);
                unset($changed['policy_ids']);
                $dirty = array_intersect_key((new GatewayRoute)->forceFill($changed)->getAttributes(), $changed);
                OptimisticLock::update($locked, $expectedVersion, $dirty);

                if (array_key_exists('policy_ids', $changes)) {
                    RouteRules::syncPolicies($locked, $policies);
                }

                $locked->refresh();

                $this->audit->record(
                    action: 'route.updated',
                    resourceType: 'route',
                    resourceId: $locked->id,
                    actor: $actor,
                    organizationId: $locked->organization_id,
                    environmentId: $locked->environment_id,
                    before: $before,
                    after: RouteRules::snapshot($locked),
                );

                return $locked;
            });
        } catch (UniqueConstraintViolationException) {
            throw ApiException::conflict('A route with this name already exists in the environment.');
        }
    }
}
