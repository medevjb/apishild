<?php

use App\Domain\Gateway\Publishing\ValidateConfiguration;
use App\Domain\JwtIssuers\JwksNormalizer;
use App\Models\ApiKey;
use App\Models\AuditLog;
use App\Models\ConfigurationDeployment;
use App\Models\ConfigurationVersion;
use App\Models\Consumer;
use App\Models\Environment;
use App\Models\GatewayPolicy;
use App\Models\GatewayRoute;
use App\Models\JwtIssuer;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Service;
use App\Models\UpstreamTarget;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoTenants;
use Illuminate\Support\Facades\DB;
use Tests\Support\Tenants;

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

it('DEMO-02 each tenant\'s dev environment gets a draft gateway config (not published), idempotently', function () {
    $this->seed();
    $this->seed();

    foreach (['acme', 'globex'] as $tenant) {
        $env = Tenants::environment($tenant, 'dev');
        $services = Service::query()->where('environment_id', $env)->with('targets')->orderBy('name')->get();

        expect($services->pluck('name')->all())->toBe(['GraphQL API', 'REST API', 'Webhook receiver'])
            ->and($services[1]->targets->sortBy('host')->map(fn ($t) => [$t->host, $t->port, $t->weight])->values()->all())
            ->toBe([['upstream-rest-a', 8080, 75], ['upstream-rest-b', 8080, 25]])
            ->and($services[0]->targets->pluck('host')->all())->toBe(['upstream-graphql'])
            ->and($services[2]->targets->pluck('host')->all())->toBe(['upstream-webhook']);

        $routes = GatewayRoute::query()->where('environment_id', $env)->orderBy('path')->get();
        expect($routes->map(fn ($r) => [$r->path_match, $r->path, $r->methods])->all())->toBe([
            ['exact', '/graphql', ['GET', 'POST']],
            ['prefix', '/v1', ['*']],
            ['prefix', '/webhooks', ['POST']],
        ]);
    }

    expect(Service::query()->count())->toBe(6)
        ->and(UpstreamTarget::query()->count())->toBe(8)
        ->and(GatewayRoute::query()->count())->toBe(6)
        ->and(ConfigurationVersion::query()->count())->toBe(0)
        ->and(ConfigurationDeployment::query()->count())->toBe(0);
});

it('DEMO-02 the seeded draft passes validation (destinations allowlisted, no collisions)', function () {
    $this->seed();

    foreach (['acme', 'globex'] as $tenant) {
        $validation = app(ValidateConfiguration::class)
            ->handle(Environment::query()->findOrFail(Tenants::environment($tenant, 'dev')));
        expect($validation['valid'])->toBeTrue($tenant.': '.json_encode($validation['problems']));
    }
});

it('DEMO-02 acme dev gets a demo consumer without keys and unattached, unpublished policies, idempotently', function () {
    $this->seed();
    $this->seed();

    $env = Tenants::environment('acme', 'dev');
    expect(Consumer::query()->pluck('environment_id', 'name')->all())->toBe(['Demo mobile app' => $env])
        ->and(ApiKey::query()->count())->toBe(0)
        ->and(GatewayPolicy::query()->where('environment_id', $env)->orderBy('name')->get()->map(fn ($p) => [$p->name, $p->type, $p->config])->all())->toBe([
            ['Demo limit per client IP', 'rate_limit', ['key_by' => 'ip', 'requests' => 10, 'window_seconds' => 1]],
            ['Demo limit per consumer', 'rate_limit', ['key_by' => 'consumer', 'requests' => 60, 'window_seconds' => 60]],
        ])
        ->and(GatewayPolicy::query()->count())->toBe(2)
        ->and(DB::table('route_policies')->count())->toBe(0)
        ->and(ConfigurationVersion::query()->count())->toBe(0);

    as_('acme', 'viewer')->get("/api/v1/environments/{$env}/consumers")->assertOk()->assertJsonPath('data.0.active_key_count', 0);
    as_('globex', 'owner')->get('/api/v1/consumers/'.DemoTenants::security('acme')['consumers'][0]['id'])->assertNotFound();
});

it('FR-20 acme dev gets one unattached demo JWT issuer whose inline JWKS is public-only and generated at seed time', function () {
    $this->seed();
    $seeded = DemoTenants::security('acme')['jwt_issuers'][0];
    $env = Tenants::environment('acme', 'dev');

    $issuer = JwtIssuer::query()->sole();
    $key = $issuer->jwks['keys'][0];
    expect([$issuer->id, $issuer->environment_id, $issuer->jwks_source, $issuer->jwks_url, $issuer->algorithms, $issuer->jwks_key_count])
        ->toBe([$seeded['id'], $env, 'inline', null, ['ES256'], 1])
        ->and(collect(array_keys($key))->sort()->values()->all())->toBe(['alg', 'crv', 'kid', 'kty', 'use', 'x', 'y']) // no `d`: the private key is never stored
        ->and($issuer->jwks_digest)->toBe(JwksNormalizer::normalize($issuer->jwks)['digest'])
        ->and(GatewayRoute::query()->where('jwt_issuer_id', $issuer->id)->exists())->toBeFalse()
        ->and(AuditLog::query()->count())->toBe(0);

    // The public key is a real P-256 point (OpenSSL loads it), so the JWKS is not fake data.
    $b64 = fn (string $v): string => base64_decode(strtr($v, '-_', '+/'));
    $spki = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').chr(4).$b64($key['x']).$b64($key['y']);
    $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($spki), 64, "\n")."-----END PUBLIC KEY-----\n";
    expect(openssl_pkey_get_public($pem))->not->toBeFalse();

    // Re-seeding keeps the key (the draft does not change); a missing row gets a new key,
    // so no key material is fixed in the repository.
    $this->seed();
    expect(JwtIssuer::query()->sole()->jwks_digest)->toBe($issuer->jwks_digest);
    JwtIssuer::query()->whereKey($issuer->id)->forceDelete();
    $this->seed();
    expect(JwtIssuer::query()->sole()->jwks_digest)->not->toBe($issuer->jwks_digest);

    // Readable through the API, tenant-isolated, and absent from the published spec.
    as_('acme', 'viewer')->get("/api/v1/environments/{$env}/jwt-issuers")->assertOk()
        ->assertJsonPath('data.0.name', 'Demo IdP (no signing key)')->assertJsonPath('data.0.route_count', 0);
    as_('globex', 'owner')->get('/api/v1/jwt-issuers/'.$seeded['id'])->assertNotFound();
    expect(JwtIssuer::query()->where('environment_id', '!=', $env)->exists())->toBeFalse()
        ->and(ConfigurationVersion::query()->findOrFail(publishDraft()->configuration_version_id)->spec['jwt_issuers'])->toBe([]);
});

it('FR-20 the GraphQL passthrough route accepts GET and POST, and an existing seed is updated on re-seed', function () {
    $this->seed();
    $graphql = DemoTenants::gateway('acme')['routes'][1]['id'];
    DB::update("UPDATE routes SET methods = '{POST}' WHERE id = ?", [$graphql]); // a Phase 2/3 database

    $this->seed();

    foreach (['acme', 'globex'] as $tenant) {
        $route = GatewayRoute::query()->findOrFail(DemoTenants::gateway($tenant)['routes'][1]['id']);
        expect([$route->name, $route->path_match, $route->path, $route->methods])->toBe(['GraphQL', 'exact', '/graphql', ['GET', 'POST']]);
    }
});

it('FR-20 seeding never writes request logs, metric aggregates or ingestion stats', function () {
    $this->seed();
    $this->seed();

    expect(DB::table('request_logs')->count())->toBe(0)
        ->and(DB::table('metric_aggregates')->count())->toBe(0)
        ->and(DB::table('telemetry_ingestion_stats')->count())->toBe(0);
});
