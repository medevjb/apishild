<?php

declare(strict_types=1);

namespace App\Support\Database;

use App\Http\Errors\ApiException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Optimistic concurrency (API.md §8): `UPDATE … WHERE id = ? AND version = ?`, then
 * check the affected row count. Must be called inside a transaction.
 */
final class OptimisticLock
{
    /**
     * @param  array<string, mixed>  $changes
     */
    public static function update(Model $locked, int $expectedVersion, array $changes): void
    {
        $affected = $locked->newQuery()
            ->whereKey($locked->getKey())
            ->where('version', $expectedVersion)
            ->update($changes + ['version' => DB::raw('version + 1')]);

        if ($affected !== 1) {
            $current = $locked->newQuery()->whereKey($locked->getKey())->value('version');

            throw ApiException::staleVersion(is_numeric($current) ? (int) $current : (int) $locked->getAttribute('version'));
        }
    }
}
