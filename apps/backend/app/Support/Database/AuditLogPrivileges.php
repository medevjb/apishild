<?php

declare(strict_types=1);

namespace App\Support\Database;

use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

/**
 * Removes UPDATE, DELETE and TRUNCATE on audit_logs from the runtime role. A DO block
 * checks pg_roles first, so this is a no-op where the role does not exist (tests, CI).
 * The role name travels as a bound parameter (via a session setting) and is quoted
 * with format('%I'); it is never interpolated into SQL.
 */
final class AuditLogPrivileges
{
    public static function revokeMutationsIfRoleExists(ConnectionInterface $db, string $role): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_$]{0,62}$/', $role) !== 1) {
            throw new InvalidArgumentException('DB_APP_ROLE is not a valid PostgreSQL role name.');
        }

        $db->select("select set_config('apishield.audit_revoke_role', ?, false)", [$role]);

        $db->unprepared(<<<'SQL'
            DO $$
            DECLARE
              target text := current_setting('apishield.audit_revoke_role');
            BEGIN
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = target) THEN
                EXECUTE format('REVOKE UPDATE, DELETE, TRUNCATE ON audit_logs FROM %I', target);
              END IF;
            END
            $$;
            SQL);

        $db->select("select set_config('apishield.audit_revoke_role', '', false)");
    }
}
