<?php

use App\Models\Environment;
use App\Models\Project;
use Tests\Support\Tenants;

beforeEach(fn () => tenants());

function acmeProjects(): string
{
    return '/api/v1/organizations/'.Tenants::org('acme').'/projects';
}

it('lists projects in an organization', function () {
    $response = as_('acme', 'viewer')->get(acmeProjects())->assertOk();

    expect($response->json('data'))->toHaveCount(1)
        ->and($response->json('data.0.slug'))->toBe('storefront')
        ->and($response->json('data.0.organization_id'))->toBe(Tenants::org('acme'));
});

it('creates a project with 201, Location and version 1', function () {
    $response = as_('acme', 'admin')->post(acmeProjects(), [
        'name' => 'Billing API',
        'slug' => 'billing',
        'description' => 'Invoices',
    ])->assertCreated();

    $id = $response->json('data.id');
    $response->assertHeader('Location', '/api/v1/projects/'.$id)
        ->assertJsonPath('data.version', 1)
        ->assertJsonPath('data.description', 'Invoices');

    expect($id)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-7/')
        ->and($response->json('data.created_at'))->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/');
});

it('TEN-06 ignores organization_id and other read-only fields in the create body', function () {
    $response = as_('acme', 'owner')->post(acmeProjects(), [
        'name' => 'Sneaky',
        'slug' => 'sneaky',
        'organization_id' => Tenants::org('globex'),
        'id' => '01939440-a000-7fff-8000-000000000999',
        'version' => 50,
    ])->assertCreated();

    expect($response->json('data.organization_id'))->toBe(Tenants::org('acme'))
        ->and($response->json('data.id'))->not->toBe('01939440-a000-7fff-8000-000000000999')
        ->and($response->json('data.version'))->toBe(1);
});

it('rejects a duplicate slug within the organization with 422 but allows it in another organization', function () {
    as_('acme', 'owner')->post(acmeProjects(), ['name' => 'Dup', 'slug' => 'storefront'])
        ->assertStatus(422)
        ->assertJsonPath('error.fields.slug.0', 'The slug has already been taken.');

    as_('globex', 'owner')->post('/api/v1/organizations/'.Tenants::org('globex').'/projects', ['name' => 'Dup', 'slug' => 'storefront'])
        ->assertCreated();
});

it('validates slug format, name and description lengths', function (array $body, string $field) {
    as_('acme', 'owner')->post(acmeProjects(), $body + ['name' => 'ok', 'slug' => 'ok'])
        ->assertStatus(422)
        ->assertJsonStructure(['error' => ['fields' => [$field]]]);
})->with([
    'uppercase slug' => [['slug' => 'Bad'], 'slug'],
    'leading dash' => [['slug' => '-bad'], 'slug'],
    'trailing dash' => [['slug' => 'bad-'], 'slug'],
    'slug too long' => [['slug' => str_repeat('a', 41)], 'slug'],
    'blank name' => [['name' => '   '], 'name'],
    'name too long' => [['name' => str_repeat('n', 121)], 'name'],
    'description too long' => [['description' => str_repeat('d', 1001)], 'description'],
]);

it('allows reusing the slug of a soft-deleted project', function () {
    $client = as_('acme', 'owner');
    $id = $client->post(acmeProjects(), ['name' => 'Temp', 'slug' => 'temp'])->json('data.id');
    $client->delete('/api/v1/projects/'.$id)->assertNoContent();

    $client->post(acmeProjects(), ['name' => 'Temp again', 'slug' => 'temp'])->assertCreated();
});

it('shows a project', function () {
    as_('acme', 'viewer')->get('/api/v1/projects/'.Tenants::project('acme'))
        ->assertOk()
        ->assertJsonPath('data.name', 'Storefront API');
});

it('updates a project, increments the version and keeps the slug immutable', function () {
    $response = as_('acme', 'admin')->patch('/api/v1/projects/'.Tenants::project('acme'), [
        'name' => 'Storefront v2',
        'description' => null,
        'slug' => 'renamed',
        'version' => 1,
    ])->assertOk();

    $response->assertJsonPath('data.name', 'Storefront v2')
        ->assertJsonPath('data.description', null)
        ->assertJsonPath('data.slug', 'storefront')
        ->assertJsonPath('data.version', 2);
});

it('requires version and at least one updatable field on PATCH', function () {
    $client = as_('acme', 'owner');
    $url = '/api/v1/projects/'.Tenants::project('acme');

    $client->patch($url, ['name' => 'x'])->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['version']]]);
    $client->patch($url, ['version' => 1])->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['name']]]);
    $client->patch($url, ['version' => 1, 'slug' => 'only-slug'])->assertStatus(422);
    $client->patch($url, ['version' => 1, 'name' => null])->assertStatus(422);
});

it('returns 409 stale_version for an outdated version and leaves the row unchanged', function () {
    $client = as_('acme', 'owner');
    $url = '/api/v1/projects/'.Tenants::project('acme');

    $client->patch($url, ['name' => 'First', 'version' => 1])->assertOk();
    $client->patch($url, ['name' => 'Second', 'version' => 1])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'stale_version')
        ->assertJsonPath('error.details.current_version', 2);

    expect(Project::query()->findOrFail(Tenants::project('acme'))->name)->toBe('First');
});

it('refuses to delete a project that still has environments (409 resource_not_empty)', function () {
    as_('acme', 'owner')->delete('/api/v1/projects/'.Tenants::project('acme'))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'resource_not_empty');

    expect(Project::query()->find(Tenants::project('acme')))->not->toBeNull();
});

it('soft-deletes an empty project; it is then 404 and absent from lists', function () {
    $client = as_('acme', 'owner');
    Environment::query()->where('project_id', Tenants::project('acme'))->delete();

    $client->delete('/api/v1/projects/'.Tenants::project('acme'))->assertNoContent();

    $client->get('/api/v1/projects/'.Tenants::project('acme'))->assertNotFound();
    expect($client->get(acmeProjects())->json('data'))->toBe([])
        ->and(Project::withTrashed()->findOrFail(Tenants::project('acme'))->deleted_at)->not->toBeNull();
});
