<?php

declare(strict_types=1);

namespace App\Domain\Consumers;

use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\Snapshot;
use App\Domain\Gateway\Spec\Limits;
use App\Http\Errors\ApiException;
use App\Models\Consumer;
use App\Models\Environment;
use App\Models\User;
use App\Support\Database\AdvisoryLock;
use App\Support\Database\OptimisticLock;
use App\Support\Database\UniqueName;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Consumer create and update (FR-05). Consumers are runtime state: no publish. Writes run
 * under the environment routes advisory lock (DOMAIN_MODEL §6 shared rule).
 */
final class ConsumerWriter
{
    private const DUPLICATE = 'A consumer with this name already exists in the environment.';

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{name: string, description?: string|null}  $data
     */
    public function create(User $actor, Environment $environment, array $data): Consumer
    {
        try {
            /** @var Consumer */
            return $this->db->transaction(function () use ($actor, $environment, $data): Consumer {
                AdvisoryLock::environmentRoutes($this->db, $environment->id);
                /** @var Environment $parent */
                $parent = Environment::query()->whereKey($environment->id)->sharedLock()->firstOrFail();

                if (Consumer::query()->where('environment_id', $parent->id)->count() >= Limits::CONSUMERS) {
                    throw ApiException::limitExceeded('consumers', Limits::CONSUMERS);
                }

                UniqueName::assertAvailable(Consumer::class, $parent->id, $data['name'], null, self::DUPLICATE);

                $consumer = Consumer::query()->create([
                    'organization_id' => $parent->organization_id,
                    'environment_id' => $parent->id,
                    'name' => $data['name'],
                    'description' => $data['description'] ?? null,
                ]);
                $consumer->refresh();

                $this->audit->record(
                    action: 'consumer.created',
                    resourceType: 'consumer',
                    resourceId: $consumer->id,
                    actor: $actor,
                    organizationId: $consumer->organization_id,
                    environmentId: $consumer->environment_id,
                    after: Snapshot::of($consumer),
                );

                return $consumer;
            });
        } catch (UniqueConstraintViolationException) {
            throw ApiException::conflict(self::DUPLICATE);
        }
    }

    /**
     * @param  array{name?: string, description?: string|null}  $changes
     */
    public function update(User $actor, Consumer $consumer, array $changes, int $expectedVersion): Consumer
    {
        try {
            /** @var Consumer */
            return $this->db->transaction(function () use ($actor, $consumer, $changes, $expectedVersion): Consumer {
                AdvisoryLock::environmentRoutes($this->db, $consumer->environment_id);
                /** @var Consumer $locked */
                $locked = Consumer::query()->whereKey($consumer->id)->lockForUpdate()->firstOrFail();
                $before = Snapshot::of($locked);

                if (isset($changes['name']) && $locked->version === $expectedVersion) {
                    UniqueName::assertAvailable(Consumer::class, $locked->environment_id, $changes['name'], $locked->id, self::DUPLICATE);
                }

                OptimisticLock::update($locked, $expectedVersion, $changes);
                $locked->refresh();

                $this->audit->record(
                    action: 'consumer.updated',
                    resourceType: 'consumer',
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
}
