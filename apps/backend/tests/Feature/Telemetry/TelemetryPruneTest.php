<?php

use App\Domain\Telemetry\InvalidRetention;
use App\Domain\Telemetry\RetentionSettings;
use App\Domain\Telemetry\TelemetryPruner;
use App\Providers\TelemetryServiceProvider;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoTenants;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\Telemetry;
use Tests\Support\Tenants;

/*
| TEL-15: `telemetry:prune` deletes only rows older than each retention setting, in bounded
| batches, is idempotent, and the app refuses to boot with an invalid setting
| (DOMAIN_MODEL §7.6).
*/

beforeEach(fn () => tenants());

function insertLogsAt(CarbonImmutable $at, int $count): void
{
    $route = DemoTenants::gateway('acme')['routes'][0];
    DB::statement(
        "INSERT INTO request_logs (organization_id, environment_id, route_id, occurred_at, request_id, method, path, has_query, status, status_class, duration_us, request_bytes, response_bytes)
         SELECT ?, ?, ?, ?::timestamptz, gen_random_uuid(), 'GET', '/v1', false, 200, 2, 100, 0, 0 FROM generate_series(1, ?)",
        [Tenants::org('acme'), Tenants::environment('acme'), $route['id'], $at->format('Y-m-d H:i:s.uP'), $count],
    );
}

it('TEL-15 deletes logs older than 7 days and aggregates/stats older than 30 days by default, keeping recent rows', function () {
    $now = CarbonImmutable::now('UTC');
    $route = DemoTenants::gateway('acme')['routes'][0]['id'];

    $oldLog = Telemetry::log(['occurred_at' => $now->subDays(7)->subSecond()]);
    $keptLog = Telemetry::log(['occurred_at' => $now->subDays(7)->addMinute()]);
    Telemetry::aggregate($route, $now->subDays(31), 2, [100]);
    Telemetry::aggregate($route, $now->subDays(8), 2, [100]); // older than the log retention, younger than 30 days
    Telemetry::stats($now->subDays(31));
    Telemetry::stats($now->subDays(29));

    $this->artisan('telemetry:prune')
        ->expectsOutputToContain('request_logs: deleted 1 row(s)')
        ->expectsOutputToContain('metric_aggregates: deleted 1 row(s)')
        ->expectsOutputToContain('telemetry_ingestion_stats: deleted 1 row(s)')
        ->assertSuccessful();

    expect(DB::table('request_logs')->pluck('id')->all())->toBe([$keptLog])
        ->and(DB::table('request_logs')->where('id', $oldLog)->exists())->toBeFalse()
        ->and(DB::table('metric_aggregates')->count())->toBe(1)
        ->and(DB::table('telemetry_ingestion_stats')->count())->toBe(1);

    // Idempotent: a second run deletes nothing more.
    $this->artisan('telemetry:prune')->expectsOutputToContain('request_logs: deleted 0 row(s)')->assertSuccessful();
    expect(DB::table('request_logs')->count())->toBe(1);
});

it('TEL-15 uses the configured retention days', function () {
    $now = CarbonImmutable::now('UTC');
    Telemetry::log(['occurred_at' => $now->subDays(2)]);
    Telemetry::log(['occurred_at' => $now->subHours(23)]);

    $pruner = new TelemetryPruner(DB::connection(), RetentionSettings::fromConfig('1', '1'));
    $report = $pruner->prune($now);

    expect($report['request_logs']['deleted'])->toBe(1)
        ->and(DB::table('request_logs')->count())->toBe(1);
});

it('TEL-15 deletes in batches of 5,000 and stops after the batch limit', function () {
    $old = CarbonImmutable::now('UTC')->subDays(10);
    insertLogsAt($old, 5001);

    $report = app(TelemetryPruner::class)->prune();
    expect($report['request_logs'])->toMatchArray(['deleted' => 5001, 'batches' => 2, 'complete' => true])
        ->and(TelemetryPruner::BATCH_SIZE)->toBe(5000)
        ->and(TelemetryPruner::MAX_BATCHES)->toBe(200);

    // Batch limit: 3 batches of 10 over 45 old rows leave 15 for the next run.
    insertLogsAt($old, 45);
    $limited = new TelemetryPruner(DB::connection(), app(RetentionSettings::class), batchSize: 10, maxBatches: 3);
    expect($limited->prune()['request_logs'])->toMatchArray(['deleted' => 30, 'batches' => 3, 'complete' => false])
        ->and(DB::table('request_logs')->count())->toBe(15);
});

it('TEL-15 is scheduled hourly at minute 17 without overlapping', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn (Event $e) => str_contains((string) $e->command, 'telemetry:prune'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('17 * * * *')
        ->and($event->withoutOverlapping)->toBeTrue();
    expect(Artisan::all())->toHaveKey('telemetry:prune');
});

it('TEL-15 rejects invalid retention settings, and the app refuses to boot with them', function (mixed $logs, mixed $metrics) {
    expect(fn () => RetentionSettings::fromConfig($logs, $metrics))->toThrow(InvalidRetention::class);

    config(['apishield.telemetry.request_log_retention_days' => $logs, 'apishield.telemetry.metric_retention_days' => $metrics]);
    app()->forgetInstance(RetentionSettings::class);
    $provider = new TelemetryServiceProvider(app());
    $provider->register();

    expect(fn () => $provider->boot())->toThrow(InvalidRetention::class);
})->with([
    'metrics shorter than logs' => ['10', '9'],
    'logs above 90' => ['91', '400'],
    'logs zero' => ['0', '30'],
    'metrics above 400' => ['7', '401'],
    'not a number' => ['seven', '30'],
    'negative' => ['-1', '30'],
]);

it('TEL-15 accepts the defaults and the documented bounds', function () {
    $defaults = RetentionSettings::fromConfig(null, null);
    expect([$defaults->requestLogDays, $defaults->metricDays])->toBe([7, 30]);

    $max = RetentionSettings::fromConfig('90', '400');
    expect([$max->requestLogDays, $max->metricDays])->toBe([90, 400]);

    $equal = RetentionSettings::fromConfig(5, 5);
    expect([$equal->requestLogDays, $equal->metricDays])->toBe([5, 5]);
});
