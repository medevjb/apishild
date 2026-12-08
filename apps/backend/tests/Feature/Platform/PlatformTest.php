<?php

use App\Http\Controllers\ReadinessController;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Tests\Support\Tenants;

it('keeps the framework liveness route and serves no web landing page', function () {
    $this->get('/up')->assertOk();
    $this->get('/')->assertNotFound()->assertJsonPath('error.code', 'not_found');
});

it('readiness reports ok when PostgreSQL, Redis and migrations are ready', function () {
    $this->get('/ready')
        ->assertOk()
        ->assertExactJson(['status' => 'ok'])
        ->assertHeader('X-Request-Id');
});

it('readiness returns 503 without details when Redis is unavailable', function () {
    config(['database.redis.default.port' => 1, 'database.redis.default.max_retries' => 0]);
    Redis::purge('default');

    $this->get('/ready')->assertStatus(503)->assertExactJson(['status' => 'unavailable']);
});

it('readiness sets no session cookie', function () {
    expect($this->get('/ready')->headers->getCookies())->toBeEmpty();
});

it('OPS-03 P5-02 Horizon is denied to guests and every tenant role, owners included, even with APP_ENV=local', function () {
    tenants();
    $this->app['env'] = 'local';
    expect(config('apishield.horizon_operator_user_ids'))->toBe([]);

    $guest = api();
    $guest->get('/horizon')->assertForbidden();
    $guest->get('/horizon/api/stats')->assertForbidden();

    foreach ([['acme', 'owner'], ['globex', 'owner'], ['acme', 'admin'], ['acme', 'editor'], ['acme', 'viewer']] as [$tenant, $role]) {
        $client = as_($tenant, $role);
        $client->get('/horizon/api/stats')->assertForbidden();
        $client->get('/horizon/api/jobs/failed')->assertForbidden();
    }
});

it('OPS-03 P5-02 Horizon is available only to an explicitly listed platform operator', function () {
    tenants();
    config(['apishield.horizon_operator_user_ids' => [strtolower(Tenants::user('acme', 'viewer'))]]);

    // Listed: allowed whatever the tenant role. Not listed: an owner is still refused.
    as_('acme', 'viewer')->get('/horizon/api/stats')->assertOk();
    as_('acme', 'owner')->get('/horizon/api/stats')->assertForbidden();
    as_('globex', 'owner')->get('/horizon/api/stats')->assertForbidden();
});

it('AUTH-08 no GET/HEAD route maps to a mutating action', function () {
    $readActions = ['index', 'show', 'me', '__invoke'];
    $offenders = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $r) => in_array('GET', $r->methods(), true))
        ->reject(fn (RoutingRoute $r) => str_starts_with($r->uri(), 'horizon')) // vendor UI, read endpoints
        ->filter(function (RoutingRoute $r) use ($readActions) {
            $action = $r->getActionMethod();

            return $r->getActionName() !== 'Closure'
                && ! in_array($action, $readActions, true)
                && ! str_contains($r->getActionName(), 'CsrfCookieController@show')
                && ! str_contains($r->getActionName(), 'HealthCheck')
                && $r->getActionName() !== ReadinessController::class;
        })
        ->map(fn (RoutingRoute $r) => $r->uri().' => '.$r->getActionName())
        ->values()
        ->all();

    expect($offenders)->toBe([]);
});

it('AUTH-13 there is no public signup route', function () {
    $uris = collect(Route::getRoutes()->getRoutes())->map(fn (RoutingRoute $r) => $r->uri());

    expect($uris->filter(fn (string $uri) => preg_match('/regist|signup|sign-up|password\/(reset|forgot)/i', $uri))->all())->toBe([]);

    $client = api();
    $client->validateContract = false;
    $client->csrf();
    expect($client->post('/register', ['email' => 'x@y.z'])->getStatusCode())->toBeIn([404, 405])
        ->and($client->post('/api/v1/auth/register', ['email' => 'x@y.z'])->getStatusCode())->toBeIn([404, 405]);
});

it('OPS-06 the suite runs on PostgreSQL with a _test database and a real Redis', function () {
    expect(config('database.default'))->toBe('pgsql')
        ->and(config('database.connections.pgsql.database'))->toEndWith('_test')
        ->and(Redis::connection()->ping())->toBeTruthy();
});

it('has the separate migrator connection falling back to the runtime credentials', function () {
    expect(config('database.connections.pgsql_migrator.driver'))->toBe('pgsql')
        ->and(config('database.connections.pgsql_migrator.database'))->toBe(config('database.connections.pgsql.database'));
});

it('the Tenants helper matches seeded fixture ids', function () {
    expect(Tenants::org('acme'))->not->toBe(Tenants::org('globex'));
});
