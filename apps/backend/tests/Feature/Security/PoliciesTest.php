<?php

use App\Domain\Policies\PolicyConfig;
use App\Http\Errors\ApiException;
use App\Models\AuditLog;
use App\Models\GatewayPolicy;
use Database\Seeders\DemoTenants;
use Illuminate\Support\Facades\DB;
use Tests\Support\Tenants;

/*
| Policies (API.md §14, DOMAIN_MODEL §6.4) and their attachment to routes (`policy_ids`).
*/

beforeEach(fn () => tenants());

function policiesUrl(string $env = 'dev', string $tenant = 'acme'): string
{
    return '/api/v1/environments/'.Tenants::environment($tenant, $env).'/policies';
}

function makePolicy(string $type, array $config, string $name = '', string $env = 'dev'): string
{
    return as_('acme', 'editor')->post(policiesUrl($env), ['name' => $name ?: ucfirst($type).' '.uniqid(), 'type' => $type, 'config' => $config])
        ->assertCreated()->json('data.id');
}

const RATE_CONSUMER = ['requests' => 100, 'window_seconds' => 60, 'key_by' => 'consumer'];
const RATE_IP = ['requests' => 10, 'window_seconds' => 1, 'key_by' => 'ip'];
const CORS = ['allow_origins' => ['https://app.example.com'], 'allow_methods' => ['GET', 'POST'], 'allow_headers' => ['Content-Type'], 'expose_headers' => [], 'max_age_seconds' => 600, 'allow_credentials' => true];

it('creates rate_limit, ip and cors policies with canonical configs and audit rows', function () {
    $client = as_('acme', 'editor');

    $ip = $client->post(policiesUrl(), ['name' => 'Office', 'type' => 'ip', 'config' => ['allow' => ['192.168.0.0/16', '10.0.0.0/8'], 'deny' => ['2001:db8::/32']]])
        ->assertCreated()
        ->assertJsonPath('data.config', ['allow' => ['10.0.0.0/8', '192.168.0.0/16'], 'deny' => ['2001:db8::/32']])
        ->assertJsonPath('data.route_count', 0)
        ->assertJsonPath('data.version', 1);
    $ip->assertHeader('Location', '/api/v1/policies/'.$ip->json('data.id'));

    $client->post(policiesUrl(), ['name' => 'Per consumer', 'type' => 'rate_limit', 'config' => RATE_CONSUMER])
        ->assertCreated()->assertJsonPath('data.config', ['key_by' => 'consumer', 'requests' => 100, 'window_seconds' => 60]);

    $client->post(policiesUrl(), ['name' => 'Browser', 'type' => 'cors', 'config' => CORS])
        ->assertCreated()->assertJsonPath('data.config.allow_headers', ['content-type']);

    expect(AuditLog::query()->where('action', 'policy.created')->count())->toBe(3);

    $list = as_('acme', 'viewer')->get(policiesUrl())->assertOk();
    expect($list->json('data.*.name'))->toBe(['Browser', 'Demo limit per client IP', 'Demo limit per consumer', 'Office', 'Per consumer']); // the two Demo ones are seeded (DemoTenants::security)
    as_('acme', 'viewer')->get(policiesUrl(), ['type' => 'ip'])->assertOk()->assertJsonCount(1, 'data');
});

it('rejects non-canonical CIDRs with the canonical form in details.entries', function () {
    $response = as_('acme', 'editor')->post(policiesUrl(), ['name' => 'Bad', 'type' => 'ip', 'config' => ['allow' => ['10.0.0.1/8', '::ffff:10.0.0.0/104'], 'deny' => ['2001:DB8::/32']]])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'cidr_not_canonical');

    expect($response->json('error.details.entries'))->toBe([
        ['field' => 'config.allow.0', 'value' => '10.0.0.1/8', 'canonical' => '10.0.0.0/8'],
        ['field' => 'config.allow.1', 'value' => '::ffff:10.0.0.0/104', 'canonical' => null],
        ['field' => 'config.deny.0', 'value' => '2001:DB8::/32', 'canonical' => '2001:db8::/32'],
    ])->and(array_keys($response->json('error.fields')))->toBe(['config.allow.0', 'config.allow.1', 'config.deny.0']);
});

it('rejects a wildcard origin with credentials, unknown members and a type change', function () {
    $client = as_('acme', 'editor');

    $client->post(policiesUrl(), ['name' => 'W', 'type' => 'cors', 'config' => ['allow_origins' => ['*']] + CORS])
        ->assertStatus(422)->assertJsonPath('error.code', 'cors_credentials_wildcard')
        ->assertJsonStructure(['error' => ['fields' => ['config.allow_origins']]]);

    $client->post(policiesUrl(), ['name' => 'X', 'type' => 'rate_limit', 'config' => RATE_IP + ['burst' => 5]])
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');

    $id = makePolicy('rate_limit', RATE_IP, 'Per IP');
    // A config of another type is validated against the stored type.
    $client->patch('/api/v1/policies/'.$id, ['config' => ['allow' => ['10.0.0.0/8'], 'deny' => []], 'version' => 1])->assertStatus(422);
    $client->patch('/api/v1/policies/'.$id, ['type' => 'ip', 'version' => 1])->assertStatus(422);
    $client->patch('/api/v1/policies/'.$id, ['config' => ['requests' => 20, 'window_seconds' => 1, 'key_by' => 'ip'], 'version' => 1])
        ->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.config.requests', 20);
});

it('enforces the route attachment rules: type conflict, auth for consumer limits, OPTIONS for cors', function () {
    $routes = DemoTenants::gateway('acme')['routes'];
    $graphql = $routes[1]['id'];   // POST /graphql, auth none
    $client = as_('acme', 'editor');
    $consumerLimit = makePolicy('rate_limit', RATE_CONSUMER, 'Consumer limit');
    $ipLimit = makePolicy('rate_limit', RATE_IP, 'IP limit');
    $cors = makePolicy('cors', CORS, 'Browser');

    $client->patch('/api/v1/routes/'.$graphql, ['policy_ids' => [$consumerLimit, $ipLimit], 'version' => 1])
        ->assertStatus(422)->assertJsonPath('error.code', 'policy_type_conflict')->assertJsonPath('error.details.type', 'rate_limit');

    $client->patch('/api/v1/routes/'.$graphql, ['policy_ids' => [$consumerLimit], 'version' => 1])
        ->assertStatus(422)->assertJsonPath('error.code', 'rate_limit_requires_auth')
        ->assertJsonStructure(['error' => ['fields' => ['policy_ids']]])
        ->assertJsonPath('error.details.route_ids', [$graphql]);

    $client->patch('/api/v1/routes/'.$graphql, ['policy_ids' => [$cors], 'version' => 1])
        ->assertStatus(422)->assertJsonPath('error.code', 'cors_requires_options');

    $client->patch('/api/v1/routes/'.$graphql, ['methods' => ['POST', 'OPTIONS'], 'policy_ids' => [$cors, $ipLimit], 'version' => 1])
        ->assertOk()->assertJsonPath('data.policy_ids', collect([$cors, $ipLimit])->sort()->values()->all());

    // Removing OPTIONS while cors is attached is rejected on `methods`.
    $client->patch('/api/v1/routes/'.$graphql, ['methods' => ['POST'], 'version' => 2])
        ->assertStatus(422)->assertJsonPath('error.code', 'cors_requires_options')
        ->assertJsonStructure(['error' => ['fields' => ['methods']]]);

    as_('acme', 'viewer')->get('/api/v1/policies/'.$cors)->assertOk()->assertJsonPath('data.route_count', 1);

    // Switching an attached ip-keyed limit to consumer-keyed while the route has auth none.
    $client->patch('/api/v1/policies/'.$ipLimit, ['config' => RATE_CONSUMER, 'version' => 1])
        ->assertStatus(422)->assertJsonPath('error.code', 'rate_limit_requires_auth')
        ->assertJsonStructure(['error' => ['fields' => ['config.key_by']]])
        ->assertJsonPath('error.details.route_ids', [$graphql]);

    // In use: 409 resource_in_use; free again after detaching.
    $client->delete('/api/v1/policies/'.$cors)->assertStatus(409)->assertJsonPath('error.code', 'resource_in_use')->assertJsonPath('error.details.route_ids', [$graphql]);
    $client->patch('/api/v1/routes/'.$graphql, ['methods' => ['POST'], 'policy_ids' => [], 'version' => 2])->assertOk();
    $client->delete('/api/v1/policies/'.$cors)->assertNoContent();
    expect(GatewayPolicy::withTrashed()->findOrFail($cors)->deleted_at)->not->toBeNull()
        ->and(AuditLog::query()->where('action', 'policy.deleted')->count())->toBe(1);
});

it('re-checks every attached route on a policy update, in the update transaction (cors and rate_limit)', function () {
    $routes = DemoTenants::gateway('acme')['routes'];
    [$rest, $graphql, $webhooks] = [$routes[0]['id'], $routes[1]['id'], $routes[2]['id']]; // *, GET+POST, POST; all auth none
    $client = as_('acme', 'editor');
    $cors = makePolicy('cors', CORS, 'Browser');
    $ipLimit = makePolicy('rate_limit', RATE_IP, 'IP limit');

    $client->patch('/api/v1/routes/'.$rest, ['policy_ids' => [$cors, $ipLimit], 'version' => 1])->assertOk();
    $client->patch('/api/v1/routes/'.$graphql, ['methods' => ['GET', 'POST', 'OPTIONS'], 'policy_ids' => [$cors, $ipLimit], 'version' => 1])->assertOk();
    $client->patch('/api/v1/routes/'.$webhooks, ['methods' => ['POST', 'OPTIONS'], 'policy_ids' => [$cors, $ipLimit], 'version' => 1])->assertOk();

    // All three routes accept preflights: a config change and a rename both succeed.
    $client->patch('/api/v1/policies/'.$cors, ['config' => ['max_age_seconds' => 60] + CORS, 'version' => 1])->assertOk()->assertJsonPath('data.version', 2);

    // Two routes lose OPTIONS outside the API (rows written before the rule, a manual fix, a
    // future code path): the next policy update must not accept that state.
    DB::table('routes')->whereIn('id', [$webhooks, $graphql])->update(['methods' => DB::raw("ARRAY['POST']::text[]")]);
    $audits = AuditLog::query()->where('action', 'policy.updated')->count();

    foreach ([['config' => ['max_age_seconds' => 120] + CORS, 'version' => 2], ['name' => 'Renamed', 'version' => 2]] as $body) {
        $response = $client->patch('/api/v1/policies/'.$cors, $body)
            ->assertStatus(422)->assertJsonPath('error.code', 'cors_requires_options')
            ->assertJsonPath('error.details.route_ids', collect([$graphql, $webhooks])->sort()->values()->all());
        expect($response->json('error.fields'))->toBeNull();
    }

    $stored = GatewayPolicy::query()->findOrFail($cors);
    expect($stored->version)->toBe(2)
        ->and($stored->name)->toBe('Browser')
        ->and($stored->config['max_age_seconds'])->toBe(60)
        ->and(AuditLog::query()->where('action', 'policy.updated')->count())->toBe($audits);

    // rate_limit: switching to consumer keying lists every auth-none route, not only the first.
    $client->patch('/api/v1/policies/'.$ipLimit, ['config' => RATE_CONSUMER, 'version' => 1])
        ->assertStatus(422)->assertJsonPath('error.code', 'rate_limit_requires_auth')
        ->assertJsonStructure(['error' => ['fields' => ['config.key_by']]])
        ->assertJsonPath('error.details.route_ids', collect([$rest, $graphql, $webhooks])->sort()->values()->all());

    // An ip policy has no route rule; and once the routes are repaired the cors update goes through.
    $client->patch('/api/v1/policies/'.$ipLimit, ['config' => ['requests' => 5] + RATE_IP, 'version' => 1])->assertOk();
    DB::table('routes')->whereIn('id', [$webhooks, $graphql])->update(['methods' => DB::raw("ARRAY['OPTIONS','POST']::text[]")]);
    $client->patch('/api/v1/policies/'.$cors, ['name' => 'Renamed', 'version' => 2])->assertOk()->assertJsonPath('data.version', 3);
});

it('P5-08 policy configs reject a trailing newline even without the TrimStrings middleware', function (string $type, array $config, string $code) {
    // Called directly: the HTTP path trims strings first, which would hide a `$` anchor.
    expect(fn () => PolicyConfig::canonical($type, $config))
        ->toThrow(fn (ApiException $e) => expect([$e->status, $e->errorCode])->toBe([422, $code]));
})->with([
    'cors origin' => ['cors', ['allow_origins' => ["https://app.example.com\n"]] + CORS, 'validation_failed'],
    'cors allow header' => ['cors', ['allow_headers' => ["X-A\n"]] + CORS, 'validation_failed'],
    'cors expose header' => ['cors', ['expose_headers' => ["X-A\n"]] + CORS, 'validation_failed'],
    'ip cidr' => ['ip', ['allow' => ["10.0.0.0/8\n"], 'deny' => []], 'validation_failed'],
]);

it('treats policies of other environments and tenants like unknown IDs (T-API-02)', function () {
    $routes = DemoTenants::gateway('acme')['routes'];
    $staging = makePolicy('rate_limit', RATE_IP, 'Staging limit', 'staging');

    $first = as_('acme', 'editor')->patch('/api/v1/routes/'.$routes[0]['id'], ['policy_ids' => [$staging], 'version' => 1])->assertStatus(422);
    $second = as_('acme', 'editor')->patch('/api/v1/routes/'.$routes[0]['id'], ['policy_ids' => ['01938f4e-1a00-7000-8000-0000000000ff'], 'version' => 1])->assertStatus(422);

    expect($first->json('error.fields.policy_ids'))->toBe($second->json('error.fields.policy_ids'));
    as_('globex', 'owner')->get('/api/v1/policies/'.$staging)->assertNotFound();
});

it('enforces the per-environment limit of 100 policies', function () {
    $template = GatewayPolicy::query()->findOrFail(makePolicy('rate_limit', RATE_IP, 'First'));
    for ($i = 1; $i < 100; $i++) {
        GatewayPolicy::query()->create(['organization_id' => $template->organization_id, 'environment_id' => $template->environment_id, 'type' => 'rate_limit', 'name' => "p{$i}", 'config' => $template->config]);
    }

    as_('acme', 'editor')->post(policiesUrl(), ['name' => 'Too many', 'type' => 'rate_limit', 'config' => RATE_IP])
        ->assertStatus(422)->assertJsonPath('error.code', 'limit_exceeded')->assertJsonPath('error.details.limit', 'policies')->assertJsonPath('error.details.max', 100);
});
