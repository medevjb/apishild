<?php

use Carbon\CarbonImmutable;
use Database\Seeders\DemoTenants;
use Illuminate\Support\Str;
use Tests\Support\Telemetry;
use Tests\Support\Tenants;

/*
| Metrics API (openapi getEnvironmentMetrics, API.md §15.5). Aggregates are inserted as
| fixtures exactly as the receiver writes them (TEL-22); counts and percentile values are
| asserted exactly (TEL-09 at the API level).
*/

beforeEach(fn () => tenants());

function metricsUrl(string $tenant = 'acme', string $env = 'dev'): string
{
    return '/api/v1/environments/'.Tenants::environment($tenant, $env).'/metrics';
}

/**
 * acme dev REST v1: 100 × 2xx and 37 × 4xx/5xx/no response (20 × 4xx, 10 × 5xx, 7 × none),
 * all 750 µs (bucket 2), in the 10:05 and 10:20 minutes of 2026-11-20; GraphQL: 5 × 2xx.
 */
function seedTrafficFixture(): array
{
    $routes = DemoTenants::gateway('acme')['routes'];
    $t = CarbonImmutable::parse('2026-11-20T10:00:00Z');
    $d = static fn (int $n): array => array_fill(0, $n, 750);

    Telemetry::aggregate($routes[0]['id'], $t->addMinutes(5), 2, $d(60));
    Telemetry::aggregate($routes[0]['id'], $t->addMinutes(5), 4, $d(20));
    Telemetry::aggregate($routes[0]['id'], $t->addMinutes(20), 2, $d(40));
    Telemetry::aggregate($routes[0]['id'], $t->addMinutes(20), 5, $d(10));
    Telemetry::aggregate($routes[0]['id'], $t->addMinutes(20), 0, $d(7));
    Telemetry::aggregate($routes[1]['id'], $t->addMinutes(21), 2, [100, 200, 300, 400, 6000]);

    // Noise that must never be counted: another environment, another tenant, outside the window.
    Telemetry::aggregate($routes[0]['id'], $t->addMinutes(5), 2, $d(500), 'acme', 'staging');
    Telemetry::aggregate(DemoTenants::gateway('globex')['routes'][0]['id'], $t->addMinutes(5), 2, $d(500), 'globex');
    Telemetry::aggregate($routes[0]['id'], $t->addHour(), 2, $d(500));
    Telemetry::aggregate($routes[0]['id'], $t->subMinute(), 5, $d(500));

    return ['rest' => $routes[0]['id'], 'graphql' => $routes[1]['id']];
}

const WINDOW = ['from' => '2026-11-20T10:00:00Z', 'to' => '2026-11-20T11:00:00Z'];

it('TEL-09 totals equal the requests sent: exact counts per class, error rates, mean and percentiles', function () {
    $routes = seedTrafficFixture();

    $response = as_('acme', 'viewer')->get(metricsUrl(), WINDOW + ['route_id' => $routes['rest']])->assertOk();
    $totals = $response->json('data.totals');

    expect($totals['requests'])->toBe(137)
        ->and($totals['by_status_class'])->toBe(['1xx' => 0, '2xx' => 100, '3xx' => 0, '4xx' => 20, '5xx' => 10, 'none' => 7])
        ->and($totals['errors'])->toBe(17)
        ->and($totals['client_errors'])->toBe(20)
        ->and($totals['error_rate'])->toEqualWithDelta(17 / 137, 1e-12)
        ->and($totals['client_error_rate'])->toEqualWithDelta(20 / 137, 1e-12)
        ->and($totals['mean_ms'])->toEqual(0.75)
        // N = 137 in bucket 2 (0.5–1 ms): ranks 69, 131, 136.
        ->and($totals['latency']['p50'])->toEqual(['value_ms' => 0.752, 'lower_ms' => 0.5, 'upper_ms' => 1, 'reason' => null])
        ->and($totals['latency']['p95'])->toEqual(['value_ms' => 0.978, 'lower_ms' => 0.5, 'upper_ms' => 1, 'reason' => null])
        ->and($totals['latency']['p99'])->toEqual(['value_ms' => 0.996, 'lower_ms' => 0.5, 'upper_ms' => 1, 'reason' => null]);

    $data = $response->json('data');
    expect($data)->toMatchArray([
        'from' => '2026-11-20T10:00:00.000Z', 'to' => '2026-11-20T11:00:00.000Z', 'granularity' => '1m',
        'granularity_seconds' => 60, 'group_by' => 'none', 'route_id' => $routes['rest'], 'min_samples' => 100, 'groups' => [],
    ])->and($data['boundary_set']['version'])->toBe(1)
        ->and($data['boundary_set']['upper_bounds_ms'])->toHaveCount(24)
        ->and($response->json('meta.telemetry.status'))->toBe('unavailable');
});

it('TEL-09 percentiles are null with insufficient_samples below 100 observations and present at 100', function () {
    seedTrafficFixture();
    $client = as_('acme', 'viewer');

    $graphql = $client->get(metricsUrl(), WINDOW + ['route_id' => DemoTenants::gateway('acme')['routes'][1]['id']])->assertOk()->json('data.totals');
    expect($graphql['requests'])->toBe(5)
        ->and($graphql['mean_ms'])->toEqual(1.4)
        ->and($graphql['latency']['p50'])->toBe(['value_ms' => null, 'lower_ms' => null, 'upper_ms' => null, 'reason' => 'insufficient_samples']);

    $byClass = $client->get(metricsUrl(), WINDOW + ['group_by' => 'status_class'])->assertOk()->json('data.series');
    $twoxx = collect($byClass)->firstWhere('status_class', '2xx');
    $total = array_sum(array_column($twoxx['points'], 'requests'));
    expect($total)->toBe(105);
});

it('TEL-22 series are dense, aligned to the granularity, and per status class only for classes with traffic', function () {
    seedTrafficFixture();
    $client = as_('acme', 'viewer');

    // Unaligned bounds are floored/ceiled to the minute.
    $none = $client->get(metricsUrl(), ['from' => '2026-11-20T10:00:30Z', 'to' => '2026-11-20T10:59:10.5Z'])->assertOk()->json('data');
    expect($none['from'])->toBe('2026-11-20T10:00:00.000Z')
        ->and($none['to'])->toBe('2026-11-20T11:00:00.000Z')
        ->and($none['series'])->toHaveCount(1)
        ->and($none['series'][0]['status_class'])->toBeNull()
        ->and($none['series'][0]['points'])->toHaveCount(60)
        ->and($none['series'][0]['points'][0])->toEqual(['t' => '2026-11-20T10:00:00.000Z', 'requests' => 0, 'errors' => 0, 'client_errors' => 0, 'error_rate' => null, 'latency' => [
            'p50' => ['value_ms' => null, 'lower_ms' => null, 'upper_ms' => null, 'reason' => 'insufficient_samples'],
            'p95' => ['value_ms' => null, 'lower_ms' => null, 'upper_ms' => null, 'reason' => 'insufficient_samples'],
            'p99' => ['value_ms' => null, 'lower_ms' => null, 'upper_ms' => null, 'reason' => 'insufficient_samples'],
        ]])
        ->and($none['series'][0]['points'][5])->toMatchArray(['t' => '2026-11-20T10:05:00.000Z', 'requests' => 80, 'errors' => 0, 'client_errors' => 20, 'error_rate' => 0])
        ->and($none['series'][0]['points'][20])->toMatchArray(['requests' => 57, 'errors' => 17, 'client_errors' => 0])
        ->and($none['series'][0]['points'][21]['requests'])->toBe(5)
        ->and($none['totals']['requests'])->toBe(142);

    $five = $client->get(metricsUrl(), WINDOW + ['granularity' => '5m'])->assertOk()->json('data');
    expect($five['granularity_seconds'])->toBe(300)
        ->and(array_column($five['series'][0]['points'], 'requests'))->toBe([0, 80, 0, 0, 62, 0, 0, 0, 0, 0, 0, 0]);

    $classes = $client->get(metricsUrl(), WINDOW + ['group_by' => 'status_class'])->assertOk()->json('data.series');
    expect(array_column($classes, 'status_class'))->toBe(['2xx', '4xx', '5xx', 'none']);
    $fivexx = collect($classes)->firstWhere('status_class', '5xx');
    expect($fivexx['points'][20])->toMatchArray(['requests' => 10, 'errors' => 10, 'client_errors' => 0, 'error_rate' => 1])
        ->and(array_sum(array_column($fivexx['points'], 'requests')))->toBe(10);
});

it('TEL-22 group_by=route returns per-route totals sorted by requests, without series', function () {
    $routes = seedTrafficFixture();

    $data = as_('acme', 'viewer')->get(metricsUrl(), WINDOW + ['group_by' => 'route'])->assertOk()->json('data');

    expect($data['series'])->toBe([])
        ->and(array_column(array_column($data['groups'], 'route'), 'id'))->toBe([$routes['rest'], $routes['graphql']])
        ->and($data['groups'][0]['route'])->toBe(['id' => $routes['rest'], 'name' => 'REST v1', 'path_match' => 'prefix', 'path' => '/v1', 'deleted' => false])
        ->and($data['groups'][0]['totals']['requests'])->toBe(137)
        ->and($data['groups'][1]['totals']['requests'])->toBe(5)
        ->and($data['totals']['requests'])->toBe(142);
});

it('TEL-22 an unknown or foreign route_id gives an empty, dense result', function () {
    seedTrafficFixture();
    $client = as_('acme', 'viewer');

    foreach ([(string) Str::uuid(), DemoTenants::gateway('globex')['routes'][0]['id']] as $routeId) {
        $data = $client->get(metricsUrl(), WINDOW + ['route_id' => $routeId])->assertOk()->json('data');
        expect($data['totals']['requests'])->toBe(0)
            ->and($data['totals']['error_rate'])->toBeNull()
            ->and($data['totals']['mean_ms'])->toBeNull()
            ->and($data['series'][0]['points'])->toHaveCount(60)
            ->and(array_sum(array_column($data['series'][0]['points'], 'requests')))->toBe(0);
    }

    $client->get(metricsUrl(), ['route_id' => 'x'])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
});

it('TEL-22 range presets end now and pick the default granularity by window length', function (string $range, string $granularity, int $minPoints, int $maxPoints) {
    $data = as_('acme', 'viewer')->get(metricsUrl(), $range === '' ? [] : ['range' => $range])->assertOk()->json('data');

    expect($data['granularity'])->toBe($granularity)
        ->and(count($data['series'][0]['points']))->toBeGreaterThanOrEqual($minPoints)->toBeLessThanOrEqual($maxPoints)
        ->and(CarbonImmutable::parse($data['to'])->greaterThanOrEqualTo(CarbonImmutable::now('UTC')->startOfSecond()))->toBeTrue();
})->with([
    'default 1h' => ['', '1m', 60, 61],
    '15m' => ['15m', '1m', 15, 16],
    '6h' => ['6h', '5m', 72, 73],
    '24h' => ['24h', '5m', 288, 289],
    '7d' => ['7d', '1h', 168, 169],
    '30d' => ['30d', '1d', 30, 31],
]);

it('TEL-22 rejects too many points and invalid time ranges', function () {
    $client = as_('acme', 'viewer');

    $client->get(metricsUrl(), ['range' => '7d', 'granularity' => '1m'])->assertStatus(422)->assertJsonPath('error.code', 'too_many_points');
    $client->get(metricsUrl(), ['from' => '2026-11-01T00:00:00Z', 'to' => '2026-11-08T00:00:00Z', 'granularity' => '1m'])->assertStatus(422)
        ->assertJsonPath('error.code', 'too_many_points')
        ->assertJsonPath('error.details.max', 1440)
        ->assertJsonPath('error.details.points', 10080)
        ->assertJsonStructure(['error' => ['fields' => ['granularity']]]);
    // Exactly 1,440 one-minute points is allowed.
    $client->get(metricsUrl(), ['from' => '2026-11-20T00:00:00Z', 'to' => '2026-11-21T00:00:00Z', 'granularity' => '1m'])->assertOk();

    $client->get(metricsUrl(), ['from' => '2026-11-20T00:00:00Z'])->assertStatus(422)
        ->assertJsonPath('error.code', 'invalid_time_range')->assertJsonStructure(['error' => ['fields' => ['to']]]);
    $client->get(metricsUrl(), ['to' => '2026-11-20T00:00:00Z'])->assertStatus(422)
        ->assertJsonPath('error.code', 'invalid_time_range')->assertJsonStructure(['error' => ['fields' => ['from']]]);
    $client->get(metricsUrl(), ['from' => '2026-11-20T00:00:00Z', 'to' => '2026-11-19T00:00:00Z'])->assertStatus(422)
        ->assertJsonPath('error.code', 'invalid_time_range');
    $client->get(metricsUrl(), ['from' => '2026-10-01T00:00:00Z', 'to' => '2026-11-01T00:00:00Z'])->assertStatus(422)
        ->assertJsonPath('error.code', 'invalid_time_range')->assertJsonPath('error.details.max_days', 30);
    $client->get(metricsUrl(), ['from' => '2026-10-01T00:00:00Z', 'to' => '2026-10-31T00:00:00Z'])->assertOk()->assertJsonPath('data.granularity', '1d');

    foreach ([['range' => '2h'], ['granularity' => '10m'], ['group_by' => 'path']] as $query) {
        $client->get(metricsUrl(), $query)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    }
});

it('TEN-10 metrics are tenant-scoped: another tenant\'s environment is 404 and its traffic is never counted', function () {
    seedTrafficFixture();

    as_('globex', 'owner')->get(metricsUrl('acme'), WINDOW)->assertNotFound();
    expect(as_('globex', 'viewer')->get(metricsUrl('globex'), WINDOW)->assertOk()->json('data.totals.requests'))->toBe(500)
        ->and(as_('acme', 'viewer')->get(metricsUrl('acme', 'staging'), WINDOW)->assertOk()->json('data.totals.requests'))->toBe(500);
    api()->get(metricsUrl())->assertUnauthorized();
});

it('TEL-22 meta.telemetry reflects receiver loss in the metrics window', function () {
    $now = CarbonImmutable::now('UTC');
    Telemetry::stats($now->subSeconds(5));
    Telemetry::stats($now->subMinutes(10), ['entries_dropped_db_error' => 1]);
    $client = as_('acme', 'viewer');

    expect($client->get(metricsUrl(), ['range' => '15m'])->json('meta.telemetry'))->toMatchArray(['status' => 'degraded', 'loss_detected' => true])
        ->and($client->get(metricsUrl(), ['from' => $now->subMinutes(5)->toIso8601ZuluString(), 'to' => $now->toIso8601ZuluString()])->json('meta.telemetry'))->toMatchArray(['status' => 'ok', 'loss_detected' => false]);
});
