<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Database\Migrations\Migrator;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Readiness probe (docs/LOCAL_STARTUP.md §2): PostgreSQL `select 1`, Redis `PING` and
 * all migrations applied. Returns only a status word, never details; failures are
 * logged with the reason.
 */
final class ReadinessController
{
    public function __invoke(Migrator $migrator): JsonResponse
    {
        $failures = [];

        try {
            DB::select('select 1');
        } catch (Throwable $e) {
            $failures['database'] = $e->getMessage();
        }

        try {
            Redis::connection()->ping();
        } catch (Throwable $e) {
            $failures['redis'] = $e->getMessage();
        }

        if (! isset($failures['database'])) {
            try {
                $pending = $this->pendingMigrations($migrator);

                if ($pending !== []) {
                    $failures['migrations'] = 'pending: '.implode(', ', $pending);
                }
            } catch (Throwable $e) {
                $failures['migrations'] = $e->getMessage();
            }
        }

        if ($failures !== []) {
            Log::warning('readiness.unavailable', ['failures' => $failures]);

            return new JsonResponse(['status' => 'unavailable'], 503, ['Cache-Control' => 'no-store']);
        }

        return new JsonResponse(['status' => 'ok'], 200, ['Cache-Control' => 'no-store']);
    }

    /**
     * @return list<string>
     */
    private function pendingMigrations(Migrator $migrator): array
    {
        if (! $migrator->repositoryExists()) {
            return ['(migrations table missing)'];
        }

        $files = array_keys($migrator->getMigrationFiles([database_path('migrations')]));
        $ran = $migrator->getRepository()->getRan();

        return array_values(array_diff($files, $ran));
    }
}
