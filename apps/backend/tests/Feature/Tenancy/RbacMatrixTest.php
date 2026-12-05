<?php

use App\Models\Project;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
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
function rbacMatrix(string $emptyProjectId): array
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
    ];
}

it('RBAC-01 every /api/v1 route returns the expected status for every role', function () {
    tenants();
    $empty = Project::query()->create(['organization_id' => Tenants::org('acme'), 'name' => 'Empty', 'slug' => 'empty']);
    $matrix = rbacMatrix($empty->id);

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
            [$method, $url, $body] = $build($actor);

            DB::beginTransaction();
            try {
                $status = $client->request($method, $url, $body)->getStatusCode();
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
