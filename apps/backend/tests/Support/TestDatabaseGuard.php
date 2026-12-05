<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/**
 * OPS-06: the suite must run against real PostgreSQL (database name ending in `_test`)
 * and a real Redis server, never SQLite or a production database.
 */
final class TestDatabaseGuard
{
    /**
     * @param  array<string, mixed>  $connection
     */
    public static function assertSafe(string $defaultConnection, array $connection): void
    {
        $driver = $connection['driver'] ?? null;
        $database = $connection['database'] ?? null;

        if ($driver !== 'pgsql') {
            throw new RuntimeException(sprintf(
                'Refusing to run tests: DB connection [%s] uses driver [%s]; PostgreSQL is required (PRD §12).',
                $defaultConnection,
                is_string($driver) ? $driver : 'unknown',
            ));
        }

        if (! is_string($database) || ! str_ends_with($database, '_test')) {
            throw new RuntimeException(sprintf(
                'Refusing to run tests: database [%s] does not end in "_test".',
                is_string($database) ? $database : 'unknown',
            ));
        }
    }

    public static function assertRedisReachable(callable $ping): void
    {
        try {
            $ping();
        } catch (\Throwable $e) {
            throw new RuntimeException('Refusing to run tests: Redis is not reachable ('.$e->getMessage().').', 0, $e);
        }
    }
}
