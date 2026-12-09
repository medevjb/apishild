<?php

use App\Models\ApiKey;
use App\Models\AuditLog;
use App\Models\Consumer;
use App\Models\GatewayPolicy;
use App\Models\JwtIssuer;
use App\Models\Project;
use App\Models\WebhookSecret;
use Database\Seeders\DemoTenants;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\Gateway\GoldenFixtureV2;
use Tests\Support\Jwks\FakeJwks;
use Tests\Support\Telemetry;
use Tests\Support\Tenants;

/*
| RBAC-01: every /api/v1 route must have an expected status for each actor. A new route
| without an entry fails this test. Each request runs in a savepoint that is rolled
| back, so every actor sees identical starting state.
*/

const RBAC_ACTORS = ['guest', 'owner', 'admin', 'editor', 'viewer'];

/**
 * @return array<string, array{0: callable(): array{string, string, array<string, mixed>|null}, 1: array<string, int>}>
 */
function rbacMatrix(string $emptyProjectId, array $gw = []): array
{
    $org = Tenants::org('acme');
    $project = Tenants::project('acme');
    $env = Tenants::environment('acme', 'staging');
    $viewerMembership = Tenants::membership('acme', 'viewer');
    $mutate = ['owner' => 0, 'admin' => 0, 'editor' => 403, 'viewer' => 403];

    return [
        'POST api/v1/auth/login' => [fn (string $actor) => ['POST', '/api/v1/auth/login', ['email' => $actor === 'guest' ? 'nobody@acme.test' : Tenants::email('acme', $actor), 'password' => 'password']],
            ['guest' => 422, 'owner' => 200, 'admin' => 200, 'editor' => 200, 'viewer' => 200]],
        'POST api/v1/auth/logout' => [fn () => ['POST', '/api/v1/auth/logout', null],
            ['guest' => 401, 'owner' => 204, 'admin' => 204, 'editor' => 204, 'viewer' => 204]],
        'GET|HEAD api/v1/me' => [fn () => ['GET', '/api/v1/me', null], ['guest' => 401] + array_fill_keys(['owner', 'admin', 'editor', 'viewer'], 200)],
        'GET|HEAD api/v1/organizations' => [fn () => ['GET', '/api/v1/organizations', null], ['guest' => 401] + array_fill_keys(['owner', 'admin', 'editor', 'viewer'], 200)],
        'GET|HEAD api/v1/organizations/{organization}' => [fn () => ['GET', "/api/v1/organizations/{$org}", null], ['guest' => 401] + array_fill_keys(['owner', 'admin', 'editor', 'viewer'], 200)],
        'GET|HEAD api/v1/organizations/{organization}/memberships' => [fn () => ['GET', "/api/v1/organizations/{$org}/memberships", null], ['guest' => 401] + array_fill_keys(['owner', 'admin', 'editor', 'viewer'], 200)],
        'PATCH api/v1/memberships/{membership}' => [fn () => ['PATCH', "/api/v1/memberships/{$viewerMembership}", ['role' => 'editor', 'version' => 1]],
            ['guest' => 401, 'owner' => 200, 'admin' => 200, 'editor' => 403, 'viewer' => 403]],
        // The viewer is removing their own membership (leaving), which every member may do.
        'DELETE api/v1/memberships/{membership}' => [fn () => ['DELETE', "/api/v1/memberships/{$viewerMembership}", null],
            ['guest' => 401, 'owner' => 204, 'admin' => 204, 'editor' => 403, 'viewer' => 204]],
        'GET|HEAD api/v1/organizations/{organization}/projects' => [fn () => ['GET', "/api/v1/organizations/{$org}/projects", null], ['guest' => 401] + array_fill_keys(['owner', 'admin', 'editor', 'viewer'], 200)],
        'POST api/v1/organizations/{organization}/projects' => [fn () => ['POST', "/api/v1/organizations/{$org}/projects", ['name' => 'Matrix', 'slug' => 'matrix']],
            ['guest' => 401] + array_replace($mutate, ['owner' => 201, 'admin' => 201])],
        'GET|HEAD api/v1/projects/{project}' => [fn () => ['GET', "/api/v1/projects/{$project}", null], ['guest' => 401] + array_fill_keys(['owner', 'admin', 'editor', 'viewer'], 200)],
        'PATCH api/v1/projects/{project}' => [fn () => ['PATCH', "/api/v1/projects/{$project}", ['name' => 'Renamed', 'version' => 1]],
            ['guest' => 401] + array_replace($mutate, ['owner' => 200, 'admin' => 200])],
        'DELETE api/v1/projects/{project}' => [fn () => ['DELETE', "/api/v1/projects/{$emptyProjectId}", null],
            ['guest' => 401] + array_replace($mutate, ['owner' => 204, 'admin' => 204])],
        'GET|HEAD api/v1/projects/{project}/environments' => [fn () => ['GET', "/api/v1/projects/{$project}/environments", null], ['guest' => 401] + array_fill_keys(['owner', 'admin', 'editor', 'viewer'], 200)],
        'POST api/v1/projects/{project}/environments' => [fn () => ['POST', "/api/v1/projects/{$project}/environments", ['name' => 'QA', 'slug' => 'qa']],
            ['guest' => 401] + array_replace($mutate, ['owner' => 201, 'admin' => 201])],
        'GET|HEAD api/v1/environments/{environment}' => [fn () => ['GET', "/api/v1/environments/{$env}", null], ['guest' => 401] + array_fill_keys(['owner', 'admin', 'editor', 'viewer'], 200)],
        'PATCH api/v1/environments/{environment}' => [fn () => ['PATCH', "/api/v1/environments/{$env}", ['name' => 'Renamed', 'version' => 1]],
            ['guest' => 401] + array_replace($mutate, ['owner' => 200, 'admin' => 200])],
        'DELETE api/v1/environments/{environment}' => [fn () => ['DELETE', "/api/v1/environments/{$env}", null],
            ['guest' => 401] + array_replace($mutate, ['owner' => 204, 'admin' => 204])],
    ] + rbacGatewayMatrix($gw) + rbacSecurityMatrix($gw) + rbacTelemetryMatrix($gw);
}

/**
 * Phase 4 fixtures: one request log in acme dev and one acme audit row.
 *
 * @return array<string, string>
 */
function rbacTelemetryFixtures(): array
{
    $audit = AuditLog::query()->create([
        'organization_id' => Tenants::org('acme'), 'actor_type' => 'system', 'action' => 'project.updated',
        'resource_type' => 'project', 'resource_id' => Tenants::project('acme'), 'occurred_at' => now(),
    ]);

    return ['request_log' => Telemetry::log(), 'audit_log' => $audit->id];
}

/**
 * Phase 4 (API.md §15.7): any member reads logs and metrics; owner and admin read the
 * audit log; owner, admin and editor import OpenAPI documents.
 *
 * @param  array<string, string>  $gw  includes rbacTelemetryFixtures()
 */
function rbacTelemetryMatrix(array $gw): array
{
    if (! isset($gw['request_log'])) {
        return [];
    }

    $read = ['guest' => 401] + array_fill_keys(['owner', 'admin', 'editor', 'viewer'], 200);
    $audit = ['guest' => 401, 'owner' => 200, 'admin' => 200, 'editor' => 403, 'viewer' => 403];
    $importStatus = static fn (int $ok): array => ['guest' => 401, 'owner' => $ok, 'admin' => $ok, 'editor' => $ok, 'viewer' => 403];
    $dev = $gw['dev'];
    $org = Tenants::org('acme');
    $log = $gw['request_log'];
    $row = $gw['audit_log'];
    $import = static fn (string $actor): string => (string) json_encode(['openapi' => '3.1.0', 'info' => ['title' => 'Matrix', 'version' => '1'], 'paths' => ['/matrix-'.$actor => ['get' => ['operationId' => 'matrix-'.$actor]]]]);
    $service = DemoTenants::gateway('acme')['services'][0]['id'];

    return [
        'GET|HEAD api/v1/environments/{environment}/request-logs' => [fn () => ['GET', "/api/v1/environments/{$dev}/request-logs", null], $read],
        'GET|HEAD api/v1/request-logs/{request_log}' => [fn () => ['GET', "/api/v1/request-logs/{$log}", null], $read],
        'GET|HEAD api/v1/environments/{environment}/metrics' => [fn () => ['GET', "/api/v1/environments/{$dev}/metrics", null], $read],
        'GET|HEAD api/v1/organizations/{organization}/audit-logs' => [fn () => ['GET', "/api/v1/organizations/{$org}/audit-logs", null], $audit],
        'GET|HEAD api/v1/audit-logs/{audit_log}' => [fn () => ['GET', "/api/v1/audit-logs/{$row}", null], $audit],
        'POST api/v1/environments/{environment}/openapi-imports/preview' => [fn (string $actor) => ['POST', "/api/v1/environments/{$dev}/openapi-imports/preview", ['document' => $import($actor)]], $importStatus(200)],
        'POST api/v1/environments/{environment}/openapi-imports/apply' => [fn (string $actor) => ['POST', "/api/v1/environments/{$dev}/openapi-imports/apply", [
            'document' => $import($actor), 'document_sha256' => hash('sha256', $import($actor)), 'service_id' => $service, 'routes' => [['key' => 'exact:/matrix-'.$actor]],
        ]], $importStatus(201)],
    ];
}

/**
 * Phase 3 fixtures in acme dev: a consumer with a key, a policy and a url JWT issuer (the
 * fetch is answered by FakeJwks), none of them attached to a route.
 *
 * @return array<string, string>
 */
function rbacSecurityFixtures(): array
{
    $org = Tenants::org('acme');
    $env = Tenants::environment('acme', 'dev');
    $jwks = GoldenFixtureV2::jwks();

    FakeJwks::install()->dns('idp.example.com', ['93.184.215.14'])->respondJson($jwks);

    $consumer = Consumer::query()->create(['organization_id' => $org, 'environment_id' => $env, 'name' => 'Matrix consumer']);
    $key = ApiKey::query()->create([
        'organization_id' => $org, 'environment_id' => $env, 'consumer_id' => $consumer->id, 'name' => 'matrix',
        'env_tag' => substr(str_replace('-', '', $env), -8), 'prefix' => 'MATRIX01', 'digest' => str_repeat('c', 64),
        'created_by_user_id' => Tenants::user('acme', 'owner'),
    ]);
    $policy = GatewayPolicy::query()->create([
        'organization_id' => $org, 'environment_id' => $env, 'type' => 'rate_limit', 'name' => 'Matrix limit',
        'config' => ['key_by' => 'ip', 'requests' => 10, 'window_seconds' => 1],
    ]);
    $issuer = JwtIssuer::query()->create([
        'organization_id' => $org, 'environment_id' => $env, 'name' => 'Matrix IdP', 'issuer' => 'https://idp.example.com/',
        'audiences' => ['matrix'], 'algorithms' => ['RS256'], 'jwks_source' => 'url', 'jwks_url' => 'https://idp.example.com/jwks',
        'jwks' => $jwks, 'jwks_digest' => hash('sha256', json_encode($jwks, JSON_UNESCAPED_SLASHES)), 'jwks_key_count' => 1,
    ]);

    $webhook = GatewayPolicy::query()->create([
        'organization_id' => $org, 'environment_id' => $env, 'type' => 'webhook_signature', 'name' => 'Matrix hooks',
        'config' => ['max_body_bytes' => 1048576, 'provider' => 'github', 'tolerance_seconds' => null],
    ]);
    $secret = WebhookSecret::query()->create([
        'organization_id' => $org, 'environment_id' => $env, 'policy_id' => $webhook->id, 'ciphertext' => str_repeat('m', 32),
        'fingerprint' => 'abcdef01', 'source' => 'provided', 'created_by' => Tenants::user('acme', 'owner'),
    ]);

    return ['consumer' => $consumer->id, 'key' => $key->id, 'policy' => $policy->id, 'issuer' => $issuer->id, 'webhook_policy' => $webhook->id, 'webhook_secret' => $secret->id];
}

/**
 * Phase 3: any member reads; owner, admin and editor manage consumers, keys, policies and
 * issuers (API.md §11).
 *
 * @param  array<string, string>  $gw  includes rbacSecurityFixtures()
 */
function rbacSecurityMatrix(array $gw): array
{
    if (! isset($gw['consumer'])) {
        return [];
    }

    $read = ['guest' => 401] + array_fill_keys(['owner', 'admin', 'editor', 'viewer'], 200);
    $write = static fn (int $ok): array => ['guest' => 401, 'owner' => $ok, 'admin' => $ok, 'editor' => $ok, 'viewer' => 403];
    $dev = $gw['dev'];
    $limit = ['requests' => 5, 'window_seconds' => 1, 'key_by' => 'ip'];

    return [
        'GET|HEAD api/v1/environments/{environment}/consumers' => [fn () => ['GET', "/api/v1/environments/{$dev}/consumers", null], $read],
        'POST api/v1/environments/{environment}/consumers' => [fn () => ['POST', "/api/v1/environments/{$dev}/consumers", ['name' => 'New consumer']], $write(201)],
        'GET|HEAD api/v1/consumers/{consumer}' => [fn () => ['GET', "/api/v1/consumers/{$gw['consumer']}", null], $read],
        'PATCH api/v1/consumers/{consumer}' => [fn () => ['PATCH', "/api/v1/consumers/{$gw['consumer']}", ['name' => 'Renamed', 'version' => 1]], $write(200)],
        'DELETE api/v1/consumers/{consumer}' => [fn () => ['DELETE', "/api/v1/consumers/{$gw['consumer']}", null], $write(204)],
        'GET|HEAD api/v1/consumers/{consumer}/keys' => [fn () => ['GET', "/api/v1/consumers/{$gw['consumer']}/keys", null], $read],
        'POST api/v1/consumers/{consumer}/keys' => [fn () => ['POST', "/api/v1/consumers/{$gw['consumer']}/keys", ['name' => 'new']], $write(201)],
        'GET|HEAD api/v1/keys/{key}' => [fn () => ['GET', "/api/v1/keys/{$gw['key']}", null], $read],
        'POST api/v1/keys/{key}/rotate' => [fn () => ['POST', "/api/v1/keys/{$gw['key']}/rotate", []], $write(201)],
        'POST api/v1/keys/{key}/revoke' => [fn () => ['POST', "/api/v1/keys/{$gw['key']}/revoke", null], $write(200)],
        'GET|HEAD api/v1/environments/{environment}/policies' => [fn () => ['GET', "/api/v1/environments/{$dev}/policies", null], $read],
        'POST api/v1/environments/{environment}/policies' => [fn () => ['POST', "/api/v1/environments/{$dev}/policies", ['name' => 'New limit', 'type' => 'rate_limit', 'config' => $limit]], $write(201)],
        'GET|HEAD api/v1/policies/{policy}' => [fn () => ['GET', "/api/v1/policies/{$gw['policy']}", null], $read],
        'PATCH api/v1/policies/{policy}' => [fn () => ['PATCH', "/api/v1/policies/{$gw['policy']}", ['config' => $limit, 'version' => 1]], $write(200)],
        'DELETE api/v1/policies/{policy}' => [fn () => ['DELETE', "/api/v1/policies/{$gw['policy']}", null], $write(204)],
        // Phase 6: secret metadata for every member; create/revoke like issuing API keys (API.md §16.3).
        'GET|HEAD api/v1/policies/{policy}/webhook-secrets' => [fn () => ['GET', "/api/v1/policies/{$gw['webhook_policy']}/webhook-secrets", null], $read],
        'POST api/v1/policies/{policy}/webhook-secrets' => [fn () => ['POST', "/api/v1/policies/{$gw['webhook_policy']}/webhook-secrets", ['generate' => true]], $write(201)],
        'POST api/v1/webhook-secrets/{secret}/revoke' => [fn () => ['POST', "/api/v1/webhook-secrets/{$gw['webhook_secret']}/revoke", null], $write(200)],
        'GET|HEAD api/v1/environments/{environment}/jwt-issuers' => [fn () => ['GET', "/api/v1/environments/{$dev}/jwt-issuers", null], $read],
        'POST api/v1/environments/{environment}/jwt-issuers' => [fn () => ['POST', "/api/v1/environments/{$dev}/jwt-issuers", [
            'name' => 'New IdP', 'issuer' => 'https://new.example.com/', 'audiences' => ['x'], 'algorithms' => ['RS256'],
            'jwks_source' => 'inline', 'jwks' => GoldenFixtureV2::jwks(),
        ]], $write(201)],
        'GET|HEAD api/v1/jwt-issuers/{issuer}' => [fn () => ['GET', "/api/v1/jwt-issuers/{$gw['issuer']}", null], $read],
        'PATCH api/v1/jwt-issuers/{issuer}' => [fn () => ['PATCH', "/api/v1/jwt-issuers/{$gw['issuer']}", ['clock_skew_seconds' => 30, 'version' => 1]], $write(200)],
        'DELETE api/v1/jwt-issuers/{issuer}' => [fn () => ['DELETE', "/api/v1/jwt-issuers/{$gw['issuer']}", null], $write(204)],
        'POST api/v1/jwt-issuers/{issuer}/refresh-keys' => [fn () => ['POST', "/api/v1/jwt-issuers/{$gw['issuer']}/refresh-keys", null], $write(200)],
    ];
}

/**
 * Phase 2: any member reads and validates; owner, admin and editor write and publish.
 *
 * @param  array<string, string>  $gw  fixture IDs from rbacGatewayFixtures()
 */
function rbacGatewayMatrix(array $gw): array
{
    if ($gw === []) {
        return [];
    }

    $read = ['guest' => 401] + array_fill_keys(['owner', 'admin', 'editor', 'viewer'], 200);
    $write = static fn (int $ok): array => ['guest' => 401, 'owner' => $ok, 'admin' => $ok, 'editor' => $ok, 'viewer' => 403];
    $dev = $gw['dev'];
    $staging = $gw['staging'];
    $key = static fn (string $actor): array => ['Idempotency-Key' => 'rbac-'.$actor];

    return [
        'GET|HEAD api/v1/environments/{environment}/services' => [fn () => ['GET', "/api/v1/environments/{$staging}/services", null], $read],
        'POST api/v1/environments/{environment}/services' => [fn () => ['POST', "/api/v1/environments/{$staging}/services", ['name' => 'Matrix', 'targets' => [['host' => 'upstream-graphql', 'port' => 8080]]]], $write(201)],
        'GET|HEAD api/v1/services/{service}' => [fn () => ['GET', "/api/v1/services/{$gw['service']}", null], $read],
        'PATCH api/v1/services/{service}' => [fn () => ['PATCH', "/api/v1/services/{$gw['service']}", ['name' => 'Renamed', 'version' => 1]], $write(200)],
        'DELETE api/v1/services/{service}' => [fn () => ['DELETE', "/api/v1/services/{$gw['spare_service']}", null], $write(204)],
        'GET|HEAD api/v1/environments/{environment}/routes' => [fn () => ['GET', "/api/v1/environments/{$dev}/routes", null], $read],
        'POST api/v1/environments/{environment}/routes' => [fn () => ['POST', "/api/v1/environments/{$dev}/routes", ['name' => 'Matrix', 'service_id' => $gw['service'], 'methods' => ['GET'], 'path_match' => 'exact', 'path' => '/matrix']], $write(201)],
        'GET|HEAD api/v1/routes/{route}' => [fn () => ['GET', "/api/v1/routes/{$gw['route']}", null], $read],
        'PATCH api/v1/routes/{route}' => [fn () => ['PATCH', "/api/v1/routes/{$gw['route']}", ['priority' => 9, 'version' => 1]], $write(200)],
        'DELETE api/v1/routes/{route}' => [fn () => ['DELETE', "/api/v1/routes/{$gw['route']}", null], $write(204)],
        'GET|HEAD api/v1/environments/{environment}/configurations' => [fn () => ['GET', "/api/v1/environments/{$dev}/configurations", null], $read],
        'POST api/v1/environments/{environment}/configurations/validate' => [fn () => ['POST', "/api/v1/environments/{$dev}/configurations/validate", []], $read],
        'POST api/v1/environments/{environment}/configurations/publish' => [fn (string $actor) => ['POST', "/api/v1/environments/{$staging}/configurations/publish", [], $key($actor)], $write(202)],
        'POST api/v1/environments/{environment}/configurations/rollback' => [fn (string $actor) => ['POST', "/api/v1/environments/{$dev}/configurations/rollback", ['configuration_version_id' => $gw['v1']], $key($actor)], $write(202)],
        'GET|HEAD api/v1/configurations/{configuration}' => [fn () => ['GET', "/api/v1/configurations/{$gw['v1']}", null], $read],
        'GET|HEAD api/v1/configurations/{configuration}/diff' => [fn () => ['GET', "/api/v1/configurations/{$gw['v2']}/diff", null], $read],
        'GET|HEAD api/v1/environments/{environment}/deployments' => [fn () => ['GET', "/api/v1/environments/{$dev}/deployments", null], $read],
        'GET|HEAD api/v1/deployments/{deployment}' => [fn () => ['GET', "/api/v1/deployments/{$gw['deployment']}", null], $read],
        'GET|HEAD api/v1/environments/{environment}/gateway-nodes' => [fn () => ['GET', "/api/v1/environments/{$dev}/gateway-nodes", null], $read],
    ];
}

it('RBAC-01 every /api/v1 route returns the expected status for every role', function () {
    tenants();
    $empty = Project::query()->create(['organization_id' => Tenants::org('acme'), 'name' => 'Empty', 'slug' => 'empty']);
    $matrix = rbacMatrix($empty->id, gatewayFixtures() + rbacSecurityFixtures() + rbacTelemetryFixtures());

    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route) => str_starts_with($route->uri(), 'api/v1/'))
        ->map(fn (RoutingRoute $route) => implode('|', $route->methods()).' '.$route->uri())
        ->values()
        ->all();

    expect($routes)->not->toBeEmpty();
    foreach ($routes as $route) {
        expect(array_key_exists($route, $matrix))->toBeTrue("Route [{$route}] has no RBAC-01 matrix entry.");
    }

    $clients = [];
    foreach (RBAC_ACTORS as $actor) {
        $client = api();
        $actor === 'guest' ? $client->csrf() : $client->login(Tenants::email('acme', $actor))->assertOk();
        $clients[$actor] = $client;
    }

    $failures = [];
    foreach ($routes as $route) {
        [$build, $expected] = $matrix[$route];

        foreach (RBAC_ACTORS as $actor) {
            // A throwaway copy of the actor's browser: cookie changes (login/logout) are
            // discarded together with the rolled-back savepoint.
            $client = api();
            foreach ($clients[$actor]->cookies() as $name => $value) {
                $client->setCookie($name, $value);
            }
            $built = $build($actor);
            [$method, $url, $body] = $built;
            $headers = $built[3] ?? [];

            DB::beginTransaction();
            try {
                $status = $client->request($method, $url, $body, $headers)->getStatusCode();
            } finally {
                DB::rollBack();
            }

            if ($status !== $expected[$actor]) {
                $failures[] = "{$route} as {$actor}: expected {$expected[$actor]}, got {$status}";
            }
        }
    }

    expect($failures)->toBe([]);
});
