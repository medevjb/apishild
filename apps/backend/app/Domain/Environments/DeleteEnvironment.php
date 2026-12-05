<?php

declare(strict_types=1);

namespace App\Domain\Environments;

use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\Snapshot;
use App\Models\Environment;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;

/**
 * Soft-deletes an environment. (Phase 2 adds: refuse while gateway config is applied.)
 */
final class DeleteEnvironment
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(User $actor, Environment $environment): void
    {
        $this->db->transaction(function () use ($actor, $environment): void {
            /** @var Environment $locked */
            $locked = Environment::query()->whereKey($environment->id)->lockForUpdate()->firstOrFail();
            $before = Snapshot::of($locked);

            $locked->delete();
            $locked->refresh();

            $this->audit->record(
                action: 'environment.deleted',
                resourceType: 'environment',
                resourceId: $locked->id,
                actor: $actor,
                organizationId: $locked->organization_id,
                environmentId: $locked->id,
                before: $before,
                after: Snapshot::of($locked),
            );
        });
    }
}
