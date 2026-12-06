<?php

declare(strict_types=1);

namespace App\Domain\Telemetry;

use App\Http\Resources\Timestamp;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * openapi `TelemetryStatus` (API.md §15.4), derived from the receiver's gateway-wide
 * telemetry_ingestion_stats. Counts are never returned: they reveal other tenants' volume.
 *
 * - unavailable: the newest last_write_at is older than 90 s (the receiver heartbeats every
 *   30 s) or there is none;
 * - degraded: the receiver dropped entries (queue full, DB error, unknown commit) in a stats
 *   minute overlapping the window (`loss_detected: true`);
 * - ok: otherwise.
 */
final class TelemetryStatus
{
    public const FRESH_SECONDS = 90;

    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * @return array{status: string, last_write_at: string|null, loss_detected: bool}
     */
    public function for(TimeWindow $window): array
    {
        $lastWrite = $this->db->table('telemetry_ingestion_stats')->max('last_write_at');
        $lastWriteAt = is_string($lastWrite) ? CarbonImmutable::parse($lastWrite)->utc() : null;

        // A stats minute [bucket_start, bucket_start + 1 min) overlaps [from, to).
        $lossDetected = $this->db->table('telemetry_ingestion_stats')
            ->where('bucket_start', '<', TimeWindow::exact($window->to))
            ->where('bucket_start', '>', TimeWindow::exact($window->from->subMinute()))
            ->where(static function ($q): void {
                $q->where('entries_dropped_queue_full', '>', 0)
                    ->orWhere('entries_dropped_db_error', '>', 0)
                    ->orWhere('entries_commit_unknown', '>', 0);
            })
            ->exists();

        $fresh = $lastWriteAt !== null && $lastWriteAt->greaterThanOrEqualTo(CarbonImmutable::now('UTC')->subSeconds(self::FRESH_SECONDS));

        return [
            'status' => ! $fresh ? 'unavailable' : ($lossDetected ? 'degraded' : 'ok'),
            'last_write_at' => Timestamp::format($lastWriteAt),
            'loss_detected' => $lossDetected,
        ];
    }
}
