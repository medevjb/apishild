<?php

declare(strict_types=1);

namespace App\Domain\Telemetry;

use App\Http\Resources\RequestLogResource;
use App\Http\Resources\Timestamp;
use App\Models\Environment;
use App\Models\GatewayRoute;
use Illuminate\Database\ConnectionInterface;

/**
 * openapi `EnvironmentMetrics` from metric_aggregates (API.md §15.5). Minute rows are
 * summed in Postgres per (step or route, status class), including element-wise sums of the
 * histogram buckets; percentiles are computed here from those sums. Every step has a
 * point (zeros when empty). Labels are IDs and status classes only: paths never become
 * series (TEL-08).
 */
final class EnvironmentMetrics
{
    /** Status class number → openapi `StatusClass`, in the order series are listed. */
    public const CLASSES = [1 => '1xx', 2 => '2xx', 3 => '3xx', 4 => '4xx', 5 => '5xx', 0 => 'none'];

    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * @return array<string, mixed>
     */
    public function compute(Environment $environment, MetricsWindow $window, string $groupBy, ?string $routeId): array
    {
        $byRoute = $groupBy === 'route';
        $rows = $this->rows($environment->id, $window, $byRoute, $routeId);

        $totals = new MetricAccumulator;

        foreach ($rows as $row) {
            $totals->add($row['class'], $row['requests'], $row['duration_sum'], $row['buckets']);
        }

        return [
            'from' => Timestamp::format($window->from),
            'to' => Timestamp::format($window->to),
            'granularity' => $window->granularity,
            'granularity_seconds' => $window->step,
            'group_by' => $groupBy,
            'route_id' => $routeId,
            'min_samples' => Percentiles::MIN_SAMPLES,
            'boundary_set' => BucketBoundaries::describe(),
            'totals' => $totals->totals(),
            'series' => $byRoute ? [] : $this->series($rows, $window, $groupBy === 'status_class'),
            'groups' => $byRoute ? $this->groups($environment->id, $rows) : [],
        ];
    }

    /**
     * @param  list<array{key: string, class: int, requests: int, duration_sum: int, buckets: list<int>}>  $rows
     * @return list<array<string, mixed>>
     */
    private function series(array $rows, MetricsWindow $window, bool $byClass): array
    {
        /** @var array<int|string, array<int, MetricAccumulator>> $cells step start epoch => class (or -1) => sums */
        $cells = [];
        $classesSeen = [];

        foreach ($rows as $row) {
            $class = $byClass ? $row['class'] : -1;
            $cells[$row['key']][$class] ??= new MetricAccumulator;
            $cells[$row['key']][$class]->add($row['class'], $row['requests'], $row['duration_sum'], $row['buckets']);
            $classesSeen[$row['class']] = true;
        }

        $series = [];
        $classes = $byClass ? array_keys(array_intersect_key(self::CLASSES, $classesSeen)) : [-1];

        foreach ($classes as $class) {
            $points = [];

            for ($i = 0, $n = $window->points(); $i < $n; $i++) {
                $t = $window->from->addSeconds($i * $window->step);
                $cell = $cells[$t->getTimestamp()][$class] ?? new MetricAccumulator;
                $points[] = $cell->point(Timestamp::format($t) ?? '');
            }

            $series[] = ['status_class' => $class === -1 ? null : self::CLASSES[$class], 'points' => $points];
        }

        return $series;
    }

    /**
     * @param  list<array{key: string, class: int, requests: int, duration_sum: int, buckets: list<int>}>  $rows
     * @return list<array<string, mixed>>
     */
    private function groups(string $environmentId, array $rows): array
    {
        /** @var array<string, MetricAccumulator> $byRoute */
        $byRoute = [];

        foreach ($rows as $row) {
            $byRoute[$row['key']] ??= new MetricAccumulator;
            $byRoute[$row['key']]->add($row['class'], $row['requests'], $row['duration_sum'], $row['buckets']);
        }

        $routes = GatewayRoute::withTrashed()
            ->where('environment_id', $environmentId)
            ->whereKey(array_keys($byRoute))
            ->get()
            ->keyBy('id');

        $groups = [];

        foreach ($byRoute as $id => $sums) {
            $route = $routes->get($id);

            if ($route instanceof GatewayRoute) {
                $groups[] = ['route' => RequestLogResource::routeRef($route), 'totals' => $sums->totals(), 'requests' => $sums->requests];
            }
        }

        usort($groups, static fn (array $a, array $b): int => [$b['requests'], $a['route']['id']] <=> [$a['requests'], $b['route']['id']]);

        return array_map(static fn (array $g): array => ['route' => $g['route'], 'totals' => $g['totals']], $groups);
    }

    /**
     * Summed rows per (step start epoch or route id, status class).
     *
     * @return list<array{key: string, class: int, requests: int, duration_sum: int, buckets: list<int>}>
     */
    private function rows(string $environmentId, MetricsWindow $window, bool $byRoute, ?string $routeId): array
    {
        $bindings = [];

        if ($byRoute) {
            $key = 'route_id::text';
        } else {
            $key = "extract(epoch FROM date_bin(make_interval(secs => ?), bucket_start, TIMESTAMPTZ '1970-01-01 00:00:00+00'))::bigint::text";
            $bindings[] = $window->step;
        }

        $bindings[] = $environmentId;
        $bindings[] = TimeWindow::exact($window->from);
        $bindings[] = TimeWindow::exact($window->to);
        $routeFilter = '';

        if ($routeId !== null) {
            $routeFilter = 'AND route_id = ?';
            $bindings[] = $routeId;
        }

        $sql = <<<SQL
            WITH rows AS (
                SELECT {$key} AS k, status_class, request_count, duration_sum_us, bucket_counts
                FROM metric_aggregates
                WHERE environment_id = ? AND boundary_set = 1 AND bucket_start >= ? AND bucket_start < ? {$routeFilter}
            ),
            totals AS (
                SELECT k, status_class, sum(request_count)::bigint AS requests, sum(duration_sum_us)::bigint AS duration_sum
                FROM rows GROUP BY k, status_class
            ),
            buckets AS (
                SELECT k, status_class, array_agg(s ORDER BY i)::text AS counts
                FROM (
                    SELECT r.k, r.status_class, u.i, sum(u.c)::bigint AS s
                    FROM rows r, unnest(r.bucket_counts) WITH ORDINALITY AS u(c, i)
                    GROUP BY r.k, r.status_class, u.i
                ) per_bucket
                GROUP BY k, status_class
            )
            SELECT t.k, t.status_class, t.requests, t.duration_sum, b.counts
            FROM totals t JOIN buckets b USING (k, status_class)
            ORDER BY t.k, t.status_class
            SQL;

        $result = [];

        foreach ($this->db->select($sql, $bindings) as $row) {
            /** @var object{k: string, status_class: int|string, requests: int|string, duration_sum: int|string, counts: string} $row */
            $buckets = array_map('intval', explode(',', trim($row->counts, '{}')));

            $result[] = [
                'key' => (string) $row->k,
                'class' => (int) $row->status_class,
                'requests' => (int) $row->requests,
                'duration_sum' => (int) $row->duration_sum,
                'buckets' => $buckets,
            ];
        }

        return $result;
    }
}
