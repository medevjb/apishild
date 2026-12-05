<?php

declare(strict_types=1);

namespace App\Support\Database;

use Illuminate\Database\ConnectionInterface;

/**
 * Removes UPDATE, DELETE and TRUNCATE on audit_logs from the runtime role (no-op where
 * the role does not exist). See RuntimeRolePrivileges.
 */
final class AuditLogPrivileges
{
    public static function revokeMutationsIfRoleExists(ConnectionInterface $db, string $role): void
    {
        RuntimeRolePrivileges::revokeIfRoleExists($db, $role, 'audit_logs');
    }
}
