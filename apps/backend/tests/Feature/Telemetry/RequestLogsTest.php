<?php

use App\Models\Environment;
use App\Models\RequestLog;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoTenants;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Telemetry;
use Tests\Support\Tenants;

/*
| Request logs API (openapi listRequestLogs/getRequestLog, API.md §15.2–15.4). Rows are
| inserted as fixtures the way the telemetry receiver writes them (TEL-10, TEN-10, TEL-07).
*/

beforeEach(fn () => tenants());

function logsUrl(string $tenant = 'acme', string $env = 'dev'): string
{
    return '/api/v1/environments/'.Tenants::environment($tenant, $env).'/request-logs';
}

it('TEL-10 lists the last 24 hours newest first with the documented shape', function () {
    $now = CarbonImmutable::now('UTC');
    $old = Telemetry::log(['occurred_at' => $now->subHours(30)]);
    $a = Telemetry::log(['occurred_at' => $now->subMinutes(10), 'status' => 404, 'response_flags' => 'NR', 'upstream_attempts' => null, 'service_id' => null, 'response_code_details' => 'route_not_found']);
    $b = Telemetry::log(['occurred_at' => $now->subMinutes(2), 'duration_us' => 2500, 'has_query' => true, 'consumer_id' => (string) Str::uuid()]);

    $response = as_('acme', 'viewer')->get(logsUrl())->assertOk();

    expect($response->json('data.*.id'))->toBe([$b, $a])
        ->and($response->json('meta.limit'))->toBe(25)
        ->and($response->json('meta.next_cursor'))->toBeNull()
        ->and($response->json('meta.telemetry'))->toBe(['status' => 'unavailable', 'last_write_at' => null, 'loss_detected' => false]);

    $route = DemoTenants::gateway('acme')['routes'][0];
    expect($response->json('data.0'))->toMatchArray([
        'organization_id' => Tenants::org('acme'),
        'environment_id' => Tenants::environment('acme'),
        'route' => ['id' => $route['id'], 'name' => 'REST v1', 'path_match' => 'prefix', 'path' => '/v1', 'deleted' => false],
        'service' => ['id' => $route['service_id'], 'name' => 'REST API', 'deleted' => false],
        'method' => 'GET', 'path' => '/v1/items', 'has_query' => true, 'path_truncated' => false,
        'status' => 200, 'status_class' => '2xx', 'duration_ms' => 2.5, 'upstream_attempts' => 1,
        'response_flags' => [], 'user_agent' => 'pest/1.0',
    ])->and($response->json('data.1'))->toMatchArray([
        'service' => null, 'status_class' => '4xx', 'response_flags' => ['NR'], 'upstream_attempts' => null,
        'response_code_details' => 'route_not_found', 'consumer_id' => null,
    ]);

    expect($response->json('data.*.id'))->not->toContain($old);
});

it('TEL-10 applies every filter; foreign or unknown IDs match nothing; malformed IDs are 422', function () {
    $now = CarbonImmutable::now('UTC');
    $consumer = (string) Str::uuid();
    $requestId = (string) Str::uuid();
    $routes = DemoTenants::gateway('acme')['routes'];

    $rest = Telemetry::log(['occurred_at' => $now->subMinutes(9), 'duration_us' => 900, 'consumer_id' => $consumer, 'request_id' => $requestId]);
    $graphql = Telemetry::log(['occurred_at' => $now->subMinutes(8), 'method' => 'POST', 'path' => '/graphql', 'status' => 503, 'duration_us' => 40_000], 'acme', 1);
    $none = Telemetry::log(['occurred_at' => $now->subMinutes(7), 'status' => 0, 'upstream_attempts' => null, 'response_flags' => 'DC']);
    $webhook = Telemetry::log(['occurred_at' => $now->subMinutes(6), 'method' => 'POST', 'path' => '/webhooks/github', 'status' => 401, 'duration_us' => 300], 'acme', 2);

    $client = as_('acme', 'editor');
    $ids = fn (array $query): array => $client->get(logsUrl(), $query)->assertOk()->json('data.*.id');

    expect($ids(['route_id' => $routes[1]['id']]))->toBe([$graphql])
        ->and($ids(['service_id' => $routes[2]['service_id']]))->toBe([$webhook])
        ->and($ids(['consumer_id' => strtoupper($consumer)]))->toBe([$rest])
        ->and($ids(['request_id' => $requestId]))->toBe([$rest])
        ->and($ids(['status' => 503]))->toBe([$graphql])
        ->and($ids(['status' => 0]))->toBe([$none])
        ->and($ids(['status_class' => 'none']))->toBe([$none])
        ->and($ids(['status_class' => '4xx']))->toBe([$webhook])
        ->and($ids(['method' => 'POST']))->toBe([$webhook, $graphql])
        ->and($ids(['min_duration_ms' => 1]))->toBe([$none, $graphql])
        ->and($ids(['min_duration_ms' => 40]))->toBe([$graphql])
        ->and($ids(['method' => 'POST', 'status_class' => '5xx']))->toBe([$graphql]);

    // Another tenant's route, an unknown id: no rows, no error (no enumeration).
    expect($ids(['route_id' => DemoTenants::gateway('globex')['routes'][0]['id']]))->toBe([])
        ->and($ids(['service_id' => (string) Str::uuid()]))->toBe([]);

    foreach ([['route_id' => 'nope'], ['status' => 600], ['status_class' => '6xx'], ['method' => 'get'], ['min_duration_ms' => -1], ['sort' => 'status'], ['limit' => 0], ['limit' => 101], ['from' => 'yesterday'], ['to' => '2026-13-40T00:00:00Z']] as $query) {
        $client->get(logsUrl(), $query)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    }
});

it('TEN-10 another tenant\'s logs are invisible: their environment and their log ids are 404', function () {
    $acmeLog = Telemetry::log();
    $globexLog = Telemetry::log([], 'globex');

    $globex = as_('globex', 'owner');
    expect($globex->get(logsUrl('globex'))->assertOk()->json('data.*.id'))->toBe([$globexLog]);
    $globex->get(logsUrl('acme'))->assertNotFound();
    $globex->get('/api/v1/request-logs/'.$acmeLog)->assertNotFound();

    $acme = as_('acme', 'viewer');
    expect($acme->get(logsUrl('acme'))->json('data.*.id'))->toBe([$acmeLog]);
    $acme->get('/api/v1/request-logs/'.$globexLog)->assertNotFound();
    $acme->get('/api/v1/request-logs/'.$acmeLog)->assertOk()->assertJsonPath('data.id', $acmeLog);
    // The staging environment has no traffic of its own.
    expect($acme->get(logsUrl('acme', 'staging'))->assertOk()->json('data'))->toBe([]);
    $acme->get('/api/v1/request-logs/'.Str::uuid())->assertNotFound();
    api()->get(logsUrl())->assertUnauthorized();
});

it('TEL-10 logs of a deleted environment are no longer reachable', function () {
    $log = Telemetry::log([], 'acme');
    Environment::query()->whereKey(Tenants::environment('acme'))->update(['deleted_at' => now()]);

    $client = as_('acme', 'owner');
    $client->get(logsUrl())->assertNotFound();
    $client->get('/api/v1/request-logs/'.$log)->assertNotFound();
});

it('TEL-10 paginates with a stable cursor that keeps its window while new traffic arrives', function () {
    $t = CarbonImmutable::now('UTC')->subMinutes(30)->startOfSecond();
    // Five rows share one occurred_at: the id breaks ties.
    $ids = [];
    foreach (range(1, 5) as $i) {
        $ids[] = Telemetry::log(['occurred_at' => $t]);
    }
    $ids[] = Telemetry::log(['occurred_at' => $t->subMinute()]);
    $expected = DB::table('request_logs')->orderByDesc('occurred_at')->orderByDesc('id')->pluck('id')->all();

    $client = as_('acme', 'viewer');
    $first = $client->get(logsUrl(), ['limit' => 2])->assertOk();
    $window = [$first->json('meta.from'), $first->json('meta.to')];

    // New traffic after the first page must not shift later pages.
    Telemetry::log(['occurred_at' => CarbonImmutable::now('UTC')->addMilliseconds(5)]);

    $seen = $first->json('data.*.id');
    $cursor = $first->json('meta.next_cursor');
    while ($cursor !== null) {
        $page = $client->get(logsUrl(), ['limit' => 2, 'cursor' => $cursor])->assertOk();
        expect([$page->json('meta.from'), $page->json('meta.to')])->toBe($window);
        $seen = array_merge($seen, $page->json('data.*.id'));
        $last = $page;
        $cursor = $page->json('meta.next_cursor');
    }

    expect($seen)->toBe($expected);

    // Walking back from the last page returns the previous page.
    $back = $client->get(logsUrl(), ['limit' => 2, 'cursor' => $last->json('meta.prev_cursor')])->assertOk();
    expect($back->json('data.*.id'))->toBe(array_slice($expected, 2, 2));

    // Ascending order and a cursor bound to other filters.
    expect($client->get(logsUrl(), ['sort' => 'occurred_at', 'limit' => 3])->json('data.*.id'))->toBe(array_slice(array_reverse($expected), 0, 3));
    $client->get(logsUrl(), ['limit' => 2, 'cursor' => $first->json('meta.next_cursor'), 'status' => 200])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    $client->get(logsUrl(), ['cursor' => 'not-a-cursor'])->assertStatus(422);
});

it('TEL-10 bounds the window: from inclusive, to exclusive, at most 31 days, from before to', function () {
    $t = CarbonImmutable::parse('2026-11-20T10:00:00Z');
    $atFrom = Telemetry::log(['occurred_at' => $t]);
    $atTo = Telemetry::log(['occurred_at' => $t->addHour()]);
    $inside = Telemetry::log(['occurred_at' => $t->addMinutes(30)]);

    $client = as_('acme', 'viewer');
    $response = $client->get(logsUrl(), ['from' => '2026-11-20T16:00:00+06:00', 'to' => '2026-11-20T11:00:00Z'])->assertOk();
    expect($response->json('data.*.id'))->toBe([$inside, $atFrom])
        ->and($response->json('meta.from'))->toBe('2026-11-20T10:00:00.000Z')
        ->and($response->json('meta.to'))->toBe('2026-11-20T11:00:00.000Z')
        ->and($response->json('data.*.id'))->not->toContain($atTo);

    // Only `to`: from = to − 24 h.
    expect($client->get(logsUrl(), ['to' => '2026-11-21T09:59:59Z'])->json('data.*.id'))->toBe([$atTo, $inside, $atFrom])
        ->and($client->get(logsUrl(), ['to' => '2026-11-21T09:59:59Z'])->json('meta.from'))->toBe('2026-11-20T09:59:59.000Z');

    $client->get(logsUrl(), ['from' => '2026-11-20T11:00:00Z', 'to' => '2026-11-20T11:00:00Z'])
        ->assertStatus(422)->assertJsonPath('error.code', 'invalid_time_range')->assertJsonPath('error.details.max_days', 31);
    $client->get(logsUrl(), ['from' => '2026-10-01T00:00:00Z', 'to' => '2026-11-01T00:00:01Z'])
        ->assertStatus(422)->assertJsonPath('error.code', 'invalid_time_range')->assertJsonStructure(['error' => ['fields' => ['from']]]);
    $client->get(logsUrl(), ['from' => '2026-10-01T00:00:00Z', 'to' => '2026-11-01T00:00:00Z'])->assertOk();
});

it('TEL-04 returns paths, user agents and identities literally as JSON strings, never interpreted', function () {
    $hostile = "/v1/a\r\nX-Injected: 1\e[31m{\"status\":500}</script><img src=x onerror=alert(1)>";
    $id = Telemetry::log(['path' => $hostile, 'user_agent' => "<b>ua</b>\u{202E}", 'jwt_sub' => '"); DROP TABLE users; --', 'request_content_type' => 'text/html; <x>']);

    $response = as_('acme', 'viewer')->get('/api/v1/request-logs/'.$id)->assertOk();

    expect($response->json('data.path'))->toBe($hostile)
        ->and($response->json('data.user_agent'))->toBe("<b>ua</b>\u{202E}")
        ->and($response->json('data.jwt_sub'))->toBe('"); DROP TABLE users; --')
        ->and($response->headers->get('Content-Type'))->toContain('application/json')
        ->and($response->getContent())->not->toContain("\r\n")
        ->and($response->getContent())->not->toContain("\e");
});

it('TEL-07 unmatched traffic cannot be stored for any tenant: route, environment and organization are NOT NULL', function (string $column) {
    DB::beginTransaction();
    try {
        Telemetry::log([$column => null]);
        $this->fail("A request log without {$column} was stored.");
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('23502');
    } finally {
        DB::rollBack();
    }
})->with(['route_id', 'environment_id', 'organization_id']);

it('TEL-10 the request log model refuses writes from Laravel', function () {
    $log = RequestLog::query()->findOrFail(Telemetry::log());

    expect(fn () => $log->forceFill(['path' => '/x'])->save())->toThrow(LogicException::class);
});

it('TEL-06 meta.telemetry reports ok, degraded (loss in the window) and unavailable (no recent receiver write)', function () {
    $now = CarbonImmutable::now('UTC');
    $client = as_('acme', 'viewer');

    Telemetry::stats($now->subSeconds(20));
    expect($client->get(logsUrl())->json('meta.telemetry'))->toMatchArray(['status' => 'ok', 'loss_detected' => false])
        ->and($client->get(logsUrl())->json('meta.telemetry.last_write_at'))->not->toBeNull();

    // A queue-full drop two hours ago is inside the default 24 h window, not inside the last 30 minutes.
    Telemetry::stats($now->subHours(2), ['entries_dropped_queue_full' => 3]);
    expect($client->get(logsUrl())->json('meta.telemetry'))->toMatchArray(['status' => 'degraded', 'loss_detected' => true])
        ->and($client->get(logsUrl(), ['from' => $now->subMinutes(30)->toIso8601ZuluString()])->json('meta.telemetry'))->toMatchArray(['status' => 'ok', 'loss_detected' => false]);

    // Receiver silent for more than 90 s.
    DB::table('telemetry_ingestion_stats')->delete();
    Telemetry::stats($now->subSeconds(91));
    expect($client->get(logsUrl())->json('meta.telemetry.status'))->toBe('unavailable');
});
