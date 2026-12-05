<?php

declare(strict_types=1);

namespace App\Support\Database;

use Illuminate\Database\ConnectionInterface;
use LogicException;

/**
 * Transaction-scoped PostgreSQL advisory locks (DOMAIN_MODEL §5.3, §5.4). The key is a
 * bound parameter hashed by hashtextextended; released at commit/rollback.
 */
final class AdvisoryLock
{
    /**
     * Serialises route create/update and service writes/deletes of one environment
     * (collision and reference checks).
     */
    public static function environmentRoutes(ConnectionInterface $db, string $environmentId): void
    {
        self::lock($db, 'env-routes:'.$environmentId);
    }

    /**
     * Serialises publish, rollback and delete of one environment.
     */
    public static function environmentPublish(ConnectionInterface $db, string $environmentId): void
    {
        self::lock($db, 'env-publish:'.$environmentId);
    }

    private static function lock(ConnectionInterface $db, string $key): void
    {
        if ($db->transactionLevel() === 0) {
            throw new LogicException('Advisory transaction locks require an open transaction.');
        }

        $db->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
    }
}
