<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Routing;

use App\Domain\Audit\AuditLogger;
use App\Models\GatewayRoute;
use App\Models\User;
use App\Support\Database\AdvisoryLock;
use Illuminate\Database\ConnectionInterface;

/**
 * Soft-deletes a route; the gateway keeps serving it until the next publish.
 */
final class DeleteRoute
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(User $actor, GatewayRoute $route): void
    {
        $this->db->transaction(function () use ($actor, $route): void {
            AdvisoryLock::environmentRoutes($this->db, $route->environment_id);
            /** @var GatewayRoute $locked */
            $locked = GatewayRoute::query()->whereKey($route->id)->lockForUpdate()->firstOrFail();
            $before = RouteRules::snapshot($locked);

            // Attachments are hard-deleted with the route (DOMAIN_MODEL §6.5).
            RouteRules::syncPolicies($locked, []);
            $locked->delete();
            $locked->refresh();

            $this->audit->record(
                action: 'route.deleted',
                resourceType: 'route',
                resourceId: $locked->id,
                actor: $actor,
                organizationId: $locked->organization_id,
                environmentId: $locked->environment_id,
                before: $before,
                after: RouteRules::snapshot($locked),
            );
        });
    }
}
