<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Upstreams;

use App\Domain\Audit\AuditLogger;
use App\Http\Errors\ApiException;
use App\Models\GatewayRoute;
use App\Models\Service;
use App\Models\User;
use App\Support\Database\AdvisoryLock;
use Illuminate\Database\ConnectionInterface;

/**
 * Soft-deletes a service; 409 `resource_in_use` while non-deleted routes reference it
 * (checked under the environment routes lock, so no route can be attached concurrently).
 */
final class DeleteService
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(User $actor, Service $service): void
    {
        $this->db->transaction(function () use ($actor, $service): void {
            AdvisoryLock::environmentRoutes($this->db, $service->environment_id);
            /** @var Service $locked */
            $locked = Service::query()->whereKey($service->id)->lockForUpdate()->firstOrFail();

            /** @var list<string> $routeIds */
            $routeIds = GatewayRoute::query()->where('service_id', $locked->id)->orderBy('id')->pluck('id')->all();

            if ($routeIds !== []) {
                throw ApiException::resourceInUse($routeIds);
            }

            $before = ServiceSnapshot::of($locked);
            $locked->delete();
            $locked->refresh();

            $this->audit->record(
                action: 'service.deleted',
                resourceType: 'service',
                resourceId: $locked->id,
                actor: $actor,
                organizationId: $locked->organization_id,
                environmentId: $locked->environment_id,
                before: $before,
                after: ServiceSnapshot::of($locked),
            );
        });
    }
}
