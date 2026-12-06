<?php

declare(strict_types=1);

namespace App\Domain\Telemetry;

/**
 * Sums of metric_aggregates rows for one series cell, point or total (API.md §15.5).
 * `errors` = 5xx + no response; `client_errors` = 4xx; rates are null without requests.
 */
final class MetricAccumulator
{
    public int $requests = 0;

    public int $durationSumUs = 0;

    /** @var array<int, int> status class → requests */
    public array $byClass = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0, 0 => 0];

    /** @var list<int> */
    public array $buckets;

    public function __construct()
    {
        $this->buckets = array_fill(0, BucketBoundaries::BUCKETS, 0);
    }

    /**
     * @param  list<int>  $buckets
     */
    public function add(int $class, int $requests, int $durationSumUs, array $buckets): void
    {
        $this->requests += $requests;
        $this->durationSumUs += $durationSumUs;
        $this->byClass[$class] = ($this->byClass[$class] ?? 0) + $requests;

        foreach ($buckets as $i => $count) {
            if (isset($this->buckets[$i])) {
                $this->buckets[$i] += $count;
            }
        }
    }

    public function errors(): int
    {
        return $this->byClass[5] + $this->byClass[0];
    }

    public function clientErrors(): int
    {
        return $this->byClass[4];
    }

    /**
     * openapi `MetricTotals`.
     *
     * @return array<string, mixed>
     */
    public function totals(): array
    {
        $counts = [];

        foreach (EnvironmentMetrics::CLASSES as $class => $name) {
            $counts[$name] = $this->byClass[$class];
        }

        // openapi order: 1xx..5xx, none.
        return [
            'requests' => $this->requests,
            'by_status_class' => $counts,
            'errors' => $this->errors(),
            'client_errors' => $this->clientErrors(),
            'error_rate' => $this->rate($this->errors()),
            'client_error_rate' => $this->rate($this->clientErrors()),
            'mean_ms' => $this->requests === 0 ? null : round($this->durationSumUs / $this->requests) / 1000,
            'latency' => Percentiles::compute($this->buckets),
        ];
    }

    /**
     * openapi `MetricPoint`.
     *
     * @return array<string, mixed>
     */
    public function point(string $t): array
    {
        return [
            't' => $t,
            'requests' => $this->requests,
            'errors' => $this->errors(),
            'client_errors' => $this->clientErrors(),
            'error_rate' => $this->rate($this->errors()),
            'latency' => Percentiles::compute($this->buckets),
        ];
    }

    private function rate(int $count): ?float
    {
        return $this->requests === 0 ? null : $count / $this->requests;
    }
}
