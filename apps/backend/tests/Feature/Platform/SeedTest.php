<?php

use App\Models\Environment;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoTenants;
use Illuminate\Support\Facades\DB;

function seededState(): array
{
    return [
        'organizations' => Organization::query()->orderBy('id')->pluck('id')->all(),
        'users' => User::query()->orderBy('id')->pluck('email', 'id')->all(),
        'memberships' => Membership::query()->orderBy('id')->get(['id', 'organization_id', 'user_id', 'role'])->map->only(['id', 'organization_id', 'user_id', 'role'])->all(),
        'projects' => Project::query()->orderBy('id')->pluck('organization_id', 'id')->all(),
        'environments' => Environment::query()->orderBy('id')->get(['id', 'project_id', 'slug'])->map->only(['id', 'project_id', 'slug'])->all(),
    ];
}

it('DEMO-01 seeds two tenants with one user per role, a project and dev + staging environments', function () {
    $this->seed();

    expect(Organization::query()->pluck('slug')->sort()->values()->all())->toBe(['acme', 'globex'])
        ->and(User::query()->count())->toBe(8)
        ->and(Project::query()->count())->toBe(2)
        ->and(Environment::query()->count())->toBe(4);

    foreach (DemoTenants::all() as $tenant) {
        $org = $tenant['organization']['id'];
        expect(Membership::query()->where('organization_id', $org)->pluck('role')->map->value->sort()->values()->all())
            ->toBe(['admin', 'editor', 'owner', 'viewer'])
            ->and(Environment::query()->where('organization_id', $org)->pluck('slug')->sort()->values()->all())
            ->toBe(['dev', 'staging']);
    }

    expect(Organization::query()->findOrFail('01939440-a000-7a01-8000-000000000001')->slug)->toBe('acme')
        ->and(Organization::query()->findOrFail('01939440-a000-7b01-8000-000000000001')->slug)->toBe('globex');
});

it('TEN-12 re-running the seed is idempotent: same IDs and counts', function () {
    $this->seed();
    $first = seededState();

    $this->seed();
    $this->seed(DatabaseSeeder::class);

    expect(seededState())->toBe($first);
});

it('TEN-12 seeded ids are valid UUIDv7 strings', function () {
    $this->seed();

    foreach (['organizations', 'users', 'memberships', 'projects', 'environments'] as $table) {
        foreach (DB::table($table)->pluck('id') as $id) {
            expect($id)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/');
        }
    }
});

it('refuses to seed demo data when APP_ENV=production', function () {
    $this->app['env'] = 'production';

    expect(fn () => (new DatabaseSeeder)->run())->toThrow(RuntimeException::class, 'APP_ENV=production');
    expect(Organization::query()->count())->toBe(0);
});

it('requires DEMO_USER_PASSWORD outside local and testing', function () {
    $this->app['env'] = 'staging';
    config(['apishield.demo_user_password' => null]);

    expect(fn () => (new DatabaseSeeder)->run())->toThrow(RuntimeException::class, 'DEMO_USER_PASSWORD');
});

it('uses DEMO_USER_PASSWORD for demo users', function () {
    config(['apishield.demo_user_password' => 'correct horse battery']);
    $this->seed();

    api()->login('owner@acme.test', 'correct horse battery')->assertOk();
});
