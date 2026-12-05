<?php

declare(strict_types=1);

namespace App\Domain\Environments;

use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\Snapshot;
use App\Models\Environment;
use App\Models\User;
use App\Support\Database\OptimisticLock;
use Illuminate\Database\ConnectionInterface;

final class UpdateEnvironment
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{name?: string, description?: string|null}  $changes
     */
    public function handle(User $actor, Environment $environment, array $changes, int $expectedVersion): Environment
    {
        /** @var Environment */
        return $this->db->transaction(function () use ($actor, $environment, $changes, $expectedVersion): Environment {
            /** @var Environment $locked */
            $locked = Environment::query()->whereKey($environment->id)->lockForUpdate()->firstOrFail();
            $before = Snapshot::of($locked);

            OptimisticLock::update($locked, $expectedVersion, $changes);

            $locked->refresh();

            $this->audit->record(
                action: 'environment.updated',
                resourceType: 'environment',
                resourceId: $locked->id,
                actor: $actor,
                organizationId: $locked->organization_id,
                environmentId: $locked->id,
                before: $before,
                after: Snapshot::of($locked),
            );

            return $locked;
        });
    }
}
