<?php

declare(strict_types=1);

namespace App\Domain\Consumers;

use App\Domain\ApiKeys\ApiKeySync;
use App\Domain\ApiKeys\ApiKeyWriter;
use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\Snapshot;
use App\Models\Consumer;
use App\Models\User;
use App\Support\Database\AdvisoryLock;
use Illuminate\Database\ConnectionInterface;

/**
 * Soft-deletes a consumer and revokes its active keys in the same transaction
 * (`consumer_deleted`, one `api_key.revoked` row each); their Redis records are deleted
 * after commit (DOMAIN_MODEL §6.1, GATEWAY_CONTRACT §13.5.4). No publish is needed.
 */
final class DeleteConsumer
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLogger $audit,
        private readonly ApiKeyWriter $keys,
        private readonly ApiKeySync $sync,
    ) {}

    public function handle(User $actor, Consumer $consumer): void
    {
        $this->db->transaction(function () use ($actor, $consumer): void {
            AdvisoryLock::environmentRoutes($this->db, $consumer->environment_id);
            /** @var Consumer $locked */
            $locked = Consumer::query()->whereKey($consumer->id)->lockForUpdate()->firstOrFail();
            $before = Snapshot::of($locked);

            $revoked = $this->keys->revokeAllFor($actor, $locked);

            $locked->delete();
            $locked->refresh();

            $this->audit->record(
                action: 'consumer.deleted',
                resourceType: 'consumer',
                resourceId: $locked->id,
                actor: $actor,
                organizationId: $locked->organization_id,
                environmentId: $locked->environment_id,
                before: $before,
                after: Snapshot::of($locked),
            );

            if ($revoked !== []) {
                $this->sync->afterCommit($revoked);
            }
        });
    }
}
