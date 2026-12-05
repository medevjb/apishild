<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Membership;
use App\Models\User;

/**
 * Coarse checks. Target-dependent rules (admins vs owners, last owner) are enforced by
 * the domain actions inside the locking transaction.
 */
final class MembershipPolicy
{
    public function update(User $user, Membership $membership): bool
    {
        return $user->roleIn($membership->organization_id)?->canManageMembers() ?? false;
    }

    public function delete(User $user, Membership $membership): bool
    {
        if ($membership->user_id === $user->id) {
            return true;
        }

        return $user->roleIn($membership->organization_id)?->canManageMembers() ?? false;
    }
}
