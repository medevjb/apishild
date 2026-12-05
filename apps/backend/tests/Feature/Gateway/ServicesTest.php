<?php

use App\Domain\Gateway\Destinations\DestinationPolicy;
use App\Models\AuditLog;
use App\Models\GatewayRoute;
use App\Models\Service;
use Database\Seeders\DemoTenants;
use Tests\Support\Tenants;

/*
| Services with embedded upstream targets (openapi Services, DOMAIN_MODEL §5.1–5.2).
*/

function servicesUrl(string $tenant = 'acme', string $env = 'staging'): string
{
    return '/api/v1/environments/'.Tenants::environment($tenant, $env).'/services';
}

function serviceBody(array $overrides = []): array
{
    return array_replace([
        'name' => 'Orders',
        'targets' => [['host' => 'upstream-rest-b', 'port' => 8080, 'weight' => 10], ['host' => 'upstream-rest-a', 'port' => 8080]],
    ], $overrides);
}

beforeEach(fn () => tenants());

it('CFG-01 creates a service with sorted targets, defaults and an audit row', function () {
    $response = as_('acme', 'editor')->post(servicesUrl(), serviceBody(['description' => 'Order API']))->assertCreated();

    $id = $response->json('data.id');
    $response->assertHeader('Location', '/api/v1/services/'.$id);
    expect($response->json('data'))->toMatchArray([
        'name' => 'Orders',
        'description' => 'Order API',
        'protocol' => 'http1',
        'connect_timeout_ms' => 2000,
        'request_timeout_ms' => 15000,
        'route_count' => 0,
        'version' => 1,
        'environment_id' => Tenants::environment('acme', 'staging'),
        'organization_id' => Tenants::org('acme'),
    ])->and($response->json('data.targets'))->toBe([
        ['host' => 'upstream-rest-a', 'port' => 8080, 'weight' => 100],
        ['host' => 'upstream-rest-b', 'port' => 8080, 'weight' => 10],
    ]);

    $audit = AuditLog::query()->where('action', 'service.created')->sole();
    expect($audit->resource_id)->toBe($id)
        ->and($audit->environment_id)->toBe(Tenants::environment('acme', 'staging'))
        ->and($audit->after['targets'])->toHaveCount(2)
        ->and($audit->after['name'])->toBe('Orders');
});

it('CFG-01 lists, searches and shows services with route counts', function () {
    $client = as_('acme', 'viewer');
    $list = $client->get(servicesUrl('acme', 'dev'))->assertOk();

    expect(collect($list->json('data'))->pluck('name')->all())->toBe(['GraphQL API', 'REST API', 'Webhook receiver'])
        ->and(collect($list->json('data'))->pluck('route_count')->all())->toBe([1, 1, 1]);

    expect($client->get(servicesUrl('acme', 'dev'), ['q' => 'graph'])->json('data.*.name'))->toBe(['GraphQL API']);

    $rest = DemoTenants::gateway('acme')['services'][0]['id'];
    $client->get('/api/v1/services/'.$rest)->assertOk()->assertJsonPath('data.targets.0.weight', 75);
});

it('CFG-01 validates fields (422) with field errors', function (array $body, string $field) {
    as_('acme', 'editor')->post(servicesUrl(), serviceBody($body))
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonStructure(['error' => ['fields' => [$field]]]);
})->with([
    'missing targets' => [['targets' => []], 'targets'],
    'upper-case host (SSRF-07)' => [['targets' => [['host' => 'Upstream-Rest-A', 'port' => 8080]]], 'targets.0.host'],
    'ipv6 literal' => [['targets' => [['host' => '::1', 'port' => 8080]]], 'targets.0.host'],
    'scheme' => [['targets' => [['host' => 'http://x.example', 'port' => 8080]]], 'targets.0.host'],
    'octal ipv4 (SSRF-02)' => [['targets' => [['host' => '0177.0.0.1', 'port' => 8080]]], 'targets.0.host'],
    'short ipv4 (SSRF-02)' => [['targets' => [['host' => '127.1', 'port' => 8080]]], 'targets.0.host'],
    'hex ipv4 (SSRF-02)' => [['targets' => [['host' => '0x7f.0.0.1', 'port' => 8080]]], 'targets.0.host'],
    'port range' => [['targets' => [['host' => 'upstream-rest-a', 'port' => 70000]]], 'targets.0.port'],
    'weight range' => [['targets' => [['host' => 'upstream-rest-a', 'port' => 8080, 'weight' => 0]]], 'targets.0.weight'],
    'duplicate target' => [['targets' => [['host' => 'upstream-rest-a', 'port' => 8080], ['host' => 'upstream-rest-a', 'port' => 8080]]], 'targets.1.host'],
    'connect timeout' => [['connect_timeout_ms' => 50], 'connect_timeout_ms'],
    'protocol' => [['protocol' => 'grpc'], 'protocol'],
]);

it('SSRF-01 refuses denied destinations with destination_not_allowed and no IPs in the output', function (string $host, int $port, string $reason, string $field) {
    $response = as_('acme', 'editor')->post(servicesUrl(), serviceBody(['targets' => [
        ['host' => 'upstream-rest-a', 'port' => 8080],
        ['host' => $host, 'port' => $port],
    ]]))->assertStatus(422);

    expect($response->json('error.code'))->toBe('destination_not_allowed')
        ->and($response->json('error.details.targets'))->toBe([['index' => 1, 'reason' => $reason]])
        ->and($response->json('error.fields'))->toHaveKey("targets.1.{$field}")
        ->and($response->getContent())->not->toContain('10.0.0.5');
    expect(Service::query()->where('name', 'Orders')->exists())->toBeFalse();
})->with([
    'denied port' => ['upstream-rest-a', 5432, 'port_denied', 'port'],
    'admin port' => ['upstream-rest-a', 9901, 'port_denied', 'port'],
    'compose name' => ['postgres', 8080, 'internal_name', 'host'],
    'localhost' => ['localhost', 8080, 'internal_name', 'host'],
    'gateway host' => ['dev.storefront.acme.localhost', 8080, 'internal_name', 'host'],
    'metadata' => ['metadata.google.internal', 80, 'internal_name', 'host'],
    'single label' => ['intranet', 8080, 'internal_name', 'host'],
    'decimal ip single label' => ['2130706433', 8080, 'internal_name', 'host'],
    'not allowlisted' => ['api.example.com', 443, 'not_on_allowlist', 'host'],
    'private literal' => ['10.0.0.5', 8080, 'not_on_allowlist', 'host'],
]);

it('SSRF-05 with ALLOW_PUBLIC the IP and DNS checks apply (fake resolver)', function () {
    app()->instance(DestinationPolicy::class, new DestinationPolicy(['upstream-rest-a'], true));
    currentTest()->gateway()->dns->set('public.example.com', ['93.184.216.34'])->set('rebind.example.com', ['93.184.216.34', '10.1.2.3']);

    $client = as_('acme', 'editor');
    $client->post(servicesUrl(), serviceBody(['name' => 'Public', 'targets' => [['host' => 'public.example.com', 'port' => 443]]]))->assertCreated();
    $client->post(servicesUrl(), serviceBody(['name' => 'Literal', 'targets' => [['host' => '93.184.216.34', 'port' => 443]]]))->assertCreated();

    foreach ([['rebind.example.com', 'resolves_to_denied_range'], ['nx.example.com', 'unresolvable'], ['169.254.169.254', 'ip_denied_range'], ['100.64.0.1', 'ip_denied_range']] as [$host, $reason]) {
        $response = $client->post(servicesUrl(), serviceBody(['name' => 'Bad', 'targets' => [['host' => $host, 'port' => 443]]]))->assertStatus(422);
        expect($response->json('error.details.targets.0.reason'))->toBe($reason)
            ->and($response->getContent())->not->toContain('10.1.2.3');
    }
});

it('CFG-09 enforces 50 services and 16 targets per service', function () {
    $env = Tenants::environment('acme', 'staging');
    for ($i = 0; $i < 50; $i++) {
        Service::query()->create(['organization_id' => Tenants::org('acme'), 'environment_id' => $env, 'name' => "S{$i}", 'protocol' => 'http1', 'connect_timeout_ms' => 2000, 'request_timeout_ms' => 15000]);
    }

    as_('acme', 'editor')->post(servicesUrl(), serviceBody())
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'limit_exceeded')
        ->assertJsonPath('error.details.limit', 'services')
        ->assertJsonPath('error.details.max', 50);

    $targets = array_map(fn (int $i) => ['host' => 'upstream-rest-a', 'port' => 8000 + $i + 100], range(1, 17));
    as_('acme', 'editor')->post(servicesUrl('acme', 'dev'), serviceBody(['targets' => $targets]))->assertStatus(422);
});

it('CFG-01 names are unique per environment, case-insensitively', function () {
    $client = as_('acme', 'editor');
    $client->post(servicesUrl(), serviceBody())->assertCreated();
    $client->post(servicesUrl(), serviceBody(['name' => 'ORDERS']))->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['name']]]);
    // Same name in another environment is fine.
    $client->post(servicesUrl('acme', 'dev'), serviceBody())->assertCreated();
});

it('CFG-01 updates with optimistic version; targets replace the whole set', function () {
    $client = as_('acme', 'editor');
    $id = $client->post(servicesUrl(), serviceBody())->json('data.id');

    $updated = $client->patch("/api/v1/services/{$id}", ['request_timeout_ms' => 30000, 'targets' => [['host' => 'upstream-graphql', 'port' => 8080]], 'version' => 1])->assertOk();
    expect($updated->json('data.version'))->toBe(2)
        ->and($updated->json('data.request_timeout_ms'))->toBe(30000)
        ->and($updated->json('data.targets'))->toBe([['host' => 'upstream-graphql', 'port' => 8080, 'weight' => 100]]);

    $client->patch("/api/v1/services/{$id}", ['name' => 'Stale', 'version' => 1])
        ->assertStatus(409)->assertJsonPath('error.code', 'stale_version')->assertJsonPath('error.details.current_version', 2);

    $client->patch("/api/v1/services/{$id}", ['version' => 2])->assertStatus(422);
    $client->patch("/api/v1/services/{$id}", ['targets' => [['host' => 'redis', 'port' => 8080]], 'version' => 2])
        ->assertStatus(422)->assertJsonPath('error.code', 'destination_not_allowed');

    $audit = AuditLog::query()->where('action', 'service.updated')->sole();
    expect($audit->before['targets'])->toHaveCount(2)->and($audit->after['targets'])->toHaveCount(1);
});

it('CFG-01 delete is blocked while routes reference the service (409 resource_in_use)', function () {
    $draft = DemoTenants::gateway('acme');
    $client = as_('acme', 'admin');

    $client->delete('/api/v1/services/'.$draft['services'][0]['id'])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'resource_in_use')
        ->assertJsonPath('error.details.route_ids', [$draft['routes'][0]['id']]);

    GatewayRoute::query()->whereKey($draft['routes'][0]['id'])->delete();
    $client->delete('/api/v1/services/'.$draft['services'][0]['id'])->assertNoContent();
    $client->get('/api/v1/services/'.$draft['services'][0]['id'])->assertNotFound();

    expect(AuditLog::query()->where('action', 'service.deleted')->sole()->after['deleted_at'])->not->toBeNull();
});

it('TEN-05 other tenants\' services and environments are 404 for every verb', function () {
    $globexService = DemoTenants::gateway('globex')['services'][0]['id'];
    $client = as_('acme', 'owner');

    $client->get("/api/v1/services/{$globexService}")->assertNotFound();
    $client->patch("/api/v1/services/{$globexService}", ['name' => 'x', 'version' => 1])->assertNotFound();
    $client->delete("/api/v1/services/{$globexService}")->assertNotFound();
    $client->get(servicesUrl('globex', 'dev'))->assertNotFound();
    $client->post(servicesUrl('globex', 'dev'), serviceBody())->assertNotFound();

    expect(Service::query()->find($globexService)?->name)->toBe('REST API');
});

it('RBAC-02 viewers cannot write services', function () {
    $client = as_('acme', 'viewer');
    $client->post(servicesUrl(), serviceBody())->assertForbidden();
    $rest = DemoTenants::gateway('acme')['services'][0]['id'];
    $client->patch("/api/v1/services/{$rest}", ['name' => 'x', 'version' => 1])->assertForbidden();
    $client->delete("/api/v1/services/{$rest}")->assertForbidden();
});
