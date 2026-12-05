<?php

use App\Models\Environment;
use App\Models\Membership;
use App\Models\Project;
use Illuminate\Support\Facades\DB;
use Tests\Support\Tenants;

beforeEach(fn () => tenants());

dataset('globex resources (read)', [
    'organization' => fn () => '/api/v1/organizations/'.Tenants::org('globex'),
    'organization memberships' => fn () => '/api/v1/organizations/'.Tenants::org('globex').'/memberships',
    'organization projects' => fn () => '/api/v1/organizations/'.Tenants::org('globex').'/projects',
    'project' => fn () => '/api/v1/projects/'.Tenants::project('globex'),
    'project environments' => fn () => '/api/v1/projects/'.Tenants::project('globex').'/environments',
    'environment' => fn () => '/api/v1/environments/'.Tenants::environment('globex'),
]);

it('TEN-01 a tenant A user gets 404 for every tenant B resource type', function (string $url) {
    foreach (['owner', 'viewer'] as $role) {
        as_('acme', $role)->get($url)->assertNotFound()->assertJsonPath('error.code', 'not_found');
    }
})->with('globex resources (read)');

it('TEN-02 list endpoints never include another tenant\'s rows', function () {
    $client = as_('acme', 'owner');

    $orgs = array_column($client->get('/api/v1/organizations')->json('data'), 'id');
    $projects = array_column($client->get('/api/v1/organizations/'.Tenants::org('acme').'/projects')->json('data'), 'organization_id');
    $environments = array_column($client->get('/api/v1/projects/'.Tenants::project('acme').'/environments')->json('data'), 'organization_id');
    $members = array_column($client->get('/api/v1/organizations/'.Tenants::org('acme').'/memberships')->json('data'), 'organization_id');

    expect($orgs)->toBe([Tenants::org('acme')])
        ->and(array_unique($projects))->toBe([Tenants::org('acme')])
        ->and(array_unique($environments))->toBe([Tenants::org('acme')])
        ->and(array_unique($members))->toBe([Tenants::org('acme')]);
});

it('TEN-04 cross-tenant PATCH and DELETE return 404 and leave the row untouched', function () {
    $client = as_('acme', 'owner');
    $snapshot = fn () => [
        DB::table('projects')->where('id', Tenants::project('globex'))->first(),
        DB::table('environments')->where('id', Tenants::environment('globex'))->first(),
        DB::table('memberships')->where('id', Tenants::membership('globex', 'viewer'))->first(),
    ];
    $before = $snapshot();

    $client->patch('/api/v1/projects/'.Tenants::project('globex'), ['name' => 'pwned', 'version' => 1])->assertNotFound();
    $client->delete('/api/v1/projects/'.Tenants::project('globex'))->assertNotFound();
    $client->patch('/api/v1/environments/'.Tenants::environment('globex'), ['name' => 'pwned', 'version' => 1])->assertNotFound();
    $client->delete('/api/v1/environments/'.Tenants::environment('globex'))->assertNotFound();
    $client->patch('/api/v1/memberships/'.Tenants::membership('globex', 'viewer'), ['role' => 'owner', 'version' => 1])->assertNotFound();
    $client->delete('/api/v1/memberships/'.Tenants::membership('globex', 'viewer'))->assertNotFound();
    $client->post('/api/v1/organizations/'.Tenants::org('globex').'/projects', ['name' => 'x', 'slug' => 'x'])->assertNotFound();
    $client->post('/api/v1/projects/'.Tenants::project('globex').'/environments', ['name' => 'x', 'slug' => 'x'])->assertNotFound();

    expect($snapshot())->toEqual($before)
        ->and(Project::query()->where('organization_id', Tenants::org('globex'))->count())->toBe(1)
        ->and(Environment::query()->where('organization_id', Tenants::org('globex'))->count())->toBe(2);
});

it('TEN-05 tenant filters in the query string are ignored', function () {
    $client = as_('acme', 'owner');

    $projects = $client->get('/api/v1/organizations/'.Tenants::org('acme').'/projects', ['organization_id' => Tenants::org('globex')])->assertOk();
    $environments = $client->get('/api/v1/projects/'.Tenants::project('acme').'/environments', [
        'project_id' => Tenants::project('globex'),
        'environment_id' => Tenants::environment('globex'),
    ])->assertOk();

    expect(array_column($projects->json('data'), 'id'))->toBe([Tenants::project('acme')])
        ->and(array_unique(array_column($environments->json('data'), 'project_id')))->toBe([Tenants::project('acme')]);
});

it('TEN-07 404 for a nonexistent id and a cross-tenant id are indistinguishable', function (string $template, string $tenantKind) {
    $client = as_('acme', 'owner');
    $foreign = match ($tenantKind) {
        'organization' => Tenants::org('globex'),
        'project' => Tenants::project('globex'),
        'environment' => Tenants::environment('globex'),
        'membership' => Tenants::membership('globex', 'viewer'),
    };
    $missing = '01939440-a000-7fff-8000-00000000dead';

    $method = str_starts_with($template, 'PATCH') ? 'PATCH' : (str_starts_with($template, 'DELETE') ? 'DELETE' : 'GET');
    $path = trim(substr($template, strlen($method)));
    $body = $method === 'PATCH' ? ['name' => 'x', 'role' => 'viewer', 'version' => 1] : null;

    $a = $client->request($method, str_replace('{id}', $foreign, $path), $body, ['X-Request-Id' => 'ten07-request-id']);
    $b = $client->request($method, str_replace('{id}', $missing, $path), $body, ['X-Request-Id' => 'ten07-request-id']);

    $headerNames = fn ($r) => collect($r->headers->all())->keys()->reject(fn ($k) => in_array($k, ['date', 'set-cookie'], true))->sort()->values()->all();

    expect($a->getStatusCode())->toBe(404)
        ->and($b->getStatusCode())->toBe(404)
        ->and($a->getContent())->toBe($b->getContent())
        ->and($headerNames($a))->toBe($headerNames($b));
})->with([
    ['GET /api/v1/organizations/{id}', 'organization'],
    ['GET /api/v1/projects/{id}', 'project'],
    ['PATCH /api/v1/projects/{id}', 'project'],
    ['DELETE /api/v1/environments/{id}', 'environment'],
    ['PATCH /api/v1/memberships/{id}', 'membership'],
]);

it('TEN-01 a membership in tenant B is never visible through tenant A listings', function () {
    $ids = array_column(as_('acme', 'owner')->get('/api/v1/organizations/'.Tenants::org('acme').'/memberships', ['limit' => 100])->json('data'), 'id');

    expect($ids)->not->toContain(Tenants::membership('globex', 'owner'))
        ->and(Membership::query()->whereIn('id', $ids)->pluck('organization_id')->unique()->all())->toBe([Tenants::org('acme')]);
});
