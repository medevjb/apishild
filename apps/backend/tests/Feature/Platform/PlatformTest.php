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

it('OPS-03 Horizon is denied to guests and non-owners even with APP_ENV=local', function () {
    tenants();
    $this->app['env'] = 'local';

    $guest = api();
    $guest->get('/horizon')->assertForbidden();
    $guest->get('/horizon/api/stats')->assertForbidden();

    foreach (['admin', 'editor', 'viewer'] as $role) {
        as_('acme', $role)->get('/horizon/api/stats')->assertForbidden();
    }
});

it('OPS-03 Horizon is available to an authenticated organization owner', function () {
    tenants();
    $this->app['env'] = 'local';

    as_('acme', 'owner')->get('/horizon')->assertOk();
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
