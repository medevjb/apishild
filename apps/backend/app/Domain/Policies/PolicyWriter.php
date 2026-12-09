<?php

declare(strict_types=1);

namespace App\Domain\Policies;

use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\Snapshot;
use App\Domain\Gateway\Spec\Limits;
use App\Domain\Gateway\Spec\Spec;
use App\Domain\Webhooks\WebhookSecretSync;
use App\Domain\Webhooks\WebhookSecretWriter;
use App\Http\Errors\ApiException;
use App\Models\Environment;
use App\Models\GatewayPolicy;
use App\Models\GatewayRoute;
use App\Models\User;
use App\Support\Database\AdvisoryLock;
use App\Support\Database\OptimisticLock;
use App\Support\Database\UniqueName;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Policy create, update and delete (FR-07, DOMAIN_MODEL §6.4). Config is stored in its
 * canonical form. A policy reaches the gateway only through route `policy_ids` and a
 * publish. Writes run under the environment routes lock, so attachment checks cannot race.
 */
final class PolicyWriter
{
    private const DUPLICATE = 'A policy with this name already exists in the environment.';

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLogger $audit,
        private readonly WebhookSecretWriter $webhookSecrets,
        private readonly WebhookSecretSync $webhookSync,
    ) {}

    /**
     * @param  array{name: string, description?: string|null, type: string, config: mixed}  $data
     */
    public function create(User $actor, Environment $environment, array $data): GatewayPolicy
    {
        $config = PolicyConfig::canonical($data['type'], $data['config']);

        try {
            /** @var GatewayPolicy */
            return $this->db->transaction(function () use ($actor, $environment, $data, $config): GatewayPolicy {
                AdvisoryLock::environmentRoutes($this->db, $environment->id);
                /** @var Environment $parent */
                $parent = Environment::query()->whereKey($environment->id)->sharedLock()->firstOrFail();

                if (GatewayPolicy::query()->where('environment_id', $parent->id)->count() >= Limits::POLICIES) {
                    throw ApiException::limitExceeded('policies', Limits::POLICIES);
                }

                UniqueName::assertAvailable(GatewayPolicy::class, $parent->id, $data['name'], null, self::DUPLICATE);

                $policy = GatewayPolicy::query()->create([
                    'organization_id' => $parent->organization_id,
                    'environment_id' => $parent->id,
                    'type' => $data['type'],
                    'name' => $data['name'],
                    'description' => $data['description'] ?? null,
                    'config' => $config,
                ]);
                $policy->refresh();

                $this->audit->record(
                    action: 'policy.created',
                    resourceType: 'policy',
                    resourceId: $policy->id,
                    actor: $actor,
                    organizationId: $policy->organization_id,
                    environmentId: $policy->environment_id,
                    after: Snapshot::of($policy),
                );

                return $policy;
            });
        } catch (UniqueConstraintViolationException) {
            throw ApiException::conflict(self::DUPLICATE);
        }
    }

    /**
     * @param  array{name?: string, description?: string|null, config?: mixed}  $changes
     */
    public function update(User $actor, GatewayPolicy $policy, array $changes, int $expectedVersion): GatewayPolicy
    {
        // `type` never changes: the config is validated against the stored type.
        if (array_key_exists('config', $changes)) {
            $changes['config'] = PolicyConfig::canonical($policy->type, $changes['config']);
        }

        try {
            /** @var GatewayPolicy */
            return $this->db->transaction(function () use ($actor, $policy, $changes, $expectedVersion): GatewayPolicy {
                AdvisoryLock::environmentRoutes($this->db, $policy->environment_id);
                /** @var GatewayPolicy $locked */
                $locked = GatewayPolicy::query()->whereKey($policy->id)->lockForUpdate()->firstOrFail();
                $before = Snapshot::of($locked);

                if ($locked->version === $expectedVersion) {
                    // A webhook_signature policy's provider is immutable (DOMAIN_MODEL §8.1).
                    if ($locked->type === 'webhook_signature' && isset($changes['config'])
                        && ($changes['config']['provider'] ?? null) !== ($locked->config['provider'] ?? null)) {
                        throw ApiException::fieldInvalid('config.provider', 'The provider cannot change; create a new policy instead.');
                    }

                    if (isset($changes['name'])) {
                        UniqueName::assertAvailable(GatewayPolicy::class, $locked->environment_id, $changes['name'], $locked->id, self::DUPLICATE);
                    }

                    // Every attached route is re-checked on every update, against the config
                    // that will be stored (openapi updatePolicy).
                    self::assertAttachable($locked, $changes['config'] ?? $locked->config);
                }

                // jsonb goes through the model cast (the update is a raw builder call).
                $dirty = array_intersect_key((new GatewayPolicy)->forceFill($changes)->getAttributes(), $changes);
                OptimisticLock::update($locked, $expectedVersion, $dirty);
                $locked->refresh();

                $this->audit->record(
                    action: 'policy.updated',
                    resourceType: 'policy',
                    resourceId: $locked->id,
                    actor: $actor,
                    organizationId: $locked->organization_id,
                    environmentId: $locked->environment_id,
                    before: $before,
                    after: Snapshot::of($locked),
                );

                return $locked;
            });
        } catch (UniqueConstraintViolationException) {
            throw ApiException::conflict(self::DUPLICATE);
        }
    }

    public function delete(User $actor, GatewayPolicy $policy): void
    {
        $this->db->transaction(function () use ($actor, $policy): void {
            AdvisoryLock::environmentRoutes($this->db, $policy->environment_id);
            /** @var GatewayPolicy $locked */
            $locked = GatewayPolicy::query()->whereKey($policy->id)->lockForUpdate()->firstOrFail();

            $routeIds = self::attachedRouteIds($locked->id);

            if ($routeIds !== []) {
                throw ApiException::resourceInUse($routeIds);
            }

            $before = Snapshot::of($locked);

            // A deleted webhook_signature policy's active secrets are revoked in the same
            // transaction and its Redis record is deleted after commit (DOMAIN_MODEL §8.1).
            if ($locked->type === 'webhook_signature') {
                $this->webhookSecrets->revokeAllFor($actor, $locked);
            }

            $locked->delete();
            $locked->refresh();

            if ($locked->type === 'webhook_signature') {
                $this->webhookSync->afterCommit([$locked->id]);
            }

            $this->audit->record(
                action: 'policy.deleted',
                resourceType: 'policy',
                resourceId: $locked->id,
                actor: $actor,
                organizationId: $locked->organization_id,
                environmentId: $locked->environment_id,
                before: $before,
                after: Snapshot::of($locked),
            );
        });
    }

    /**
     * @return list<string> non-deleted routes using the policy, sorted
     */
    public static function attachedRouteIds(string $policyId): array
    {
        /** @var list<string> */
        return GatewayRoute::query()
            ->whereIn('routes.id', static fn ($q) => $q->select('route_id')->from('route_policies')->where('policy_id', $policyId))
            ->orderBy('routes.id')
            ->pluck('routes.id')
            ->all();
    }

    /**
     * Re-checks the route attachment rules against every non-deleted attached route, in the
     * caller's transaction and under the environment routes lock (openapi updatePolicy):
     * a rate_limit keyed by consumer needs `auth` ≠ none, and a cors policy needs routes
     * that accept OPTIONS (or `*`). The rules mirror RouteRules and the publish-time
     * ConfigurationValidator, so a policy update never leaves a draft that validate rejects.
     * Each error lists every route that breaks the rule.
     *
     * @param  array<string, mixed>  $config  the config that will be stored
     */
    private static function assertAttachable(GatewayPolicy $policy, array $config): void
    {
        // ip and webhook_signature policies attach to any route (DOMAIN_MODEL §6.4, §8.1).
        if ($policy->type === 'ip' || $policy->type === 'webhook_signature') {
            return;
        }

        $routes = GatewayRoute::query()
            ->whereIn('routes.id', static fn ($q) => $q->select('route_id')->from('route_policies')->where('policy_id', $policy->id))
            ->orderBy('routes.id')
            ->get(['routes.id', 'routes.auth', 'routes.methods']);

        if ($policy->type === 'rate_limit' && ($config['key_by'] ?? null) === 'consumer') {
            /** @var list<string> $routeIds */
            $routeIds = $routes->filter(static fn (GatewayRoute $route): bool => $route->auth === 'none')->pluck('id')->values()->all();

            if ($routeIds !== []) {
                throw ApiException::rule(422, 'rate_limit_requires_auth', 'config.key_by', ['route_ids' => $routeIds]);
            }
        }

        if ($policy->type === 'cors') {
            /** @var list<string> $routeIds */
            $routeIds = $routes->reject(static fn (GatewayRoute $route): bool => Spec::acceptsPreflight($route->methods))->pluck('id')->values()->all();

            if ($routeIds !== []) {
                // The routes, not the config, are at fault: no field; the routes are in details.
                throw ApiException::rule(422, 'cors_requires_options', null, ['route_ids' => $routeIds]);
            }
        }
    }
}
