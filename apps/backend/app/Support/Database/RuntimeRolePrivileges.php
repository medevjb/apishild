<?php

declare(strict_types=1);

namespace App\Support\Database;

use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

/**
 * Revokes mutating privileges on append-only / guarded tables from the runtime role
 * (defence in depth next to the triggers). A DO block checks pg_roles first, so this is a
 * no-op where the role does not exist (tests, CI). The role name travels as a bound
 * parameter (via a session setting) and is quoted with format('%I'); table names and
 * privileges come from a fixed allow-list, never from input.
 */
final class RuntimeRolePrivileges
{
    /** @var array<string, list<string>> table => privileges that may be revoked */
    private const REVOCABLE = [
        'audit_logs' => ['UPDATE', 'DELETE', 'TRUNCATE'],
        'configuration_versions' => ['UPDATE', 'DELETE', 'TRUNCATE'],
        'configuration_deployments' => ['DELETE', 'TRUNCATE'],
        'api_keys' => ['DELETE', 'TRUNCATE'],
        'webhook_secrets' => ['DELETE', 'TRUNCATE'],
    ];

    public static function revokeIfRoleExists(ConnectionInterface $db, string $role, string $table): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_$]{0,62}$/', $role) !== 1) {
            throw new InvalidArgumentException('DB_APP_ROLE is not a valid PostgreSQL role name.');
        }

        if (! array_key_exists($table, self::REVOCABLE)) {
            throw new InvalidArgumentException("Table [{$table}] has no revocation rule.");
        }

        $privileges = implode(', ', self::REVOCABLE[$table]);

        $db->select("select set_config('apishield.revoke_role', ?, false)", [$role]);

        $db->unprepared(<<<SQL
            DO \$\$
            DECLARE
              target text := current_setting('apishield.revoke_role');
            BEGIN
              IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = target) THEN
                EXECUTE format('REVOKE {$privileges} ON {$table} FROM %I', target);
              END IF;
            END
            \$\$;
            SQL);

        $db->select("select set_config('apishield.revoke_role', '', false)");
    }
}
