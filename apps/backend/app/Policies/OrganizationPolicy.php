<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Organization;
use App\Models\User;

/**
 * Callers only reach a policy for organizations the user is a member of: resources are
 * resolved through membership-scoped queries, so non-members already got a 404.
 */
final class OrganizationPolicy
{
    public function view(User $user, Organization $organization): bool
    {
        return $user->roleIn($organization->id) !== null;
    }

    public function viewMembers(User $user, Organization $organization): bool
    {
        return $user->roleIn($organization->id) !== null;
    }

    public function createProject(User $user, Organization $organization): bool
    {
        return $user->roleIn($organization->id)?->canManageProjects() ?? false;
    }

    public function viewAuditLogs(User $user, Organization $organization): bool
    {
        return $user->roleIn($organization->id)?->canReadAuditLog() ?? false;
    }
}
