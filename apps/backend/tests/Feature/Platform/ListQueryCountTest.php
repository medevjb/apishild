<?php

use Database\Seeders\DemoTenants;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApiClient;
use Tests\Support\Gateway\GoldenFixtureV2;
use Tests\Support\Telemetry;
use Tests\Support\Tenants;

/*
| Phase 5 self-review: no N+1 on list endpoints. Each list's SQL query count is measured with
| two added rows of each kind (so every eager load already runs), then with ten (services with
| targets, routes with policy links, consumers, keys, issuers, request logs with route and
| service references, audit rows with actors); the count must not change.
*/

/**
 * @return array<string, int> list path => number of SQL statements for one request
 */
function listQueryCounts(ApiClient $client): array
{
    $env = Tenants::environment('acme', 'dev');
    $consumer = DemoTenants::security('acme')['consumers'][0]['id'];
    $paths = [
        "/api/v1/environments/{$env}/services",
        "/api/v1/environments/{$env}/routes",
        "/api/v1/environments/{$env}/consumers",
        "/api/v1/consumers/{$consumer}/keys",
        "/api/v1/environments/{$env}/policies",
        "/api/v1/environments/{$env}/jwt-issuers",
        "/api/v1/environments/{$env}/request-logs?limit=100",
        '/api/v1/organizations/'.Tenants::org('acme').'/audit-logs?limit=100',
        '/api/v1/organizations/'.Tenants::org('acme').'/memberships',
    ];

    $counts = [];
    foreach ($paths as $path) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $client->get($path)->assertOk();
        $counts[$path] = count(DB::getQueryLog());
        $GLOBALS['listQueryLog'][$path][] = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();
    }

    return $counts;
}

it('list endpoints use a constant number of queries however many rows they return', function () {
    // The database session store sweeps expired sessions on a random 2 % of requests
    // (config/session.php lottery [2, 100]), which adds one DELETE to whichever request draws
    // it. That is unrelated to list queries and made this test fail intermittently (CI run
    // 48230808626: jwt-issuers 6 → 7), so the sweep is switched off here.
    config(['session.lottery' => [0, 100]]);
    $GLOBALS['listQueryLog'] = [];
    tenants();
    $env = Tenants::environment('acme', 'dev');
    $editor = as_('acme', 'editor');
    $reader = as_('acme', 'admin'); // audit logs need admin
    $ipLimit = $editor->post("/api/v1/environments/{$env}/policies", ['name' => 'IP', 'type' => 'rate_limit', 'config' => ['requests' => 5, 'window_seconds' => 1, 'key_by' => 'ip']])->assertCreated()->json('data.id');
    $cors = $editor->post("/api/v1/environments/{$env}/policies", ['name' => 'CORS', 'type' => 'cors', 'config' => ['allow_origins' => ['https://app.example.com'], 'allow_methods' => ['GET'], 'allow_headers' => [], 'expose_headers' => [], 'max_age_seconds' => null, 'allow_credentials' => false]])->assertCreated()->json('data.id');
    $demoConsumer = DemoTenants::security('acme')['consumers'][0]['id'];
    $grow = function (int $from, int $to) use ($editor, $env, $ipLimit, $cors, $demoConsumer): void {
        for ($i = $from; $i < $to; $i++) {
            $service = $editor->post("/api/v1/environments/{$env}/services", ['name' => "S{$i}", 'targets' => [
                ['host' => 'upstream-rest-a', 'port' => 8080, 'weight' => 50],
                ['host' => 'upstream-rest-b', 'port' => 8080, 'weight' => 50],
            ]])->assertCreated()->json('data.id');
            $editor->post("/api/v1/environments/{$env}/routes", ['name' => "R{$i}", 'service_id' => $service, 'methods' => ['GET', 'OPTIONS'], 'path_match' => 'prefix', 'path' => "/n{$i}", 'policy_ids' => [$ipLimit, $cors]])->assertCreated();
            $editor->post("/api/v1/environments/{$env}/consumers", ['name' => "C{$i}"])->assertCreated();
            $editor->post("/api/v1/consumers/{$demoConsumer}/keys", ['name' => "k{$i}"])->assertCreated();
            $editor->post("/api/v1/environments/{$env}/jwt-issuers", ['name' => "I{$i}", 'issuer' => "https://idp{$i}.example/", 'audiences' => ['a'], 'algorithms' => ['RS256'], 'jwks_source' => 'inline', 'jwks' => GoldenFixtureV2::jwks()])->assertCreated();
            Telemetry::log(['consumer_id' => $demoConsumer], 'acme', $i % 3);
        }
    };

    // Small lists first (so every eager load already runs), then many more rows.
    $grow(0, 2);
    $before = listQueryCounts($reader);
    $grow(2, 10);

    $after = listQueryCounts($reader);
    $reader->get("/api/v1/environments/{$env}/routes")->assertJsonCount(13, 'data');       // 3 seeded + 10
    $reader->get("/api/v1/consumers/{$demoConsumer}/keys")->assertJsonCount(10, 'data');

    foreach ($after as $path => $count) {
        if ($count !== $before[$path]) {
            [$small, $large] = $GLOBALS['listQueryLog'][$path];
            fwrite(STDERR, "\n{$path}: {$before[$path]} → {$count} queries\nonly with 2 rows:\n  ".implode("\n  ", array_diff($small, $large))."\nonly with 10 rows:\n  ".implode("\n  ", array_diff($large, $small))."\n");
        }
    }

    expect($after)->toBe($before);
});
