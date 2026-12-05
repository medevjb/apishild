<?php

declare(strict_types=1);

namespace App\Domain\Tenancy;

use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\Snapshot;
use App\Http\Errors\ApiException;
use App\Models\Membership;
use App\Models\User;
use App\Support\Database\OptimisticLock;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Changes a member's role (API.md §11). Runs under a row lock on the organization's
 * owner memberships, taken before any other lock, so concurrent demotions serialize and
 * at least one owner always remains (DOMAIN_MODEL memberships invariant).
 */
final class ChangeMembershipRole
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly OwnerLock $ownerLock,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(User $actor, Membership $membership, Role $newRole, int $expectedVersion): Membership
    {
        /** @var Membership */
        return $this->db->transaction(function () use ($actor, $membership, $newRole, $expectedVersion): Membership {
            $ownerIds = $this->ownerLock->lockOwners($membership->organization_id);

            /** @var Membership $target */
            $target = Membership::query()->whereKey($membership->id)->lockForUpdate()->firstOrFail();

            // Re-read the actor's role inside the transaction: it may have changed concurrently.
            $actorRole = $actor->roleIn($target->organization_id);

            if ($actorRole === null) {
                throw (new ModelNotFoundException)->setModel(Membership::class);
            }

            if (! $actorRole->canManageMembers()) {
                throw ApiException::forbidden();
            }

            if ($actorRole === Role::Admin && ($target->role === Role::Owner || $newRole === Role::Owner)) {
                throw ApiException::forbidden();
            }

            if ($target->version !== $expectedVersion) {
                throw ApiException::staleVersion($target->version);
            }

            if ($target->role === Role::Owner && $newRole !== Role::Owner && count($ownerIds) <= 1) {
                throw ApiException::lastOwner();
            }

            $before = Snapshot::of($target);

            OptimisticLock::update($target, $expectedVersion, ['role' => $newRole->value]);

            $target->refresh();

            $this->audit->record(
                action: 'membership.role_changed',
                resourceType: 'membership',
                resourceId: $target->id,
                actor: $actor,
                organizationId: $target->organization_id,
                before: $before,
                after: Snapshot::of($target),
            );

            return $target;
        });
    }
}
