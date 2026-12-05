<?php

use App\Models\Membership;
use Tests\Support\Tenants;

beforeEach(fn () => tenants());

it('lists only the organizations the user belongs to, with the caller role', function () {
    $response = as_('acme', 'editor')->get('/api/v1/organizations')->assertOk();

    expect($response->json('data'))->toHaveCount(1)
        ->and($response->json('data.0.id'))->toBe(Tenants::org('acme'))
        ->and($response->json('data.0.current_user_role'))->toBe('editor')
        ->and($response->json('data.0.version'))->toBe(1)
        ->and($response->json('meta'))->toBe(['limit' => 25, 'next_cursor' => null, 'prev_cursor' => null]);
});

it('shows an organization the user belongs to', function () {
    as_('globex', 'viewer')->get('/api/v1/organizations/'.Tenants::org('globex'))
        ->assertOk()
        ->assertJsonPath('data.slug', 'globex')
        ->assertJsonPath('data.current_user_role', 'viewer');
});

it('lists every organization of a multi-tenant user, sorted and searchable', function () {
    Membership::query()->create([
        'organization_id' => Tenants::org('globex'),
        'user_id' => Tenants::user('acme', 'viewer'),
        'role' => 'admin',
    ]);
    $client = as_('acme', 'viewer');

    $byName = $client->get('/api/v1/organizations')->assertOk();
    expect(array_column($byName->json('data'), 'slug'))->toBe(['acme', 'globex'])
        ->and(array_column($byName->json('data'), 'current_user_role'))->toBe(['viewer', 'admin']);

    $desc = $client->get('/api/v1/organizations', ['sort' => '-name'])->assertOk();
    expect(array_column($desc->json('data'), 'slug'))->toBe(['globex', 'acme']);

    $search = $client->get('/api/v1/organizations', ['q' => 'GLOB'])->assertOk();
    expect(array_column($search->json('data'), 'slug'))->toBe(['globex']);
});

it('rejects a malformed organization id as 404', function () {
    as_('acme', 'owner')->get('/api/v1/organizations/not-a-uuid')
        ->assertNotFound()
        ->assertJsonPath('error.code', 'not_found');
});
