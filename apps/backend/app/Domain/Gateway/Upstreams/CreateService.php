<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Upstreams;

use App\Domain\Audit\AuditLogger;
use App\Domain\Gateway\Spec\Limits;
use App\Http\Errors\ApiException;
use App\Models\Environment;
use App\Models\Service;
use App\Models\User;
use App\Support\Database\AdvisoryLock;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Creates a service with its targets (FR-03). Destinations are checked before the
 * transaction (DNS); limits and name uniqueness under the environment routes lock.
 */
final class CreateService
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLogger $audit,
        private readonly TargetDestinations $destinations,
    ) {}

    /**
     * @param  array{name: string, description?: string|null, protocol?: string, connect_timeout_ms?: int, request_timeout_ms?: int, health_check?: array{path: string, interval_seconds: int, timeout_ms: int, healthy_threshold: int, unhealthy_threshold: int}|null, targets: list<array{host: string, port: int, weight?: int}>}  $data
     */
    public function handle(User $actor, Environment $environment, array $data): Service
    {
        ServiceWriter::assertHealthCheck($data['health_check'] ?? null);
        ServiceWriter::assertTargetShape($data['targets']);
        $this->destinations->assertAllowed($data['targets']);

        try {
            /** @var Service */
            return $this->db->transaction(function () use ($actor, $environment, $data): Service {
                AdvisoryLock::environmentRoutes($this->db, $environment->id);
                /** @var Environment $parent */
                $parent = Environment::query()->whereKey($environment->id)->sharedLock()->firstOrFail();

                if (Service::query()->where('environment_id', $parent->id)->count() >= Limits::SERVICES) {
                    throw ApiException::limitExceeded('services', Limits::SERVICES);
                }

                ServiceWriter::assertNameAvailable($parent->id, $data['name']);

                $service = Service::query()->create([
                    'organization_id' => $parent->organization_id,
                    'environment_id' => $parent->id,
                    'name' => $data['name'],
                    'description' => $data['description'] ?? null,
                    'protocol' => $data['protocol'] ?? 'http1',
                    'connect_timeout_ms' => $data['connect_timeout_ms'] ?? 2000,
                    'request_timeout_ms' => $data['request_timeout_ms'] ?? 15000,
                    'health_check' => $data['health_check'] ?? null,
                ]);

                ServiceWriter::replaceTargets($service, $data['targets']);
                $service->refresh();

                $this->audit->record(
                    action: 'service.created',
                    resourceType: 'service',
                    resourceId: $service->id,
                    actor: $actor,
                    organizationId: $service->organization_id,
                    environmentId: $service->environment_id,
                    after: ServiceSnapshot::of($service),
                );

                return $service;
            });
        } catch (UniqueConstraintViolationException) {
            throw ApiException::conflict('A service with this name already exists in the environment.');
        }
    }
}
