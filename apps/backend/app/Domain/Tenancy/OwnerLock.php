<?php

declare(strict_types=1);

namespace App\Domain\Tenancy;

use App\Models\Membership;

final class OwnerLock
{
    /**
     * Locks the organization's owner memberships (`SELECT … FOR UPDATE`, ordered by id so
     * every caller locks in the same order) and returns their ids. Under READ COMMITTED a
     * waiting transaction re-evaluates `role = 'owner'` once the lock holder commits, so a
     * concurrently demoted owner is no longer counted.
     *
     * @return list<string>
     */
    public function lockOwners(string $organizationId): array
    {
        /** @var list<string> */
        return Membership::query()
            ->where('organization_id', $organizationId)
            ->where('role', Role::Owner->value)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id')
            ->all();
    }
}
