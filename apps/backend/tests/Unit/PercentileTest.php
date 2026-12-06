<?php

use App\Domain\Telemetry\BucketBoundaries;
use App\Domain\Telemetry\Percentiles;

/*
| TEL-17: bucket boundary set 1 and percentile math (DOMAIN_MODEL §7.3, API.md §15.5). The
| bucket-index vector is shared with the Go receiver (TEL-18) and must stay identical.
*/

function buckets(array $set): array
{
    $counts = array_fill(0, BucketBoundaries::BUCKETS, 0);
    foreach ($set as $index => $count) {
        $counts[$index] = $count;
    }

    return $counts;
}

it('TEL-17 has 24 strictly increasing upper bounds from 0.25 ms to 30 s plus an overflow bucket', function () {
    expect(BucketBoundaries::UPPER_US)->toHaveCount(24)
        ->and(BucketBoundaries::UPPER_US[0])->toBe(250)
        ->and(BucketBoundaries::UPPER_US[23])->toBe(30_000_000)
        ->and(BucketBoundaries::BUCKETS)->toBe(25);

    $sorted = BucketBoundaries::UPPER_US;
    sort($sorted);
    expect($sorted)->toBe(BucketBoundaries::UPPER_US)
        ->and(array_unique(BucketBoundaries::UPPER_US))->toHaveCount(24);

    expect(BucketBoundaries::describe())->toBe([
        'version' => 1,
        'upper_bounds_ms' => [0.25, 0.5, 1, 2, 3, 5, 7.5, 10, 15, 20, 30, 50, 75, 100, 150, 200, 300, 500, 750, 1000, 2000, 5000, 10000, 30000],
    ]);
});

it('TEL-17 maps the shared bucket-index vector exactly like the Go receiver', function (int $durationUs, int $index) {
    expect(BucketBoundaries::indexOf($durationUs))->toBe($index);
})->with([
    [0, 0], [250, 0], [251, 1], [999, 2], [1000, 2], [1001, 3], [7500, 6],
    [30000000, 23], [30000001, 24], [2147483647, 24],
]);

it('TEL-17 interpolates inside the rank bucket (100 observations in bucket 2)', function () {
    $p = Percentiles::compute(buckets([2 => 100]));

    expect($p['p50'])->toBe(['value_ms' => 0.75, 'lower_ms' => 0.5, 'upper_ms' => 1, 'reason' => null])
        ->and($p['p95'])->toBe(['value_ms' => 0.975, 'lower_ms' => 0.5, 'upper_ms' => 1, 'reason' => null])
        ->and($p['p99'])->toBe(['value_ms' => 0.995, 'lower_ms' => 0.5, 'upper_ms' => 1, 'reason' => null]);
});

it('TEL-17 returns null with insufficient_samples below 100 observations', function () {
    $p = Percentiles::compute(buckets([2 => 99]));

    foreach (['p50', 'p95', 'p99'] as $name) {
        expect($p[$name])->toBe(['value_ms' => null, 'lower_ms' => null, 'upper_ms' => null, 'reason' => 'insufficient_samples']);
    }

    expect(Percentiles::compute(buckets([]))['p50']['reason'])->toBe('insufficient_samples');
});

it('TEL-17 returns the lower bound and no upper bound for the overflow bucket', function () {
    // 98 fast, 2 above 30 s: p99 (rank 99) lands in the overflow bucket.
    $p = Percentiles::compute(buckets([0 => 98, 24 => 2]));

    expect($p['p99'])->toBe(['value_ms' => 30000, 'lower_ms' => 30000, 'upper_ms' => null, 'reason' => null])
        ->and($p['p50'])->toBe(['value_ms' => 0.128, 'lower_ms' => 0, 'upper_ms' => 0.25, 'reason' => null]);
});

it('TEL-17 uses rank ceil(q × N) across buckets and rounds µs half-up', function () {
    // N = 200: p50 rank 100 → bucket 1 (cum 100 at bucket 1), p95 rank 190, p99 rank 198.
    // Bucket 0: 50, bucket 1: 50, bucket 5 (3–5 ms): 100.
    $p = Percentiles::compute(buckets([0 => 50, 1 => 50, 5 => 100]));

    expect($p['p50'])->toBe(['value_ms' => 0.5, 'lower_ms' => 0.25, 'upper_ms' => 0.5, 'reason' => null])
        // 3000 + 2000 × (190 − 100) / 100 = 4800 µs
        ->and($p['p95'])->toBe(['value_ms' => 4.8, 'lower_ms' => 3, 'upper_ms' => 5, 'reason' => null])
        // 3000 + 2000 × 98 / 100 = 4960 µs
        ->and($p['p99'])->toBe(['value_ms' => 4.96, 'lower_ms' => 3, 'upper_ms' => 5, 'reason' => null]);

    // N = 101 in bucket 6 (5–7.5 ms): p50 rank ceil(50.5) = 51 → 5000 + 2500 × 51 / 101 = 6262.376… → 6262 µs.
    // p95 rank ceil(95.95) = 96 → 5000 + 2500 × 96 / 101 = 7376.237… → 7376 µs.
    $q = Percentiles::compute(buckets([6 => 101]));
    expect($q['p50']['value_ms'])->toBe(6.262)
        ->and($q['p95']['value_ms'])->toBe(7.376)
        // p99 rank ceil(99.99) = 100 → 5000 + 2500 × 100 / 101 = 7475.247… → 7475 µs.
        ->and($q['p99']['value_ms'])->toBe(7.475);

    // Half-up at exactly .5 µs: 200 in bucket 1 (250–500 µs); p50 rank 100 → 375 µs;
    // p99 rank 198 → 250 + 250 × 198 / 200 = 497.5 → 498 µs.
    $h = Percentiles::compute(buckets([1 => 200]));
    expect($h['p50']['value_ms'])->toBe(0.375)
        ->and($h['p99']['value_ms'])->toBe(0.498);
});

it('TEL-17 rejects a bucket vector of the wrong length', function () {
    expect(fn () => Percentiles::compute([1, 2, 3]))->toThrow(InvalidArgumentException::class);
});
