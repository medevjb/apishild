<?php

use App\Domain\Tenancy\Role;
use App\Models\Membership;
use Tests\Support\Tenants;

beforeEach(fn () => tenants());

function membershipUrl(string $tenant, string $role): string
{
    return '/api/v1/memberships/'.Tenants::membership($tenant, $role);
}

function roleOf(string $tenant, string $role): Role
{
    return Membership::query()->findOrFail(Tenants::membership($tenant, $role))->role;
}

it('lists members with their user summary; any member may list', function () {
    $response = as_('acme', 'viewer')->get('/api/v1/organizations/'.Tenants::org('acme').'/memberships')->assertOk();

    expect($response->json('data'))->toHaveCount(4)
        ->and($response->json('data.0.user'))->toHaveKeys(['id', 'name', 'email'])
        ->and($response->json('data.0.user'))->not->toHaveKey('password');
});

it('filters members by role and searches name/email', function () {
    $client = as_('acme', 'viewer');
    $url = '/api/v1/organizations/'.Tenants::org('acme').'/memberships';

    $admins = $client->get($url, ['role' => 'admin'])->assertOk();
    expect(array_column(array_column($admins->json('data'), 'user'), 'email'))->toBe(['admin@acme.test']);

    $search = $client->get($url, ['q' => 'EDITOR@'])->assertOk();
    expect(array_column(array_column($search->json('data'), 'user'), 'email'))->toBe(['editor@acme.test']);

    $byRole = $client->get($url, ['sort' => 'role'])->assertOk();
    expect(array_column($byRole->json('data'), 'role'))->toBe(['owner', 'admin', 'editor', 'viewer']);

    $client->get($url, ['role' => 'superuser'])->assertStatus(422);
});

it('owner changes a role; version increments', function () {
    as_('acme', 'owner')->patch(membershipUrl('acme', 'viewer'), ['role' => 'editor', 'version' => 1])
        ->assertOk()
        ->assertJsonPath('data.role', 'editor')
        ->assertJsonPath('data.version', 2)
        ->assertJsonPath('data.user.email', 'viewer@acme.test');
});

it('owner grants and revokes owner', function () {
    $client = as_('acme', 'owner');

    $client->patch(membershipUrl('acme', 'admin'), ['role' => 'owner', 'version' => 1])->assertOk();
    $client->patch(membershipUrl('acme', 'admin'), ['role' => 'admin', 'version' => 2])->assertOk();

    expect(roleOf('acme', 'admin'))->toBe(Role::Admin);
});

it('admin changes roles among admin/editor/viewer for non-owners', function () {
    $client = as_('acme', 'admin');

    $client->patch(membershipUrl('acme', 'viewer'), ['role' => 'admin', 'version' => 1])->assertOk();
    $client->patch(membershipUrl('acme', 'editor'), ['role' => 'viewer', 'version' => 1])->assertOk();
});

it('RBAC-02 admin cannot grant owner, change an owner, or remove an owner', function () {
    $client = as_('acme', 'admin');

    $client->patch(membershipUrl('acme', 'viewer'), ['role' => 'owner', 'version' => 1])->assertForbidden()->assertJsonPath('error.code', 'forbidden');
    $client->patch(membershipUrl('acme', 'admin'), ['role' => 'owner', 'version' => 1])->assertForbidden();
    $client->patch(membershipUrl('acme', 'owner'), ['role' => 'viewer', 'version' => 1])->assertForbidden();
    $client->delete(membershipUrl('acme', 'owner'))->assertForbidden();

    expect(roleOf('acme', 'viewer'))->toBe(Role::Viewer)
        ->and(roleOf('acme', 'admin'))->toBe(Role::Admin)
        ->and(roleOf('acme', 'owner'))->toBe(Role::Owner);
});

it('RBAC-03 editor and viewer cannot manage members', function (string $actor) {
    $client = as_('acme', $actor);
    $target = $actor === 'editor' ? 'viewer' : 'editor';

    $client->patch(membershipUrl('acme', $target), ['role' => 'admin', 'version' => 1])->assertForbidden();
    $client->delete(membershipUrl('acme', $target))->assertForbidden();

    expect(Membership::query()->where('organization_id', Tenants::org('acme'))->count())->toBe(4);
})->with(['editor', 'viewer']);

it('RBAC-07 a non-manager cannot change their own role', function (string $actor) {
    as_('acme', $actor)->patch(membershipUrl('acme', $actor), ['role' => 'owner', 'version' => 1])->assertForbidden();

    expect(roleOf('acme', $actor)->value)->toBe($actor);
})->with(['editor', 'viewer']);

it('RBAC-04 the last owner can be neither demoted, removed, nor leave', function () {
    $owner = as_('acme', 'owner');

    $owner->patch(membershipUrl('acme', 'owner'), ['role' => 'admin', 'version' => 1])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'last_owner');
    $owner->delete(membershipUrl('acme', 'owner'))
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'last_owner');

    expect(roleOf('acme', 'owner'))->toBe(Role::Owner);
});

it('RBAC-04 with two owners one may be demoted, then the remaining one is protected', function () {
    $owner = as_('acme', 'owner');
    $owner->patch(membershipUrl('acme', 'admin'), ['role' => 'owner', 'version' => 1])->assertOk();

    $owner->patch(membershipUrl('acme', 'owner'), ['role' => 'admin', 'version' => 1])->assertOk();

    $second = as_('acme', 'admin');
    $second->delete(membershipUrl('acme', 'admin'))->assertStatus(409)->assertJsonPath('error.code', 'last_owner');
});

it('RBAC-06 a role change takes effect on the user\'s next request', function () {
    $admin = as_('acme', 'admin');
    $admin->post('/api/v1/organizations/'.Tenants::org('acme').'/projects', ['name' => 'A', 'slug' => 'a'])->assertCreated();

    as_('acme', 'owner')->patch(membershipUrl('acme', 'admin'), ['role' => 'viewer', 'version' => 1])->assertOk();

    $admin->post('/api/v1/organizations/'.Tenants::org('acme').'/projects', ['name' => 'B', 'slug' => 'b'])->assertForbidden();
    expect($admin->get('/api/v1/organizations/'.Tenants::org('acme'))->json('data.current_user_role'))->toBe('viewer');
});

it('any member may leave; afterwards the organization is 404 to them', function (string $role) {
    $client = as_('acme', $role);

    $client->delete(membershipUrl('acme', $role))->assertNoContent();

    $client->get('/api/v1/organizations/'.Tenants::org('acme'))->assertNotFound();
    expect(Membership::query()->find(Tenants::membership('acme', $role)))->toBeNull();
})->with(['admin', 'editor', 'viewer']);

it('owners and admins remove non-owner members', function () {
    as_('acme', 'admin')->delete(membershipUrl('acme', 'viewer'))->assertNoContent();
    as_('acme', 'owner')->delete(membershipUrl('acme', 'editor'))->assertNoContent();

    expect(Membership::query()->where('organization_id', Tenants::org('acme'))->count())->toBe(2);
});

it('membership PATCH validates role and version and detects stale versions', function () {
    $client = as_('acme', 'owner');

    $client->patch(membershipUrl('acme', 'viewer'), ['role' => 'root', 'version' => 1])->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['role']]]);
    $client->patch(membershipUrl('acme', 'viewer'), ['role' => 'editor'])->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['version']]]);
    $client->patch(membershipUrl('acme', 'viewer'), ['role' => 'editor', 'version' => 3])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'stale_version')
        ->assertJsonPath('error.details.current_version', 1);
});
