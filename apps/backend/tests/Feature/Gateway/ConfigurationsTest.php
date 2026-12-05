<?php

use App\Domain\Gateway\Composition\Composer;
use App\Domain\Gateway\ConfigurationImmutable;
use App\Domain\Gateway\Destinations\DestinationPolicy;
use App\Jobs\ReconcileGateway;
use App\Models\AuditLog;
use App\Models\ConfigurationDeployment;
use App\Models\ConfigurationVersion;
use App\Models\GatewayRoute;
use App\Models\IdempotencyKey;
use App\Models\Membership;
use App\Models\Service;
use App\Models\UpstreamTarget;
use Database\Seeders\DemoTenants;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\Tenants;

/*
| Validate / publish / rollback / history / diff / deployments (openapi Configurations,
| Deployments; DOMAIN_MODEL §5.4–5.9).
*/

function envUrl(string $suffix, string $tenant = 'acme', string $env = 'dev'): string
{
    return '/api/v1/environments/'.Tenants::environment($tenant, $env).$suffix;
}

/**
 * @param  string|array<string, string>  $envOrHeaders  environment slug, or extra headers for dev
 */
function publish(object $client, string $key, array $body = [], string|array $envOrHeaders = 'dev'): TestResponse
{
    $env = is_string($envOrHeaders) ? $envOrHeaders : 'dev';
    $headers = is_array($envOrHeaders) ? $envOrHeaders : [];

    return $client->post(envUrl('/configurations/publish', 'acme', $env), $body, ['Idempotency-Key' => $key] + $headers);
}

beforeEach(fn () => tenants());

it('CFG-05 validate reports the draft without side effects (any member)', function () {
    $response = as_('acme', 'viewer')->post(envUrl('/configurations/validate'), [])->assertOk();

    expect($response->json('data.valid'))->toBeTrue()
        ->and($response->json('data.gateway_hostname'))->toBe('dev.storefront.acme.localhost')
        ->and($response->json('data.digest'))->toMatch('/^[0-9a-f]{64}$/')
        ->and($response->json('data.problems'))->toBe([])
        ->and($response->json('data.against'))->toBe(['configuration_version_id' => null, 'number' => null, 'digest' => null])
        ->and($response->json('data.diff.has_changes'))->toBeTrue()
        ->and($response->json('data.diff.digest_changed'))->toBeTrue()
        ->and($response->json('data.diff.services.added'))->toHaveCount(3)
        ->and($response->json('data.diff.routes.added'))->toHaveCount(3);

    expect(ConfigurationVersion::query()->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'like', 'configuration.%')->count())->toBe(0);
});

it('CFG-05 an invalid draft is a 200 with valid=false and sorted problems; publish refuses it', function () {
    $draft = DemoTenants::gateway('acme');
    // Rows inserted behind the API (SSRF-12): a denied destination and a dangling reference.
    UpstreamTarget::query()->whereKey($draft['services'][1]['targets'][0]['id'])->update(['host' => 'postgres']);
    Service::query()->whereKey($draft['services'][2]['id'])->update(['deleted_at' => now()]);

    $response = as_('acme', 'editor')->post(envUrl('/configurations/validate'), [])->assertOk();
    $problems = $response->json('data.problems');

    expect($response->json('data.valid'))->toBeFalse()
        ->and($response->json('data.digest'))->toBeNull()
        ->and(collect($problems)->pluck('code')->all())->toContain('destination_not_allowed', 'reference_invalid');
    $destination = collect($problems)->firstWhere('code', 'destination_not_allowed');
    expect($destination)->toMatchArray(['resource_type' => 'service', 'resource_id' => $draft['services'][1]['id'], 'field' => 'targets.0.host', 'reason' => 'internal_name']);

    $publish = publish(as_('acme', 'editor'), 'k-invalid')->assertStatus(422);
    expect($publish->json('error.code'))->toBe('configuration_invalid')
        ->and($publish->json('error.details.problems'))->toBe($problems);
    expect(ConfigurationVersion::query()->count())->toBe(0);
});

it('CFG-06 publish creates an immutable version and a queued deployment (202), audits and enqueues the reconciler', function () {
    $response = publish(as_('acme', 'editor'), 'k-1', ['note' => 'First'])->assertStatus(202);

    $id = $response->json('data.id');
    $response->assertHeader('Location', "/api/v1/deployments/{$id}")->assertHeader('Retry-After', '1');
    expect($response->json('data'))->toMatchArray([
        'kind' => 'publish', 'state' => 'queued', 'reason' => null, 'configuration_version_number' => 1,
        'previous_applied_version_id' => null, 'requested_by' => ['id' => Tenants::user('acme', 'editor'), 'name' => 'Acme Editor'],
    ]);

    $version = ConfigurationVersion::query()->sole();
    expect($version->number)->toBe(1)
        ->and($version->source)->toBe('publish')
        ->and($version->note)->toBe('First')
        ->and(hash('sha256', $version->fragment))->toBe($version->digest)
        ->and($version->spec['environment']['hostname'])->toBe('dev.storefront.acme.localhost');

    $audit = AuditLog::query()->where('action', 'configuration.published')->sole();
    expect($audit->resource_id)->toBe($version->id)
        ->and($audit->after)->toMatchArray(['number' => 1, 'digest' => $version->digest, 'deployment_id' => $id]);
    Queue::assertPushed(ReconcileGateway::class);
});

it('CFG-12 publish idempotency: replay, reuse with another body, missing or malformed key', function () {
    $client = as_('acme', 'editor');
    $first = publish($client, 'same-key', ['note' => 'a'])->assertStatus(202);
    $replay = publish($client, 'same-key', ['note' => 'a'])->assertStatus(202);

    expect($replay->json('data'))->toEqual($first->json('data'))
        ->and(ConfigurationVersion::query()->count())->toBe(1);
    $replay->assertHeader('Location', '/api/v1/deployments/'.$first->json('data.id'));

    publish($client, 'same-key', ['note' => 'b'])->assertStatus(422)->assertJsonPath('error.code', 'idempotency_key_reused');
    $client->post(envUrl('/configurations/publish'), [])->assertStatus(400)->assertJsonPath('error.code', 'idempotency_key_required');
    publish($client, 'bad key!')->assertStatus(400)->assertJsonPath('error.code', 'idempotency_key_required');
    publish($client, str_repeat('k', 129))->assertStatus(400);

    // Keys are scoped per user: another editor's identical key is a new request (no_changes now).
    publish(as_('acme', 'admin'), 'same-key', ['note' => 'a'])->assertStatus(409)->assertJsonPath('error.code', 'no_changes');

    // A stored 4xx is replayed with the current request id.
    $again = publish(as_('acme', 'admin'), 'same-key', ['note' => 'a'], ['X-Request-Id' => 'replay-1'])->assertStatus(409);
    expect($again->json('error.code'))->toBe('no_changes');

    // An in-flight key is 409.
    IdempotencyKey::query()->create(['organization_id' => Tenants::org('acme'), 'environment_id' => Tenants::environment('acme'), 'user_id' => Tenants::user('acme', 'owner'), 'endpoint' => 'configurations.publish', 'key' => 'busy', 'request_hash' => str_repeat('0', 64), 'status' => 'processing', 'expires_at' => now()->addDay()]);
    publish(as_('acme', 'owner'), 'busy')->assertStatus(409)->assertJsonPath('error.code', 'idempotency_key_in_flight');
});

it('CFG-07 no_changes when the draft equals the effective version (409 with its id)', function () {
    $client = as_('acme', 'editor');
    $deployment = publish($client, 'a')->assertStatus(202)->json('data');

    publish($client, 'b')->assertStatus(409)
        ->assertJsonPath('error.code', 'no_changes')
        ->assertJsonPath('error.details.configuration_version_id', $deployment['configuration_version_id']);

    // Renaming is not a gateway change: still no_changes (digest only covers rendered config).
    Service::query()->whereKey(DemoTenants::gateway('acme')['services'][0]['id'])->update(['name' => 'Renamed']);
    publish($client, 'c')->assertStatus(409);

    // An empty environment that never published: nothing to publish.
    publish($client, 'd', [], 'staging')->assertStatus(409)->assertJsonPath('error.details.configuration_version_id', null);
});

it('CFG-08 a newer publish supersedes still-queued deployments when the reconciler runs', function () {
    $client = as_('acme', 'editor');
    $first = publish($client, 'a')->json('data.id');
    Service::query()->whereKey(DemoTenants::gateway('acme')['services'][1]['id'])->update(['request_timeout_ms' => 20000]);
    $second = publish($client, 'b')->assertStatus(202)->json('data.id');

    reconcile();

    expect(ConfigurationDeployment::query()->find($first)->state)->toBe('superseded')
        ->and(ConfigurationDeployment::query()->find($first)->superseded_by_deployment_id)->toBe($second)
        ->and(ConfigurationDeployment::query()->find($second)->state)->toBe('applied');
    expect(AuditLog::query()->where('action', 'deployment.superseded')->sole()->actor_type)->toBe('system');
});

it('CFG-10 rollback copies an old spec into a new version, revalidated, without touching the draft', function () {
    $client = as_('acme', 'editor');
    $v1 = publish($client, 'a')->json('data.configuration_version_id');
    reconcile();
    Service::query()->whereKey(DemoTenants::gateway('acme')['services'][1]['id'])->update(['request_timeout_ms' => 20000]);
    publish($client, 'b')->assertStatus(202);
    reconcile();

    $rollback = $client->post(envUrl('/configurations/rollback'), ['configuration_version_id' => $v1, 'note' => 'Back'], ['Idempotency-Key' => 'r1'])->assertStatus(202);
    expect($rollback->json('data.kind'))->toBe('rollback')
        ->and($rollback->json('data.configuration_version_number'))->toBe(3);

    $v3 = ConfigurationVersion::query()->where('number', 3)->sole();
    $old = ConfigurationVersion::query()->findOrFail($v1);
    expect($v3->source)->toBe('rollback')
        ->and($v3->rolled_back_from_version_id)->toBe($v1)
        ->and($v3->digest)->toBe($old->digest)
        ->and($v3->spec)->toBe($old->spec)
        ->and(Service::query()->find(DemoTenants::gateway('acme')['services'][1]['id'])->request_timeout_ms)->toBe(20000);
    expect(AuditLog::query()->where('action', 'configuration.rolled_back')->sole()->after['rolled_back_from_version_id'])->toBe($v1);

    reconcile();
    // Rolling back to what is already effective: no_changes.
    $client->post(envUrl('/configurations/rollback'), ['configuration_version_id' => $v1], ['Idempotency-Key' => 'r2'])->assertStatus(409);
    // The draft now differs from the applied (rolled-back) version.
    expect($client->post(envUrl('/configurations/validate'), [])->json('data.diff.services.changed.0.changes.0.field'))->toBe('request_timeout_ms');
});

it('CFG-10 rollback revalidates with current rules: a now-forbidden destination is configuration_invalid', function () {
    $client = as_('acme', 'editor');
    $v1 = publish($client, 'a')->json('data.configuration_version_id');
    reconcile();
    GatewayRoute::query()->whereKey(DemoTenants::gateway('acme')['routes'][1]['id'])->delete();
    publish($client, 'b')->assertStatus(202);
    reconcile();

    // The platform allowlist no longer contains the GraphQL upstream.
    app()->instance(DestinationPolicy::class, new DestinationPolicy(['upstream-rest-a', 'upstream-rest-b', 'upstream-webhook'], false));

    $response = $client->post(envUrl('/configurations/rollback'), ['configuration_version_id' => $v1], ['Idempotency-Key' => 'r'])->assertStatus(422);
    expect($response->json('error.code'))->toBe('configuration_invalid')
        ->and($response->json('error.details.problems.0.reason'))->toBe('internal_name');
});

it('CFG-10 rollback target must be a version of this environment (one message for every case)', function () {
    $acmeV1 = publishDraft('acme', 'dev')->configuration_version_id;
    $globexV1 = publishDraft('globex', 'dev')->configuration_version_id;
    $messages = [];

    foreach ([$globexV1, '01939440-a000-7fff-8000-000000000000', 'nope'] as $id) {
        $messages[] = as_('acme', 'editor')->post(envUrl('/configurations/rollback', 'acme', 'staging'), ['configuration_version_id' => $id], ['Idempotency-Key' => 'k'.md5($id)])
            ->assertStatus(422)->json('error.fields.configuration_version_id.0');
    }
    // A version of another environment of the same tenant.
    $messages[] = as_('acme', 'editor')->post(envUrl('/configurations/rollback', 'acme', 'staging'), ['configuration_version_id' => $acmeV1], ['Idempotency-Key' => 'own'])
        ->assertStatus(422)->json('error.fields.configuration_version_id.0');

    expect(array_unique($messages))->toHaveCount(1);
});

it('CFG-11 history lists versions newest first with is_applied; detail returns spec and parsed fragment', function () {
    $client = as_('acme', 'viewer');
    $v1 = publishDraft()->configuration_version_id;
    reconcile();
    Service::query()->whereKey(DemoTenants::gateway('acme')['services'][1]['id'])->update(['request_timeout_ms' => 20000]);
    publishDraft();

    $list = $client->get(envUrl('/configurations'))->assertOk();
    expect($list->json('data.*.number'))->toBe([2, 1])
        ->and($list->json('data.*.is_applied'))->toBe([false, true])
        ->and($list->json('data.1.service_count'))->toBe(3)
        ->and($list->json('data.1.route_count'))->toBe(3)
        ->and($list->json('data.1.created_by.name'))->toBe('Acme Owner')
        ->and($list->json('data'))->each->not->toHaveKey('spec');
    expect($client->get(envUrl('/configurations'), ['sort' => 'number'])->json('data.*.number'))->toBe([1, 2]);

    $detail = $client->get("/api/v1/configurations/{$v1}")->assertOk();
    expect($detail->json('data.spec.schema_version'))->toBe(1)
        ->and($detail->json('data.fragment.clusters'))->toHaveCount(3)
        ->and($detail->json('data.fragment.virtual_host.domains'))->toContain('dev.storefront.acme.localhost');

    as_('globex', 'owner')->get("/api/v1/configurations/{$v1}")->assertNotFound();
    as_('globex', 'owner')->get(envUrl('/configurations'))->assertNotFound();
});

it('CFG-11 created_by is null once the author left the organization', function () {
    $v1 = publishDraft()->configuration_version_id;
    Membership::query()->whereKey(Tenants::membership('acme', 'owner'))->delete();

    expect(as_('acme', 'admin')->get("/api/v1/configurations/{$v1}")->json('data.created_by'))->toBeNull();
});

it('CFG-13 diff shows changes from `against` (default previous version, or empty) to the version', function () {
    $client = as_('acme', 'viewer');
    $v1 = publishDraft()->configuration_version_id;
    reconcile();
    $graphql = DemoTenants::gateway('acme')['services'][1]['id'];
    Service::query()->whereKey($graphql)->update(['request_timeout_ms' => 20000]);
    $v2 = publishDraft()->configuration_version_id;

    $diff = $client->get("/api/v1/configurations/{$v2}/diff")->assertOk();
    expect($diff->json('data.from.configuration_version_id'))->toBe($v1)
        ->and($diff->json('data.to.number'))->toBe(2)
        ->and($diff->json('data.digest_changed'))->toBeTrue()
        ->and($diff->json('data.services.changed'))->toBe([[
            'id' => $graphql, 'name' => 'GraphQL API',
            'changes' => [['field' => 'request_timeout_ms', 'before' => 15000, 'after' => 20000]],
        ]])
        ->and($diff->json('data.routes'))->toBe(['added' => [], 'removed' => [], 'changed' => []]);

    $first = $client->get("/api/v1/configurations/{$v1}/diff")->assertOk();
    expect($first->json('data.from'))->toBe(['configuration_version_id' => null, 'number' => null, 'digest' => null])
        ->and($first->json('data.services.added'))->toHaveCount(3);

    $reverse = $client->get("/api/v1/configurations/{$v1}/diff", ['against' => $v2])->assertOk();
    expect($reverse->json('data.services.changed.0.changes.0'))->toBe(['field' => 'request_timeout_ms', 'before' => 20000, 'after' => 15000]);

    $globex = publishDraft('globex')->configuration_version_id;
    $messages = [];
    foreach ([$globex, '01939440-a000-7fff-8000-000000000000', 'nope'] as $against) {
        $messages[] = $client->get("/api/v1/configurations/{$v2}/diff", ['against' => $against])->assertStatus(422)->json('error.fields.against.0');
    }
    expect(array_unique($messages))->toHaveCount(1);
});

it('CFG-14 deployments: list newest first, state filter, detail with Retry-After while active', function () {
    $client = as_('acme', 'viewer');
    $first = publishDraft();
    reconcile();
    Service::query()->whereKey(DemoTenants::gateway('acme')['services'][1]['id'])->update(['request_timeout_ms' => 20000]);
    $second = publishDraft();

    $list = $client->get(envUrl('/deployments'))->assertOk();
    expect($list->json('data.*.id'))->toBe([$second->id, $first->id])
        ->and($client->get(envUrl('/deployments'), ['state' => 'applied'])->json('data.*.id'))->toBe([$first->id]);
    $client->get(envUrl('/deployments'), ['state' => 'bogus'])->assertStatus(422);

    $client->get("/api/v1/deployments/{$second->id}")->assertOk()->assertHeader('Retry-After', '1')->assertJsonPath('data.state', 'queued');
    $applied = $client->get("/api/v1/deployments/{$first->id}")->assertOk()->assertHeaderMissing('Retry-After');
    expect($applied->json('data.composition_digest'))->toMatch('/^[0-9a-f]{64}$/')
        ->and($applied->json('data.finished_at'))->not->toBeNull();

    as_('globex', 'viewer')->get("/api/v1/deployments/{$first->id}")->assertNotFound();
});

it('CFG-09 a fragment above 256 KiB is limit_exceeded', function () {
    // 16 allowlisted 245-character hosts; 50 services x 16 targets renders well above 256 KiB.
    $hosts = array_map(fn (int $i) => str_repeat('a', 63).'.'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 50).sprintf('%02d', $i), range(1, 16));
    app()->instance(DestinationPolicy::class, new DestinationPolicy([...$hosts, 'upstream-rest-a', 'upstream-rest-b', 'upstream-graphql', 'upstream-webhook'], false));

    for ($i = 0; $i < 47; $i++) {
        $service = Service::query()->create(['organization_id' => Tenants::org('acme'), 'environment_id' => Tenants::environment('acme'), 'name' => "Big {$i}", 'protocol' => 'http1', 'connect_timeout_ms' => 2000, 'request_timeout_ms' => 15000]);
        foreach ($hosts as $host) {
            $service->targets()->create(['organization_id' => Tenants::org('acme'), 'host' => $host, 'port' => 8080, 'weight' => 100]);
        }
    }

    $validation = as_('acme', 'editor')->post(envUrl('/configurations/validate'), [])->assertOk();
    expect($validation->json('data.valid'))->toBeFalse()
        ->and($validation->json('data.problems'))->toBe([[
            'code' => 'limit_exceeded',
            'message' => 'The rendered configuration exceeds 262144 bytes.',
            'resource_type' => 'environment',
            'resource_id' => Tenants::environment('acme'),
            'field' => 'fragment',
        ]]);
    publish(as_('acme', 'editor'), 'big')->assertStatus(422)->assertJsonPath('error.code', 'limit_exceeded');
});

it('CFG-15 configuration_versions is append-only and deployments follow the state machine (DB triggers)', function () {
    $deployment = publishDraft();
    $version = ConfigurationVersion::query()->findOrFail($deployment->configuration_version_id);

    // Each statement runs in a savepoint so a rejected one does not abort the test transaction.
    $rejected = fn (Closure $sql) => expect(fn () => DB::transaction($sql))->toThrow(QueryException::class);
    $versions = fn () => DB::table('configuration_versions')->where('id', $version->id);
    $deployments = fn () => DB::table('configuration_deployments')->where('id', $deployment->id);

    $rejected(fn () => $versions()->update(['note' => 'x']));
    $rejected(fn () => $versions()->delete());
    $rejected(fn () => DB::statement('TRUNCATE configuration_versions CASCADE'));
    expect(fn () => $version->delete())->toThrow(ConfigurationImmutable::class);
    $rejected(fn () => $deployments()->update(['state' => 'applied']));
    $rejected(fn () => $deployments()->update(['kind' => 'rollback']));
    $rejected(fn () => $deployments()->delete());

    $deployments()->update(['state' => 'failed', 'reason' => 'write_failed', 'finished_at' => now()]);
    $rejected(fn () => $deployments()->update(['message' => 'x']));
    $rejected(fn () => $deployments()->update(['state' => 'queued']));
});

it('the empty fragment digest constant matches contract §6.1', function () {
    expect(hash('sha256', Composer::EMPTY_FRAGMENT))->toBe(Composer::EMPTY_FRAGMENT_DIGEST);
});

it('TEN-05 configuration, deployment and node endpoints of another tenant are 404', function () {
    $deployment = publishDraft();
    $client = as_('globex', 'owner');

    $client->post(envUrl('/configurations/validate'), [])->assertNotFound();
    publish($client, 'x')->assertNotFound();
    $client->post(envUrl('/configurations/rollback'), ['configuration_version_id' => $deployment->configuration_version_id], ['Idempotency-Key' => 'x'])->assertNotFound();
    $client->get(envUrl('/deployments'))->assertNotFound();
    $client->get(envUrl('/gateway-nodes'))->assertNotFound();
    $client->get("/api/v1/configurations/{$deployment->configuration_version_id}/diff")->assertNotFound();
    $client->get('/api/v1/deployments/not-a-uuid')->assertNotFound();

    expect(ConfigurationVersion::query()->count())->toBe(1);
});
