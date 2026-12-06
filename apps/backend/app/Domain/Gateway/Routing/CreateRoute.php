<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Routing;

use App\Domain\Audit\AuditLogger;
use App\Domain\Gateway\Spec\Limits;
use App\Domain\Gateway\Spec\Spec;
use App\Http\Errors\ApiException;
use App\Models\Environment;
use App\Models\GatewayRoute;
use App\Models\User;
use App\Support\Database\AdvisoryLock;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Creates a route (FR-04). All checks run under the environment routes advisory lock,
 * so two concurrent creates cannot both pass the collision check.
 *
 * @phpstan-import-type RouteState from RouteRules
 */
final class CreateRoute
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  RouteState  $data
     * @param  array<string, string>  $auditContext  extra `after` members of the route.created
     *                                               row (OpenAPI import: source, document_sha256)
     */
    public function handle(User $actor, Environment $environment, array $data, array $auditContext = []): GatewayRoute
    {
        $data += ['auth' => 'none', 'jwt_issuer_id' => null, 'retries' => null, 'policy_ids' => []];
        $data['methods'] = Spec::canonicalMethods($data['methods']);
        RouteRules::assertGrammar($data);

        try {
            /** @var GatewayRoute */
            return $this->db->transaction(function () use ($actor, $environment, $data, $auditContext): GatewayRoute {
                AdvisoryLock::environmentRoutes($this->db, $environment->id);
                /** @var Environment $parent */
                $parent = Environment::query()->whereKey($environment->id)->sharedLock()->firstOrFail();

                RouteRules::assertServiceInEnvironment($parent->id, $data['service_id']);

                if (GatewayRoute::query()->where('environment_id', $parent->id)->count() >= Limits::ROUTES) {
                    throw ApiException::limitExceeded('routes', Limits::ROUTES);
                }

                RouteRules::assertNameAvailable($parent->id, $data['name']);
                RouteRules::assertNoCollision($parent->id, $data);
                $policies = RouteRules::assertSecurity($parent->id, $data, null, ['policy_ids']);

                $attributes = $data;
                unset($attributes['policy_ids']);

                $route = GatewayRoute::query()->create([
                    'organization_id' => $parent->organization_id,
                    'environment_id' => $parent->id,
                ] + $attributes);
                RouteRules::syncPolicies($route, $policies);
                $route->refresh();

                $this->audit->record(
                    action: 'route.created',
                    resourceType: 'route',
                    resourceId: $route->id,
                    actor: $actor,
                    organizationId: $route->organization_id,
                    environmentId: $route->environment_id,
                    after: RouteRules::snapshot($route) + $auditContext,
                );

                return $route;
            });
        } catch (UniqueConstraintViolationException) {
            throw ApiException::conflict('A route with this name already exists in the environment.');
        }
    }
}
