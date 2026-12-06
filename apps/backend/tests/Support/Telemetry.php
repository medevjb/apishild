<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Telemetry\BucketBoundaries;
use App\Domain\Telemetry\TimeWindow;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoTenants;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Test fixtures for the telemetry tables, inserted the way the receiver writes them
 * (GATEWAY_CONTRACT §14.6, DOMAIN_MODEL §7). Only tests insert into these tables: Laravel
 * itself never does, and no seeder does (FR-20, DEMO-03).
 */
final class Telemetry
{
    /**
     * Inserts one request_logs row for a seeded route (acme dev "REST v1" by default) and
     * returns its id. Columns not given take receiver-like values.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function log(array $overrides = [], string $tenant = 'acme', int $routeIndex = 0): string
    {
        $gateway = DemoTenants::gateway($tenant);
        $route = $gateway['routes'][$routeIndex];
        $status = (int) ($overrides['status'] ?? 200);
        $occurredAt = $overrides['occurred_at'] ?? CarbonImmutable::now('UTC')->subMinutes(5);

        $row = $overrides + [
            'organization_id' => Tenants::org($tenant),
            'environment_id' => Tenants::environment($tenant, 'dev'),
            'route_id' => $route['id'],
            'service_id' => $route['service_id'],
            'request_id' => (string) Str::uuid(),
            'method' => 'GET',
            'path' => '/v1/items',
            'has_query' => false,
            'duration_us' => 1500,
            'request_bytes' => 0,
            'response_bytes' => 42,
            'upstream_attempts' => 1,
            'response_flags' => '',
            'response_code_details' => 'via_upstream',
            'user_agent' => 'pest/1.0',
        ];

        $row['status'] = $status;
        $row['status_class'] = $status === 0 ? 0 : intdiv($status, 100);
        $row['occurred_at'] = $occurredAt instanceof CarbonImmutable ? TimeWindow::exact($occurredAt) : $occurredAt;

        /** @var object{id: string} $inserted */
        $inserted = DB::selectOne(
            'INSERT INTO request_logs ('.implode(', ', array_keys($row)).') VALUES ('.implode(', ', array_fill(0, count($row), '?')).') RETURNING id',
            array_map(static fn (mixed $v): mixed => is_bool($v) ? ($v ? 'true' : 'false') : $v, array_values($row)),
        );

        return $inserted->id;
    }

    /**
     * Inserts one metric_aggregates row: $durationsUs are individual observations that are
     * bucketed with boundary set 1 exactly as the receiver does.
     *
     * @param  list<int>  $durationsUs
     */
    public static function aggregate(string $routeId, CarbonImmutable $minute, int $statusClass, array $durationsUs, string $tenant = 'acme', string $env = 'dev'): void
    {
        $buckets = array_fill(0, BucketBoundaries::BUCKETS, 0);

        foreach ($durationsUs as $d) {
            $buckets[BucketBoundaries::indexOf($d)]++;
        }

        self::aggregateBuckets($routeId, $minute, $statusClass, $buckets, array_sum($durationsUs), $tenant, $env);
    }

    /**
     * @param  list<int>  $buckets
     */
    public static function aggregateBuckets(string $routeId, CarbonImmutable $minute, int $statusClass, array $buckets, int $durationSumUs, string $tenant = 'acme', string $env = 'dev'): void
    {
        DB::insert(
            'INSERT INTO metric_aggregates (organization_id, environment_id, route_id, bucket_start, status_class, request_count, duration_sum_us, bucket_counts) VALUES (?, ?, ?, ?, ?, ?, ?, ?::bigint[])',
            [
                Tenants::org($tenant), Tenants::environment($tenant, $env), $routeId,
                $minute->utc()->startOfMinute()->format('Y-m-d H:i:sP'), $statusClass,
                array_sum($buckets), $durationSumUs, '{'.implode(',', $buckets).'}',
            ],
        );
    }

    /**
     * Inserts a receiver stats row (the receiver's liveness heartbeat).
     *
     * @param  array<string, int>  $counters
     */
    public static function stats(CarbonImmutable $lastWriteAt, array $counters = [], ?CarbonImmutable $bucket = null): void
    {
        $row = $counters + [
            'bucket_start' => ($bucket ?? $lastWriteAt)->utc()->startOfMinute()->format('Y-m-d H:i:sP'),
            'last_write_at' => TimeWindow::exact($lastWriteAt),
        ];

        DB::table('telemetry_ingestion_stats')->insert($row);
    }
}
