<?php

declare(strict_types=1);

namespace App\Domain\Tenancy;

use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\Snapshot;
use App\Http\Errors\ApiException;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Removes a member or lets a member leave (API.md §11). The last owner can be neither
 * removed nor leave; checked under the owner row lock.
 */
final class RemoveMembership
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly OwnerLock $ownerLock,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(User $actor, Membership $membership): void
    {
        $this->db->transaction(function () use ($actor, $membership): void {
            $ownerIds = $this->ownerLock->lockOwners($membership->organization_id);

            /** @var Membership $target */
            $target = Membership::query()->whereKey($membership->id)->lockForUpdate()->firstOrFail();

            $actorRole = $actor->roleIn($target->organization_id);

            if ($actorRole === null) {
                throw (new ModelNotFoundException)->setModel(Membership::class);
            }

            $isSelf = $target->user_id === $actor->id;

            if (! $isSelf) {
                if (! $actorRole->canManageMembers()) {
                    throw ApiException::forbidden();
                }

                if ($actorRole === Role::Admin && $target->role === Role::Owner) {
                    throw ApiException::forbidden();
                }
            }

            if ($target->role === Role::Owner && count($ownerIds) <= 1) {
                throw ApiException::lastOwner();
            }

            $before = Snapshot::of($target);

            $target->delete();

            $this->audit->record(
                action: 'membership.removed',
                resourceType: 'membership',
                resourceId: $target->id,
                actor: $actor,
                organizationId: $target->organization_id,
                before: $before,
            );
        });
    }
}
