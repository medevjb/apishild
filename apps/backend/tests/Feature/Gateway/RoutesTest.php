<?php

use App\Models\AuditLog;
use App\Models\Environment;
use App\Models\GatewayRoute;
use App\Models\Service;
use Database\Seeders\DemoTenants;
use Tests\Support\Tenants;

/*
| Routes (openapi Routes, DOMAIN_MODEL §5.3, contract §5.2).
*/

function routesUrl(string $tenant = 'acme', string $env = 'dev'): string
{
    return '/api/v1/environments/'.Tenants::environment($tenant, $env).'/routes';
}

function routeBody(array $overrides = []): array
{
    return array_replace([
        'name' => 'Items',
        'service_id' => DemoTenants::gateway('acme')['services'][0]['id'],
        'methods' => ['POST', 'GET'],
        'path_match' => 'prefix',
        'path' => '/api/items',
        'priority' => 10,
    ], $overrides);
}

beforeEach(fn () => tenants());

it('CFG-02 creates a route with sorted methods and an audit row', function () {
    $response = as_('acme', 'editor')->post(routesUrl(), routeBody(['prefix_rewrite' => '/v1/items']))->assertCreated();

    expect($response->json('data'))->toMatchArray([
        'name' => 'Items',
        'methods' => ['GET', 'POST'],
        'path_match' => 'prefix',
        'path' => '/api/items',
        'priority' => 10,
        'prefix_rewrite' => '/v1/items',
        'version' => 1,
    ]);
    $response->assertHeader('Location', '/api/v1/routes/'.$response->json('data.id'));
    expect(AuditLog::query()->where('action', 'route.created')->sole()->after['methods'])->toBe(['GET', 'POST']);
});

it('CFG-02 lists routes sorted by -priority by default and filters by service', function () {
    $client = as_('acme', 'viewer');
    as_('acme', 'editor')->post(routesUrl(), routeBody())->assertCreated();

    $list = $client->get(routesUrl())->assertOk();
    expect($list->json('data.0.name'))->toBe('Items')->and($list->json('data'))->toHaveCount(4);

    $graphql = DemoTenants::gateway('acme')['services'][1]['id'];
    expect($client->get(routesUrl(), ['service_id' => $graphql])->json('data.*.name'))->toBe(['GraphQL'])
        ->and($client->get(routesUrl(), ['sort' => 'name'])->json('data.*.name'))->toBe(['GraphQL', 'Items', 'REST v1', 'Webhooks']);
    $client->get(routesUrl(), ['service_id' => 'nope'])->assertStatus(422);
});

it('CFG-02 rejects invalid route grammar', function (array $body, string $field) {
    as_('acme', 'editor')->post(routesUrl(), routeBody($body))
        ->assertStatus(422)
        ->assertJsonStructure(['error' => ['fields' => [$field]]]);
})->with([
    'no leading slash' => [['path' => 'api'], 'path'],
    'empty segment' => [['path' => '/api//x'], 'path'],
    'dot segment' => [['path' => '/api/../x'], 'path'],
    'percent' => [['path' => '/api/%2e'], 'path'],
    'query' => [['path' => '/api?x=1'], 'path'],
    'prefix trailing slash' => [['path' => '/api/'], 'path'],
    'empty methods' => [['methods' => []], 'methods'],
    'star combined' => [['methods' => ['*', 'GET']], 'methods'],
    'duplicate methods' => [['methods' => ['GET', 'GET']], 'methods'],
    'unknown method' => [['methods' => ['TRACE']], 'methods'],
    'lower-case method' => [['methods' => ['get']], 'methods'],
    'exact with rewrite' => [['path_match' => 'exact', 'prefix_rewrite' => '/x'], 'prefix_rewrite'],
    'rewrite equals path' => [['prefix_rewrite' => '/api/items'], 'prefix_rewrite'],
    'rewrite trailing slash' => [['prefix_rewrite' => '/x/'], 'prefix_rewrite'],
    'priority range' => [['priority' => 1001], 'priority'],
    'path_match' => [['path_match' => 'regex'], 'path_match'],
]);

it('CFG-02 service_id must be a live service of the same environment (one message for every case)', function () {
    $client = as_('acme', 'editor');
    $messages = [];

    $staging = Service::query()->create(['organization_id' => Tenants::org('acme'), 'environment_id' => Tenants::environment('acme', 'staging'), 'name' => 'Other env', 'protocol' => 'http1', 'connect_timeout_ms' => 2000, 'request_timeout_ms' => 15000]);
    $deleted = Service::query()->create(['organization_id' => Tenants::org('acme'), 'environment_id' => Tenants::environment('acme', 'dev'), 'name' => 'Gone', 'protocol' => 'http1', 'connect_timeout_ms' => 2000, 'request_timeout_ms' => 15000]);
    $deleted->delete();

    foreach ([$staging->id, $deleted->id, DemoTenants::gateway('globex')['services'][0]['id'], '01939440-a000-7fff-8000-000000000000', 'not-a-uuid'] as $id) {
        $messages[] = $client->post(routesUrl(), routeBody(['service_id' => $id]))->assertStatus(422)->json('error.fields.service_id.0');
    }

    expect(array_unique($messages))->toHaveCount(1);
});

it('CFG-04 collision: same priority, path_match and path with overlapping methods is 409 route_conflict', function () {
    $client = as_('acme', 'editor');
    $first = $client->post(routesUrl(), routeBody())->assertCreated()->json('data.id');

    $conflict = $client->post(routesUrl(), routeBody(['name' => 'Clash', 'methods' => ['GET', 'PUT']]))->assertStatus(409);
    expect($conflict->json('error.code'))->toBe('route_conflict')
        ->and($conflict->json('error.details.conflicts'))->toBe([[
            'route_id' => $first, 'name' => 'Items', 'priority' => 10, 'path_match' => 'prefix', 'path' => '/api/items', 'overlapping_methods' => ['GET'],
        ]]);

    // `*` overlaps everything.
    $client->post(routesUrl(), routeBody(['name' => 'Star', 'methods' => ['*']]))->assertStatus(409);

    // Disjoint methods, other priority, other match type or other path are fine.
    $client->post(routesUrl(), routeBody(['name' => 'Put', 'methods' => ['PUT']]))->assertCreated();
    $client->post(routesUrl(), routeBody(['name' => 'P11', 'priority' => 11]))->assertCreated();
    $client->post(routesUrl(), routeBody(['name' => 'Exact', 'path_match' => 'exact']))->assertCreated();
    $client->post(routesUrl(), routeBody(['name' => 'Case', 'path' => '/API/items']))->assertCreated();
});

it('CFG-04 collision is checked against the resulting state on update, excluding the route itself', function () {
    $client = as_('acme', 'editor');
    $a = $client->post(routesUrl(), routeBody(['name' => 'A', 'methods' => ['GET']]))->json('data');
    $b = $client->post(routesUrl(), routeBody(['name' => 'B', 'methods' => ['POST']]))->json('data');

    $client->patch("/api/v1/routes/{$a['id']}", ['methods' => ['GET', 'HEAD'], 'version' => 1])->assertOk();
    $client->patch("/api/v1/routes/{$b['id']}", ['methods' => ['HEAD'], 'version' => 1])
        ->assertStatus(409)->assertJsonPath('error.details.conflicts.0.route_id', $a['id']);

    // Switching to exact needs prefix_rewrite cleared in the same request.
    $c = $client->post(routesUrl(), routeBody(['name' => 'C', 'path' => '/c', 'prefix_rewrite' => '/z']))->json('data');
    $client->patch("/api/v1/routes/{$c['id']}", ['path_match' => 'exact', 'version' => 1])->assertStatus(422);
    $client->patch("/api/v1/routes/{$c['id']}", ['path_match' => 'exact', 'prefix_rewrite' => null, 'version' => 1])
        ->assertOk()->assertJsonPath('data.prefix_rewrite', null)->assertJsonPath('data.version', 2);

    $client->patch("/api/v1/routes/{$c['id']}", ['priority' => 2, 'version' => 1])->assertStatus(409)->assertJsonPath('error.code', 'stale_version');
});

it('CFG-09 enforces 200 routes per environment', function () {
    $service = DemoTenants::gateway('acme')['services'][0]['id'];
    for ($i = 0; $i < 197; $i++) {
        GatewayRoute::query()->create(['organization_id' => Tenants::org('acme'), 'environment_id' => Tenants::environment('acme'), 'service_id' => $service, 'name' => "R{$i}", 'methods' => ['GET'], 'path_match' => 'exact', 'path' => "/r{$i}", 'priority' => 0]);
    }

    as_('acme', 'editor')->post(routesUrl(), routeBody())
        ->assertStatus(422)->assertJsonPath('error.code', 'limit_exceeded')->assertJsonPath('error.details.max', 200);
});

it('CFG-02 deletes routes (soft) with an audit row; RBAC and tenancy', function () {
    $draft = DemoTenants::gateway('acme');
    $route = $draft['routes'][2]['id'];

    as_('acme', 'viewer')->delete("/api/v1/routes/{$route}")->assertForbidden();
    as_('globex', 'owner')->get("/api/v1/routes/{$route}")->assertNotFound();
    as_('globex', 'owner')->delete("/api/v1/routes/{$route}")->assertNotFound();
    as_('globex', 'owner')->post(routesUrl('acme'), routeBody())->assertNotFound();

    as_('acme', 'editor')->delete("/api/v1/routes/{$route}")->assertNoContent();
    as_('acme', 'editor')->get("/api/v1/routes/{$route}")->assertNotFound();
    expect(GatewayRoute::withTrashed()->find($route)?->trashed())->toBeTrue()
        ->and(AuditLog::query()->where('action', 'route.deleted')->sole()->resource_id)->toBe($route);
});

it('CFG-02 routes of a deleted environment are 404', function () {
    $route = DemoTenants::gateway('acme')['routes'][0]['id'];
    Environment::query()->whereKey(Tenants::environment('acme'))->update(['deleted_at' => now()]);

    as_('acme', 'owner')->get("/api/v1/routes/{$route}")->assertNotFound();
});
