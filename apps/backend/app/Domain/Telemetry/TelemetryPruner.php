<?php

declare(strict_types=1);

namespace App\Domain\Telemetry;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * Retention deletes (DOMAIN_MODEL §7.6): rows older than each setting, in batches of 5,000,
 * at most 200 batches per table per run, each batch its own transaction (a single
 * autocommit statement). Runs as the app role; not audited (system maintenance).
 */
final class TelemetryPruner
{
    public const BATCH_SIZE = 5000;

    public const MAX_BATCHES = 200;

    /**
     * Table => [timestamp column, row selector]. request_logs has an id; the other two
     * tables are deleted by ctid as the spec states. Fixed allow-list, never input.
     */
    private const TABLES = [
        'request_logs' => ['occurred_at', 'id'],
        'metric_aggregates' => ['bucket_start', 'ctid'],
        'telemetry_ingestion_stats' => ['bucket_start', 'ctid'],
    ];

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly RetentionSettings $settings,
        private readonly int $batchSize = self::BATCH_SIZE,
        private readonly int $maxBatches = self::MAX_BATCHES,
    ) {}

    /**
     * @return array<string, array{deleted: int, batches: int, cutoff: string, complete: bool}>
     */
    public function prune(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');
        $report = [];

        foreach (self::TABLES as $table => [$column, $selector]) {
            $days = $table === 'request_logs' ? $this->settings->requestLogDays : $this->settings->metricDays;
            $cutoff = TimeWindow::exact($now->subDays($days));
            $deleted = 0;
            $batches = 0;
            $complete = false;

            while ($batches < $this->maxBatches) {
                $count = $this->db->delete(
                    "DELETE FROM {$table} WHERE {$selector} IN (SELECT {$selector} FROM {$table} WHERE {$column} < ? ORDER BY {$column} LIMIT ?)",
                    [$cutoff, $this->batchSize],
                );
                $batches++;
                $deleted += $count;

                if ($count < $this->batchSize) {
                    $complete = true;

                    break;
                }
            }

            $report[$table] = ['deleted' => $deleted, 'batches' => $batches, 'cutoff' => $cutoff, 'complete' => $complete];
        }

        return $report;
    }
}
