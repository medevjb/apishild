<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\AuditLog;
use App\Models\User;

/**
 * Owners and admins of the row's organization (API.md §15.7). Rows of other organizations
 * and rows without an organization never reach the policy: route binding returns 404.
 */
final class AuditLogPolicy
{
    public function view(User $user, AuditLog $log): bool
    {
        return $log->organization_id !== null
            && ($user->roleIn($log->organization_id)?->canReadAuditLog() ?? false);
    }
}
