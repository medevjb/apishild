<?php

use App\Domain\Gateway\Publishing\PublishConfiguration;
use App\Domain\Gateway\Reconciler\Reconciler;
use App\Models\ConfigurationDeployment;
use App\Models\Environment;
use App\Models\Service;
use App\Models\User;
use Database\Seeders\DemoTenants;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Sleep;
use Tests\Gateway\GatewayTestCase;
use Tests\Support\ApiClient;
use Tests\Support\Tenants;
use Tests\TestCase;

/*
| Feature tests run inside a transaction on real PostgreSQL (RefreshDatabase).
| Concurrency tests commit real data across connections and clean up after themselves.
*/
pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');
pest()->extend(TestCase::class)->in('Concurrency');
pest()->extend(GatewayTestCase::class)->use(RefreshDatabase::class)->group('gateway')->in('Gateway');

/**
 * A fresh browser-like API client for the current test.
 */
function api(): ApiClient
{
    return new ApiClient(currentTest());
}

function currentTest(): TestCase
{
    /** @var TestCase $test */
    $test = test()->target;

    return $test;
}

/**
 * Seeds the two demo tenants (Acme, Globex) and returns their fixture IDs.
 */
function tenants(): Tenants
{
    currentTest()->seed();

    return new Tenants;
}

/**
 * Logged-in client for a seeded user, e.g. as('acme', 'admin').
 */
function as_(string $tenant, string $role): ApiClient
{
    $client = api();
    $client->login(Tenants::email($tenant, $role))->assertOk();

    return $client;
}

/**
 * Publishes an environment's current draft as its owner through the domain service.
 * The reconciler job is faked in tests; run reconcile() to process the queue.
 */
function publishDraft(string $tenant = 'acme', string $env = 'dev', ?string $note = null): ConfigurationDeployment
{
    $owner = User::query()->findOrFail(Tenants::user($tenant, 'owner'));

    return app(PublishConfiguration::class)->handle($owner, Environment::query()->findOrFail(Tenants::environment($tenant, $env)), $note);
}

/**
 * Runs the reconciler synchronously against the fake Envoy (time advances with Sleep).
 */
function reconcile(): void
{
    Sleep::fake(syncWithCarbon: true);
    app(Reconciler::class)->run(lockWaitSeconds: 0);
}

/**
 * Seeds the tenants and a gateway history used by matrix-style tests:
 * acme dev v1 (seeded draft) and v2 (GraphQL request timeout changed), a spare unreferenced
 * service in acme staging.
 *
 * @return array{dev: string, staging: string, service: string, spare_service: string, route: string, v1: string, v2: string, deployment: string}
 */
function gatewayFixtures(): array
{
    $draft = DemoTenants::gateway('acme');
    $v1 = publishDraft('acme', 'dev');
    Service::query()->whereKey($draft['services'][1]['id'])->update(['request_timeout_ms' => 20000]);
    $v2 = publishDraft('acme', 'dev');

    $spare = Service::query()->create([
        'organization_id' => Tenants::org('acme'),
        'environment_id' => Tenants::environment('acme', 'staging'),
        'name' => 'Spare',
        'protocol' => 'http1',
        'connect_timeout_ms' => 2000,
        'request_timeout_ms' => 15000,
    ]);
    $spare->targets()->create(['organization_id' => Tenants::org('acme'), 'host' => 'upstream-graphql', 'port' => 8080, 'weight' => 100]);

    return [
        'dev' => Tenants::environment('acme', 'dev'),
        'staging' => Tenants::environment('acme', 'staging'),
        'service' => $draft['services'][0]['id'],
        'spare_service' => $spare->id,
        'route' => $draft['routes'][2]['id'],
        'v1' => $v1->configuration_version_id,
        'v2' => $v2->configuration_version_id,
        'deployment' => $v2->id,
    ];
}
