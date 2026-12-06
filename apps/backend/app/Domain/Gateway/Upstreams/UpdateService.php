<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Upstreams;

use App\Domain\Audit\AuditLogger;
use App\Http\Errors\ApiException;
use App\Models\Service;
use App\Models\User;
use App\Support\Database\AdvisoryLock;
use App\Support\Database\OptimisticLock;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Updates a service; `targets`, when present, replaces the whole set.
 */
final class UpdateService
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLogger $audit,
        private readonly TargetDestinations $destinations,
    ) {}

    /**
     * @param  array{name?: string, description?: string|null, connect_timeout_ms?: int, request_timeout_ms?: int, health_check?: array{path: string, interval_seconds: int, timeout_ms: int, healthy_threshold: int, unhealthy_threshold: int}|null}  $changes
     * @param  list<array{host: string, port: int, weight?: int}>|null  $targets
     */
    public function handle(User $actor, Service $service, array $changes, ?array $targets, int $expectedVersion): Service
    {
        if (array_key_exists('health_check', $changes)) {
            ServiceWriter::assertHealthCheck($changes['health_check']);
        }

        if ($targets !== null) {
            ServiceWriter::assertTargetShape($targets);
            $this->destinations->assertAllowed($targets);
        }

        try {
            /** @var Service */
            return $this->db->transaction(function () use ($actor, $service, $changes, $targets, $expectedVersion): Service {
                AdvisoryLock::environmentRoutes($this->db, $service->environment_id);
                /** @var Service $locked */
                $locked = Service::query()->whereKey($service->id)->lockForUpdate()->firstOrFail();
                $before = ServiceSnapshot::of($locked);

                if (isset($changes['name']) && $locked->version === $expectedVersion) {
                    ServiceWriter::assertNameAvailable($locked->environment_id, $changes['name'], $locked->id);
                }

                if (isset($changes['request_timeout_ms']) && $locked->version === $expectedVersion) {
                    ServiceWriter::assertRetriesFit($locked, $changes['request_timeout_ms']);
                }

                // jsonb goes through the model cast (the update is a raw builder call).
                $dirty = array_intersect_key((new Service)->forceFill($changes)->getAttributes(), $changes);
                OptimisticLock::update($locked, $expectedVersion, $dirty);

                if ($targets !== null) {
                    ServiceWriter::replaceTargets($locked, $targets);
                }

                $locked->refresh();

                $this->audit->record(
                    action: 'service.updated',
                    resourceType: 'service',
                    resourceId: $locked->id,
                    actor: $actor,
                    organizationId: $locked->organization_id,
                    environmentId: $locked->environment_id,
                    before: $before,
                    after: ServiceSnapshot::of($locked),
                );

                return $locked;
            });
        } catch (UniqueConstraintViolationException) {
            throw ApiException::conflict('A service with this name already exists in the environment.');
        }
    }
}
