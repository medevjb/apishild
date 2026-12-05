<?php

use App\Models\Environment;
use Tests\Support\Tenants;

beforeEach(fn () => tenants());

function acmeEnvironments(): string
{
    return '/api/v1/projects/'.Tenants::project('acme').'/environments';
}

it('lists the seeded dev and staging environments sorted by name', function () {
    $response = as_('acme', 'viewer')->get(acmeEnvironments())->assertOk();

    expect(array_column($response->json('data'), 'slug'))->toBe(['dev', 'staging'])
        ->and($response->json('data.0.project_id'))->toBe(Tenants::project('acme'));
});

it('ENV-02 creates dev and staging environments in a new project; duplicate slug is 422', function () {
    $client = as_('acme', 'owner');
    $project = $client->post('/api/v1/organizations/'.Tenants::org('acme').'/projects', ['name' => 'New', 'slug' => 'new'])->json('data.id');
    $url = '/api/v1/projects/'.$project.'/environments';

    $dev = $client->post($url, ['name' => 'Development', 'slug' => 'dev'])->assertCreated();
    $dev->assertHeader('Location', '/api/v1/environments/'.$dev->json('data.id'))
        ->assertJsonPath('data.organization_id', Tenants::org('acme'))
        ->assertJsonPath('data.project_id', $project);

    $client->post($url, ['name' => 'Staging', 'slug' => 'staging'])->assertCreated();
    $client->post($url, ['name' => 'Dev again', 'slug' => 'dev'])
        ->assertStatus(422)
        ->assertJsonPath('error.fields.slug.0', 'The slug has already been taken.');
});

it('allows the same environment slug in different projects', function () {
    $client = as_('acme', 'owner');
    $project = $client->post('/api/v1/organizations/'.Tenants::org('acme').'/projects', ['name' => 'Other', 'slug' => 'other'])->json('data.id');

    $client->post('/api/v1/projects/'.$project.'/environments', ['name' => 'Dev', 'slug' => 'dev'])->assertCreated();
});

it('TEN-06 derives organization_id and project_id from the path, never the body', function () {
    $response = as_('acme', 'owner')->post(acmeEnvironments(), [
        'name' => 'QA',
        'slug' => 'qa',
        'organization_id' => Tenants::org('globex'),
        'project_id' => Tenants::project('globex'),
    ])->assertCreated();

    expect($response->json('data.organization_id'))->toBe(Tenants::org('acme'))
        ->and($response->json('data.project_id'))->toBe(Tenants::project('acme'));
});

it('shows, updates (with version) and deletes an environment', function () {
    $client = as_('acme', 'admin');
    $url = '/api/v1/environments/'.Tenants::environment('acme', 'staging');

    $client->get($url)->assertOk()->assertJsonPath('data.slug', 'staging');

    $client->patch($url, ['description' => 'Pre-production', 'version' => 1])
        ->assertOk()
        ->assertJsonPath('data.description', 'Pre-production')
        ->assertJsonPath('data.version', 2);

    $client->patch($url, ['name' => 'Stale', 'version' => 1])
        ->assertStatus(409)
        ->assertJsonPath('error.details.current_version', 2);

    $client->delete($url)->assertNoContent();
    $client->get($url)->assertNotFound();
    expect(Environment::withTrashed()->findOrFail(Tenants::environment('acme', 'staging'))->trashed())->toBeTrue();
});

it('cannot create an environment in a soft-deleted project', function () {
    $client = as_('acme', 'owner');
    $project = $client->post('/api/v1/organizations/'.Tenants::org('acme').'/projects', ['name' => 'Gone', 'slug' => 'gone'])->json('data.id');
    $client->delete('/api/v1/projects/'.$project)->assertNoContent();

    $client->post('/api/v1/projects/'.$project.'/environments', ['name' => 'Dev', 'slug' => 'dev'])->assertNotFound();
});
