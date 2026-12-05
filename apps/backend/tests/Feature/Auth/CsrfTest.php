<?php

use App\Models\Project;
use Tests\Support\Tenants;

beforeEach(fn () => tenants());

it('AUTH-07 rejects a mutating request without X-XSRF-TOKEN with 419 and changes nothing', function () {
    $client = as_('acme', 'owner');
    $client->sendXsrf = false;
    $count = Project::query()->count();

    $client->post('/api/v1/organizations/'.Tenants::org('acme').'/projects', ['name' => 'Nope', 'slug' => 'nope'])
        ->assertStatus(419)
        ->assertJsonPath('error.code', 'csrf_token_mismatch');

    expect(Project::query()->count())->toBe($count);
});

it('AUTH-07 rejects a mutating request with a wrong X-XSRF-TOKEN with 419 and changes nothing', function () {
    $client = as_('acme', 'owner');
    $client->sendXsrf = false;
    $count = Project::query()->count();

    $client->post(
        '/api/v1/organizations/'.Tenants::org('acme').'/projects',
        ['name' => 'Nope', 'slug' => 'nope'],
        ['X-XSRF-TOKEN' => 'forged-token'],
    )->assertStatus(419)->assertJsonPath('error.code', 'csrf_token_mismatch');

    expect(Project::query()->count())->toBe($count);
});

it('AUTH-07 rejects login without a CSRF token', function () {
    $client = api();
    $client->csrf();
    $client->sendXsrf = false;

    $client->post('/api/v1/auth/login', ['email' => 'owner@acme.test', 'password' => 'password'])->assertStatus(419);
});

it('AUTH-07 accepts the token from the XSRF-TOKEN cookie', function () {
    $client = as_('acme', 'owner');

    $client->post('/api/v1/organizations/'.Tenants::org('acme').'/projects', ['name' => 'Yes', 'slug' => 'yes'])
        ->assertCreated();
});

it('csrf-cookie returns 204 and sets XSRF-TOKEN and the session cookie', function () {
    $client = api();
    $client->csrf()->assertNoContent()->assertHeader('X-Request-Id');

    expect($client->cookie('XSRF-TOKEN'))->not->toBeNull()
        ->and($client->cookie('apishield_session'))->not->toBeNull();
});
