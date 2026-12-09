<?php

use App\Domain\ApiKeys\ApiKeySync;
use App\Domain\Gateway\Reconciler\ConfigFiles;
use App\Domain\Webhooks\WebhookRecordStore;
use App\Domain\Webhooks\WebhookSecretRecord;
use App\Domain\Webhooks\WebhookSecretSync;
use App\Domain\Webhooks\WebhookSecretWriter;
use App\Jobs\SyncWebhookSecretRecord;
use App\Models\AuditLog;
use App\Models\ConfigurationVersion;
use App\Models\GatewayPolicy;
use App\Models\User;
use App\Models\WebhookSecret;
use App\Support\Database\RuntimeRolePrivileges;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoTenants;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ApiKeys\RuntimeRedis;
use Tests\Support\Tenants;

/*
| Webhook signature policies and signing secrets (API.md §16, DOMAIN_MODEL §8,
| GATEWAY_CONTRACT §16.5): WH-06 (backend), WH-07, WH-09, WH-10, WH-11 (publish path).
| Redis assertions use the real prefix-less runtime connection (database 14) and open the
| sealed secrets with the test key from phpunit.xml.
*/

beforeEach(function () {
    tenants();
    RuntimeRedis::flush();
});

afterEach(fn () => RuntimeRedis::flush());

const WH_GITHUB = ['provider' => 'github', 'tolerance_seconds' => null, 'max_body_bytes' => 1048576];
const WH_STRIPE = ['provider' => 'stripe', 'tolerance_seconds' => 300, 'max_body_bytes' => 65536];
const WH_SLACK = ['provider' => 'slack', 'tolerance_seconds' => 300, 'max_body_bytes' => 65536];
const WH_STANDARD = ['provider' => 'standard_webhooks', 'tolerance_seconds' => 600, 'max_body_bytes' => 4194304];

function whPolicies(string $env = 'dev', string $tenant = 'acme'): string
{
    return '/api/v1/environments/'.Tenants::environment($tenant, $env).'/policies';
}

function whPolicy(array $config = WH_GITHUB, string $env = 'dev', ?string $name = null): string
{
    return as_('acme', 'editor')->post(whPolicies($env), ['name' => $name ?? 'Hooks '.uniqid(), 'type' => 'webhook_signature', 'config' => $config])
        ->assertCreated()->json('data.id');
}

/**
 * @return TestResponse<Response>
 */
function whAdd(string $policyId, array $body = ['generate' => true], string $role = 'editor'): TestResponse
{
    return as_('acme', $role)->post("/api/v1/policies/{$policyId}/webhook-secrets", $body);
}

function whRecordKey(string $policyId, string $env = 'dev'): string
{
    return 'whsec:'.Tenants::environment('acme', $env).':'.$policyId;
}

/**
 * The Redis record with each sealed secret opened (AES-256-GCM, AAD per §16.5).
 *
 * @return array{raw: string, doc: array<string, mixed>, plain: array<string, string>}|null
 */
function whRecord(string $policyId, string $env = 'dev'): ?array
{
    $raw = RuntimeRedis::get(whRecordKey($policyId, $env));

    if ($raw === null) {
        return null;
    }

    $doc = json_decode($raw, true);
    $key = (string) hex2bin((string) config('apishield.webhooks.secret_key'));
    $plain = [];

    foreach ($doc['secrets'] as $secret) {
        $bytes = (string) base64_decode($secret['key'], true);
        $aad = 'apishield:whsec:v1:'.$doc['env'].':'.$doc['policy'].':'.$secret['id'];
        $plain[$secret['id']] = (string) openssl_decrypt(substr($bytes, 12, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($bytes, 0, 12), substr($bytes, -16), $aad);
    }

    return ['raw' => $raw, 'doc' => $doc, 'plain' => $plain];
}

function whFingerprint(string $secret): string
{
    return substr(hash_hmac('sha256', 'fingerprint:'.$secret, (string) hex2bin((string) config('apishield.webhooks.secret_key'))), 0, 8);
}

// ---------------------------------------------------------------- WH-10: policy config

it('WH-10 creates webhook_signature policies with canonical configs and active_secret_count', function () {
    $client = as_('acme', 'editor');

    foreach ([WH_GITHUB, WH_STRIPE, WH_SLACK, WH_STANDARD] as $config) {
        $response = $client->post(whPolicies(), ['name' => 'Hooks '.$config['provider'], 'type' => 'webhook_signature', 'config' => $config])
            ->assertCreated()
            ->assertJsonPath('data.type', 'webhook_signature')
            ->assertJsonPath('data.active_secret_count', 0)
            ->assertJsonPath('data.route_count', 0);
        expect($response->json('data.config'))->toBe(['max_body_bytes' => $config['max_body_bytes'], 'provider' => $config['provider'], 'tolerance_seconds' => $config['tolerance_seconds']]);
    }

    expect(AuditLog::query()->where('action', 'policy.created')->count())->toBe(4);

    $list = as_('acme', 'viewer')->get(whPolicies(), ['type' => 'webhook_signature'])->assertOk()->assertJsonCount(4, 'data');
    expect(collect($list->json('data'))->pluck('active_secret_count')->unique()->all())->toBe([0]);

    // Other types never carry the count.
    $other = as_('acme', 'viewer')->get(whPolicies(), ['type' => 'rate_limit'])->assertOk();
    expect($other->json('data'))->not->toBeEmpty()
        ->and(collect($other->json('data'))->every(fn (array $p) => ! array_key_exists('active_secret_count', $p)))->toBeTrue();
});

it('WH-10 validates provider, tolerance and max_body_bytes', function (array $config, string $field) {
    as_('acme', 'editor')->post(whPolicies(), ['name' => 'Bad', 'type' => 'webhook_signature', 'config' => $config])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonStructure(['error' => ['fields' => [$field]]]);
})->with([
    'github with a tolerance' => [['tolerance_seconds' => 300] + WH_GITHUB, 'config.tolerance_seconds'],
    'stripe without a tolerance' => [['tolerance_seconds' => null] + WH_STRIPE, 'config.tolerance_seconds'],
    'tolerance 29' => [['tolerance_seconds' => 29] + WH_SLACK, 'config.tolerance_seconds'],
    'tolerance 3601' => [['tolerance_seconds' => 3601] + WH_SLACK, 'config.tolerance_seconds'],
    'tolerance as a string' => [['tolerance_seconds' => '300'] + WH_SLACK, 'config.tolerance_seconds'],
    'max_body_bytes 1023' => [['max_body_bytes' => 1023] + WH_GITHUB, 'config.max_body_bytes'],
    'max_body_bytes 4194305' => [['max_body_bytes' => 4194305] + WH_GITHUB, 'config.max_body_bytes'],
    'unknown provider' => [['provider' => 'generic'] + WH_STRIPE, 'config.provider'],
    'unknown member' => [WH_GITHUB + ['header' => 'X-Signature'], 'config.header'],
    'missing member' => [['provider' => 'github', 'tolerance_seconds' => null], 'config.max_body_bytes'],
]);

it('WH-10 provider is immutable on update; tolerance and body limit can change', function () {
    $id = whPolicy(WH_STRIPE);
    $client = as_('acme', 'editor');

    $client->patch("/api/v1/policies/{$id}", ['config' => ['provider' => 'slack'] + WH_STRIPE, 'version' => 1])
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonStructure(['error' => ['fields' => ['config.provider']]]);

    $client->patch("/api/v1/policies/{$id}", ['config' => ['tolerance_seconds' => 120, 'max_body_bytes' => 2048] + WH_STRIPE, 'version' => 1])
        ->assertOk()
        ->assertJsonPath('data.config', ['max_body_bytes' => 2048, 'provider' => 'stripe', 'tolerance_seconds' => 120])
        ->assertJsonPath('data.version', 2)
        ->assertJsonPath('data.active_secret_count', 0);

    expect(GatewayPolicy::query()->findOrFail($id)->config['provider'])->toBe('stripe');
});

it('WH-10 a route takes at most one webhook_signature policy (policy_type_conflict)', function () {
    $a = whPolicy(WH_GITHUB);
    $b = whPolicy(WH_STRIPE);
    $route = DemoTenants::gateway('acme')['routes'][2]['id'];

    as_('acme', 'editor')->patch("/api/v1/routes/{$route}", ['policy_ids' => [$a, $b], 'version' => 1])
        ->assertStatus(422)->assertJsonPath('error.code', 'policy_type_conflict');
    // Any auth and any methods are fine.
    as_('acme', 'editor')->patch("/api/v1/routes/{$route}", ['policy_ids' => [$a], 'auth' => 'api_key', 'version' => 1])->assertOk();
});

// ---------------------------------------------------------------- secrets: create / list

it('WH-10 a generated github secret is returned once (no-store), stored encrypted and synced sealed to Redis', function () {
    $policy = whPolicy(WH_GITHUB);
    $response = whAdd($policy)->assertCreated()
        ->assertHeader('Cache-Control', 'no-store')
        ->assertHeader('Location', "/api/v1/policies/{$policy}/webhook-secrets")
        ->assertJsonPath('meta.propagation', 'synced')
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.source', 'generated')
        ->assertJsonPath('data.policy_id', $policy)
        ->assertJsonPath('data.expires_at', null)
        ->assertJsonPath('data.created_by.id', Tenants::user('acme', 'editor'));

    $secret = (string) $response->json('data.secret');
    $id = (string) $response->json('data.id');
    expect($secret)->toMatch('/\A[0-9a-f]{64}\z/')
        ->and($response->json('data.fingerprint'))->toBe(whFingerprint($secret));

    // Encrypted at rest with APP_KEY (encrypted cast); the column never holds the value.
    $raw = (string) DB::table('webhook_secrets')->where('id', $id)->value('ciphertext');
    expect($raw)->not->toContain($secret)
        ->and(WebhookSecret::query()->findOrFail($id)->ciphertext)->toBe($secret)
        ->and(WebhookSecret::query()->findOrFail($id)->toArray())->not->toHaveKey('ciphertext');

    // Exact record shape (§16.5): canonical member order, sealed key, no expiry.
    $record = whRecord($policy);
    $env = Tenants::environment('acme', 'dev');
    expect(RuntimeRedis::keys())->toBe([whRecordKey($policy)])
        ->and(RuntimeRedis::ttl(whRecordKey($policy)))->toBe(-1)
        ->and(array_keys($record['doc']))->toBe(['env', 'policy', 'provider', 'secrets', 'v'])
        ->and($record['doc']['env'])->toBe($env)
        ->and($record['doc']['policy'])->toBe($policy)
        ->and($record['doc']['provider'])->toBe('github')
        ->and($record['doc']['v'])->toBe(1)
        ->and(array_keys($record['doc']['secrets'][0]))->toBe(['id', 'key', 'not_after'])
        ->and($record['doc']['secrets'][0]['not_after'])->toBeNull()
        ->and($record['plain'])->toBe([$id => $secret])
        ->and($record['raw'])->not->toContain($secret)
        ->and($record['raw'])->toBe(json_encode($record['doc'], JSON_UNESCAPED_SLASHES));

    $audit = AuditLog::query()->where('action', 'webhook_secret.created')->sole();
    expect($audit->resource_type)->toBe('webhook_secret')
        ->and($audit->resource_id)->toBe($id)
        ->and(collect($audit->after)->sortKeys()->all())->toBe(['expires_at' => null, 'fingerprint' => whFingerprint($secret), 'id' => $id, 'policy_id' => $policy, 'previous_expires_at' => null, 'previous_secret_id' => null, 'source' => 'generated']);

    as_('acme', 'viewer')->get("/api/v1/policies/{$policy}")->assertOk()->assertJsonPath('data.active_secret_count', 1);
});

it('WH-10 a pasted secret is never echoed; generate is refused for stripe and slack', function () {
    $stripe = whPolicy(WH_STRIPE);
    $pasted = 'whsec_'.str_repeat('Zx9', 12);

    $response = whAdd($stripe, ['secret' => $pasted])->assertCreated()
        ->assertJsonPath('data.source', 'provided')
        ->assertJsonPath('data.fingerprint', whFingerprint($pasted));
    expect($response->json('data'))->not->toHaveKey('secret')
        ->and($response->getContent())->not->toContain($pasted)
        ->and(whRecord($stripe)['plain'])->toBe([$response->json('data.id') => $pasted])
        ->and(whRecord($stripe)['doc']['provider'])->toBe('stripe');

    foreach ([$stripe, whPolicy(WH_SLACK)] as $policy) {
        whAdd($policy, ['generate' => true])->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed')
            ->assertJsonStructure(['error' => ['fields' => ['generate']]]);
    }

    $standard = whPolicy(WH_STANDARD);
    $generated = (string) whAdd($standard)->assertCreated()->json('data.secret');
    expect($generated)->toStartWith('whsec_')
        ->and(strlen((string) base64_decode(substr($generated, 6), true)))->toBe(32);
});

it('WH-10 request rules: exactly one of secret/generate, formats per provider, previous_expires_at range', function (array $body, string $field, array $config) {
    $policy = whPolicy($config);
    $response = whAdd($policy, $body)->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonStructure(['error' => ['fields' => [$field]]]);

    if (isset($body['secret']) && is_string($body['secret'])) {
        expect($response->getContent())->not->toContain($body['secret']);
    }

    expect(WebhookSecret::query()->count())->toBe(0)->and(RuntimeRedis::keys())->toBe([]);
})->with([
    'neither' => [[], 'secret', WH_GITHUB],
    'both' => [['secret' => str_repeat('a', 32), 'generate' => true], 'generate', WH_GITHUB],
    'generate false' => [['generate' => false], 'generate', WH_GITHUB],
    'unknown member' => [['generate' => true, 'name' => 'x'], 'name', WH_GITHUB],
    'too short' => [['secret' => 'short-secret'], 'secret', WH_GITHUB],
    'whitespace' => [['secret' => '  '.str_repeat('a', 20).'  '], 'secret', WH_GITHUB],
    'stripe without whsec_' => [['secret' => str_repeat('b', 32)], 'secret', WH_STRIPE],
    'standard bad base64' => [['secret' => 'whsec_not*base64*at*all*here'], 'secret', WH_STANDARD],
    'standard too few bytes' => [['secret' => 'whsec_'.base64_encode(str_repeat('k', 16))], 'secret', WH_STANDARD],
    'previous_expires_at too soon' => [['generate' => true, 'previous_expires_at' => CarbonImmutable::now()->addSeconds(30)->toIso8601ZuluString()], 'previous_expires_at', WH_GITHUB],
    'previous_expires_at beyond 7 days' => [['generate' => true, 'previous_expires_at' => CarbonImmutable::now()->addDays(8)->toIso8601ZuluString()], 'previous_expires_at', WH_GITHUB],
    'previous_expires_at not RFC 3339' => [['generate' => true, 'previous_expires_at' => 'tomorrow'], 'previous_expires_at', WH_GITHUB],
]);

it('lists secrets newest first with a status filter and cursor pagination, metadata only', function () {
    $policy = whPolicy(WH_GITHUB);
    $first = whAdd($policy)->assertCreated();
    $this->travel(1)->seconds();
    $second = whAdd($policy, ['generate' => true, 'previous_expires_at' => CarbonImmutable::now()->addDay()->toIso8601ZuluString()])->assertCreated();
    $this->travel(1)->seconds();
    $third = whAdd($policy)->assertCreated(); // revokes the second (current), keeps the first in grace
    $thirdAudit = AuditLog::query()->where('action', 'webhook_secret.created')->where('resource_id', $third->json('data.id'))->sole();
    expect($thirdAudit->after)->toMatchArray(['previous_secret_id' => null, 'previous_expires_at' => null]);

    $client = as_('acme', 'viewer');
    $all = $client->get("/api/v1/policies/{$policy}/webhook-secrets")->assertOk();
    expect($all->json('data.*.id'))->toBe([$third->json('data.id'), $second->json('data.id'), $first->json('data.id')])
        ->and($all->json('data.*.status'))->toBe(['active', 'revoked', 'active'])
        ->and($all->json('data.1.revoked_reason'))->toBe('rotated')
        ->and($all->getContent())->not->toContain($first->json('data.secret'))
        ->and($all->getContent())->not->toContain('"secret"')
        ->and($all->getContent())->not->toContain('ciphertext');

    $client->get("/api/v1/policies/{$policy}/webhook-secrets", ['status' => 'revoked'])->assertOk()->assertJsonCount(1, 'data');
    $client->get("/api/v1/policies/{$policy}/webhook-secrets", ['status' => 'active'])->assertOk()->assertJsonCount(2, 'data');
    $client->get("/api/v1/policies/{$policy}/webhook-secrets", ['status' => 'unknown'])->assertStatus(422);

    $page = $client->get("/api/v1/policies/{$policy}/webhook-secrets", ['limit' => 2])->assertOk()->assertJsonCount(2, 'data');
    $next = $client->get("/api/v1/policies/{$policy}/webhook-secrets", ['limit' => 2, 'cursor' => $page->json('meta.next_cursor')])->assertOk();
    expect($next->json('data.*.id'))->toBe([$first->json('data.id')]);
});

// ---------------------------------------------------------------- WH-06 (backend): rotation and revoke

it('WH-06 rotation with a grace period keeps both secrets in the record until previous_expires_at', function () {
    $policy = whPolicy(WH_STANDARD);
    $old = whAdd($policy)->assertCreated();
    $graceEnd = CarbonImmutable::now()->addHours(2)->startOfSecond();

    $new = whAdd($policy, ['generate' => true, 'previous_expires_at' => $graceEnd->toIso8601ZuluString()])->assertCreated()
        ->assertJsonPath('meta.propagation', 'synced');

    $record = whRecord($policy);
    $ids = [$old->json('data.id'), $new->json('data.id')];
    sort($ids);
    expect(array_column($record['doc']['secrets'], 'id'))->toBe($ids)
        ->and(collect($record['doc']['secrets'])->pluck('not_after', 'id')->all())->toBe([
            $old->json('data.id') => $graceEnd->getTimestamp(),
            $new->json('data.id') => null,
        ] + [])
        ->and($record['plain'][$old->json('data.id')])->toBe($old->json('data.secret'))
        ->and($record['plain'][$new->json('data.id')])->toBe($new->json('data.secret'));

    expect(WebhookSecret::query()->findOrFail($old->json('data.id'))->expires_at?->getTimestamp())->toBe($graceEnd->getTimestamp())
        ->and(AuditLog::query()->where('action', 'webhook_secret.revoked')->count())->toBe(0);

    // The created audit row names the previous secret kept for the grace period; without a
    // grace period (the first create, or a rotation that revokes) both members are null.
    $created = AuditLog::query()->where('action', 'webhook_secret.created')->get()->keyBy('resource_id');
    expect($created[$new->json('data.id')]->after)->toMatchArray([
        'previous_secret_id' => $old->json('data.id'),
        'previous_expires_at' => $graceEnd->utc()->format('Y-m-d\\TH:i:s.v\\Z'),
    ])->and($created[$old->json('data.id')]->after)->toMatchArray(['previous_secret_id' => null, 'previous_expires_at' => null]);
    as_('acme', 'viewer')->get("/api/v1/policies/{$policy}")->assertJsonPath('data.active_secret_count', 2);

    // A third active secret is refused and nothing is written (DOMAIN_MODEL §8.2).
    $before = [WebhookSecret::query()->count(), AuditLog::query()->where('resource_type', 'webhook_secret')->count(), RuntimeRedis::get(whRecordKey($policy))];
    whAdd($policy, ['generate' => true, 'previous_expires_at' => $graceEnd->toIso8601ZuluString()])
        ->assertStatus(422)->assertJsonPath('error.code', 'limit_exceeded')
        ->assertJsonPath('error.details', ['limit' => 'webhook_secrets', 'max' => 2]);
    expect([WebhookSecret::query()->count(), AuditLog::query()->where('resource_type', 'webhook_secret')->count(), RuntimeRedis::get(whRecordKey($policy))])->toBe($before);

    // After the grace period the old secret is expired: the resync drops it from the record.
    $this->travelTo($graceEnd->addSecond());
    expect(Artisan::call('webhook-secrets:resync'))->toBe(0);
    expect(array_column(whRecord($policy)['doc']['secrets'], 'id'))->toBe([$new->json('data.id')]);
    as_('acme', 'viewer')->get("/api/v1/policies/{$policy}/webhook-secrets", ['status' => 'expired'])
        ->assertOk()->assertJsonPath('data.0.id', $old->json('data.id'));
    as_('acme', 'viewer')->get("/api/v1/policies/{$policy}")->assertJsonPath('data.active_secret_count', 1);
});

it('WH-06 rotation without a grace period revokes the current secret (rotated) and rewrites the record', function () {
    $policy = whPolicy(WH_GITHUB);
    $old = whAdd($policy)->assertCreated();
    $new = whAdd($policy)->assertCreated();

    expect(whRecord($policy)['plain'])->toBe([$new->json('data.id') => $new->json('data.secret')]);

    $old = WebhookSecret::query()->findOrFail($old->json('data.id'));
    expect($old->status())->toBe('revoked')->and($old->revoked_reason)->toBe('rotated');

    $revoked = AuditLog::query()->where('action', 'webhook_secret.revoked')->sole();
    expect(collect($revoked->after)->sortKeys()->all())->toBe(['fingerprint' => $old->fingerprint, 'id' => $old->id, 'policy_id' => $policy, 'revoked_reason' => 'rotated']);
});

it('WH-06 revoke updates the record without a publish; it is idempotent and audited once', function () {
    $policy = whPolicy(WH_GITHUB);
    $old = whAdd($policy)->assertCreated();
    $new = whAdd($policy, ['generate' => true, 'previous_expires_at' => CarbonImmutable::now()->addDay()->toIso8601ZuluString()])->assertCreated();
    $client = as_('acme', 'editor');

    $first = $client->post('/api/v1/webhook-secrets/'.$old->json('data.id').'/revoke')->assertOk()
        ->assertHeader('Cache-Control', 'no-store')
        ->assertJsonPath('data.status', 'revoked')
        ->assertJsonPath('data.revoked_reason', 'user')
        ->assertJsonPath('meta.propagation', 'synced');
    expect(whRecord($policy)['plain'])->toBe([$new->json('data.id') => $new->json('data.secret')]);

    $second = $client->post('/api/v1/webhook-secrets/'.$old->json('data.id').'/revoke')->assertOk();
    expect($second->json('data'))->toBe($first->json('data'))
        ->and(AuditLog::query()->where('action', 'webhook_secret.revoked')->count())->toBe(1);

    // Revoking the last active secret deletes the record (every delivery is then 401).
    $client->post('/api/v1/webhook-secrets/'.$new->json('data.id').'/revoke')->assertOk();
    expect(RuntimeRedis::keys())->toBe([])
        ->and(ConfigurationVersion::query()->where('environment_id', Tenants::environment('acme', 'dev'))->count())->toBe(0);
    as_('acme', 'viewer')->get("/api/v1/policies/{$policy}")->assertJsonPath('data.active_secret_count', 0);
});

it('revoking an expired secret returns it unchanged and writes no audit row', function () {
    $policy = whPolicy(WH_GITHUB);
    $old = whAdd($policy)->assertCreated();
    whAdd($policy, ['generate' => true, 'previous_expires_at' => CarbonImmutable::now()->addMinutes(5)->toIso8601ZuluString()])->assertCreated();
    $this->travel(6)->minutes();

    $response = as_('acme', 'editor')->post('/api/v1/webhook-secrets/'.$old->json('data.id').'/revoke')->assertOk()
        ->assertJsonPath('data.status', 'expired')
        ->assertJsonPath('data.revoked_at', null);
    expect(AuditLog::query()->where('action', 'webhook_secret.revoked')->count())->toBe(0)
        ->and(count(whRecord($policy)['doc']['secrets']))->toBe(1)
        ->and($response->json('data.revoked_reason'))->toBeNull();
});

it('a rolled-back secret write leaves the database and Redis unchanged', function () {
    $policy = whPolicy(WH_GITHUB);
    $secret = whAdd($policy)->assertCreated();
    $before = RuntimeRedis::get(whRecordKey($policy));
    $editor = User::query()->findOrFail(Tenants::user('acme', 'editor'));

    try {
        DB::transaction(function () use ($editor, $secret): void {
            app(WebhookSecretWriter::class)->revoke($editor, WebhookSecret::query()->findOrFail($secret->json('data.id')));

            throw new RuntimeException('abort');
        });
    } catch (RuntimeException) {
    }

    expect(WebhookSecret::query()->findOrFail($secret->json('data.id'))->revoked_at)->toBeNull()
        ->and(RuntimeRedis::get(whRecordKey($policy)))->toBe($before)
        ->and(AuditLog::query()->where('action', 'webhook_secret.revoked')->count())->toBe(0);
});

it('reports pending propagation and queues SyncWebhookSecretRecord when the synchronous Redis write fails', function () {
    $policy = whPolicy(WH_GITHUB);
    Queue::fake([SyncWebhookSecretRecord::class]);
    app()->instance(WebhookRecordStore::class, new class implements WebhookRecordStore
    {
        public function put(WebhookSecretRecord $record): void
        {
            throw new RuntimeException('redis down');
        }

        public function delete(string $key): void
        {
            throw new RuntimeException('redis down');
        }

        public function keys(): iterable
        {
            throw new RuntimeException('redis down');
        }
    });

    $response = whAdd($policy)->assertCreated()->assertJsonPath('meta.propagation', 'pending');
    Queue::assertPushed(SyncWebhookSecretRecord::class, fn (SyncWebhookSecretRecord $job) => $job->policyId === $policy);
    expect(RuntimeRedis::keys())->toBe([]);

    // Redis is back: the job rebuilds the record from the database.
    app()->forgetInstance(WebhookRecordStore::class);
    app()->forgetInstance(WebhookSecretSync::class);
    (new SyncWebhookSecretRecord($policy))->handle(app(WebhookSecretSync::class));
    expect(whRecord($policy)['plain'])->toBe([$response->json('data.id') => $response->json('data.secret')]);

    $job = new SyncWebhookSecretRecord($policy);
    expect($job->tries)->toBe(10)->and($job->timeout)->toBe(10)->and($job->backoff())->toBe([1, 2, 5, 10, 30, 60, 60, 60, 60, 60])
        ->and(ApiKeySync::PENDING)->toBe('pending');
});

it('webhook-secrets:resync rewrites desired records and deletes stale or injected whsec:* keys only', function () {
    $policy = whPolicy(WH_GITHUB);
    $active = whAdd($policy)->assertCreated();
    $gone = whPolicy(WH_SLACK);
    whAdd($gone, ['secret' => str_repeat('s', 32)])->assertCreated();
    $goneSecret = WebhookSecret::query()->where('policy_id', $gone)->sole();
    as_('acme', 'editor')->post("/api/v1/webhook-secrets/{$goneSecret->id}/revoke")->assertOk();

    // A lost write, a stale record for a policy without secrets, an injected record, and an
    // API key record that must be left alone.
    RuntimeRedis::connection()->executeRaw(['DEL', whRecordKey($policy)]);
    RuntimeRedis::set(whRecordKey($gone), '{"forged":true}');
    RuntimeRedis::set('whsec:00000000-0000-7000-8000-000000000000:00000000-0000-7000-8000-000000000001', '{}');
    RuntimeRedis::set('apikey:00000000-0000-7000-8000-000000000000:ZZZZZZZZ', '{}');

    expect(Artisan::call('webhook-secrets:resync'))->toBe(0)
        ->and(Artisan::output())->toContain('written: 1, stale records deleted: 2');

    expect(RuntimeRedis::keys())->toBe(['apikey:00000000-0000-7000-8000-000000000000:ZZZZZZZZ', whRecordKey($policy)])
        ->and(whRecord($policy)['plain'])->toBe([$active->json('data.id') => $active->json('data.secret')]);
});

it('deleting a webhook policy revokes its active secrets (policy_deleted), audits each and deletes the record', function () {
    $policy = whPolicy(WH_GITHUB);
    whAdd($policy)->assertCreated();
    whAdd($policy, ['generate' => true, 'previous_expires_at' => CarbonImmutable::now()->addDay()->toIso8601ZuluString()])->assertCreated();
    $route = DemoTenants::gateway('acme')['routes'][2]['id'];
    $client = as_('acme', 'editor');

    // Attached: refused, nothing revoked.
    $client->patch("/api/v1/routes/{$route}", ['policy_ids' => [$policy], 'version' => 1])->assertOk();
    $client->delete("/api/v1/policies/{$policy}")->assertStatus(409)->assertJsonPath('error.code', 'resource_in_use');
    expect(WebhookSecret::query()->where('policy_id', $policy)->active()->count())->toBe(2);

    $client->patch("/api/v1/routes/{$route}", ['policy_ids' => [], 'version' => 2])->assertOk();
    $client->delete("/api/v1/policies/{$policy}")->assertNoContent();

    expect(WebhookSecret::query()->where('policy_id', $policy)->pluck('revoked_reason')->unique()->all())->toBe(['policy_deleted'])
        ->and(AuditLog::query()->where('action', 'webhook_secret.revoked')->count())->toBe(2)
        ->and(AuditLog::query()->where('action', 'policy.deleted')->count())->toBe(1)
        ->and(RuntimeRedis::keys())->toBe([]);

    $client->get("/api/v1/policies/{$policy}/webhook-secrets")->assertNotFound();
});

it('deleting an environment deletes its webhook secret records after commit', function () {
    $policy = whPolicy(WH_GITHUB, 'staging');
    whAdd($policy)->assertCreated();
    expect(RuntimeRedis::keys())->toBe([whRecordKey($policy, 'staging')]);

    as_('acme', 'owner')->delete('/api/v1/environments/'.Tenants::environment('acme', 'staging'))->assertNoContent();

    expect(RuntimeRedis::keys())->toBe([]);
    expect(Artisan::call('webhook-secrets:resync'))->toBe(0);
    expect(RuntimeRedis::keys())->toBe([]);
});

// ---------------------------------------------------------------- WH-09: isolation, RBAC, throttle

it('WH-09 tenant isolation: other tenants and policies of another type are 404', function () {
    $policy = whPolicy(WH_GITHUB);
    $secret = whAdd($policy)->assertCreated()->json('data.id');
    $globex = as_('globex', 'owner');

    $globex->get("/api/v1/policies/{$policy}/webhook-secrets")->assertNotFound();
    $globex->post("/api/v1/policies/{$policy}/webhook-secrets", ['generate' => true])->assertNotFound();
    $globex->post("/api/v1/webhook-secrets/{$secret}/revoke")->assertNotFound();
    expect(WebhookSecret::query()->findOrFail($secret)->revoked_at)->toBeNull()
        ->and(WebhookSecret::query()->count())->toBe(1);

    // A rate_limit policy has no secrets, whatever the role.
    $limit = GatewayPolicy::query()->where('environment_id', Tenants::environment('acme', 'dev'))->where('type', 'rate_limit')->firstOrFail()->id;
    as_('acme', 'viewer')->get("/api/v1/policies/{$limit}/webhook-secrets")->assertNotFound();
    as_('acme', 'viewer')->post("/api/v1/policies/{$limit}/webhook-secrets", ['generate' => true])->assertNotFound();
    as_('acme', 'owner')->post("/api/v1/policies/{$limit}/webhook-secrets", ['generate' => true])->assertNotFound();

    // Malformed and unknown ids.
    as_('acme', 'owner')->post('/api/v1/webhook-secrets/not-a-uuid/revoke')->assertNotFound();
    as_('acme', 'owner')->post('/api/v1/webhook-secrets/0190a1b2-0000-7000-8000-000000000003/revoke')->assertNotFound();
});

it('WH-09 RBAC: viewers read metadata, owner/admin/editor create and revoke', function () {
    $policy = whPolicy(WH_GITHUB);
    $secret = whAdd($policy)->assertCreated()->json('data.id');

    as_('acme', 'viewer')->get("/api/v1/policies/{$policy}/webhook-secrets")->assertOk()->assertJsonCount(1, 'data');
    as_('acme', 'viewer')->post("/api/v1/policies/{$policy}/webhook-secrets", ['generate' => true])->assertForbidden();
    as_('acme', 'viewer')->post("/api/v1/webhook-secrets/{$secret}/revoke")->assertForbidden();
    expect(WebhookSecret::query()->count())->toBe(1);

    foreach (['owner', 'admin'] as $role) {
        whAdd($policy, ['generate' => true], $role)->assertCreated();
    }
    as_('acme', 'admin')->post("/api/v1/webhook-secrets/{$secret}/revoke")->assertOk();
});

it('WH-09 secret create and revoke share the per-user credential budget with API keys (429)', function () {
    config(['apishield.api_key_issue_rate_limit_per_minute' => 3]);
    $policy = whPolicy(WH_GITHUB);
    $client = as_('acme', 'editor');

    $first = $client->post("/api/v1/policies/{$policy}/webhook-secrets", ['generate' => true])->assertCreated();
    $client->post('/api/v1/webhook-secrets/'.$first->json('data.id').'/revoke')->assertOk();
    $consumer = $client->post('/api/v1/environments/'.Tenants::environment('acme', 'dev').'/consumers', ['name' => 'Budget'])->assertCreated()->json('data.id');
    $client->post("/api/v1/consumers/{$consumer}/keys", ['name' => 'k'])->assertCreated();

    $limited = $client->post("/api/v1/policies/{$policy}/webhook-secrets", ['generate' => true])->assertStatus(429)->assertJsonPath('error.code', 'rate_limited');
    expect((int) $limited->headers->get('Retry-After'))->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(60);
    $client->post('/api/v1/webhook-secrets/'.$first->json('data.id').'/revoke')->assertStatus(429);

    // Another user has their own budget.
    whAdd($policy, ['generate' => true], 'admin')->assertCreated();
    expect(WebhookSecret::query()->count())->toBe(2);
});

// ---------------------------------------------------------------- WH-07 / WH-11: canary and publish path

it('WH-07 WH-11 a canary secret appears only in its own 201: never in responses, audit, snapshots, fragments, files, Redis or logs', function () {
    $logged = [];
    Log::listen(function ($event) use (&$logged): void {
        $logged[] = $event->message.' '.json_encode($event->context);
    });

    $canary = 'whsec_CANARY'.bin2hex(random_bytes(12));
    $stripe = whPolicy(WH_STRIPE, 'dev', 'Stripe hooks');
    $github = whPolicy(WH_GITHUB, 'dev', 'GitHub hooks');
    $pasted = whAdd($stripe, ['secret' => $canary])->assertCreated();
    $generatedResponse = whAdd($github)->assertCreated();
    $generated = (string) $generatedResponse->json('data.secret');
    $ids = [$pasted->json('data.id'), $generatedResponse->json('data.id')];
    $fingerprints = [$pasted->json('data.fingerprint'), $generatedResponse->json('data.fingerprint')];

    expect($pasted->getContent())->not->toContain($canary)
        ->and($generatedResponse->getContent())->toContain($generated);

    // Attach the stripe policy to the webhook route and the github policy to the REST route, publish.
    $gw = DemoTenants::gateway('acme');
    $client = as_('acme', 'editor');
    $client->patch('/api/v1/routes/'.$gw['routes'][2]['id'], ['policy_ids' => [$stripe], 'version' => 1])->assertOk();
    $client->patch('/api/v1/routes/'.$gw['routes'][0]['id'], ['policy_ids' => [$github], 'version' => 1])->assertOk();

    $validate = as_('acme', 'viewer')->post('/api/v1/environments/'.Tenants::environment('acme', 'dev').'/configurations/validate', [])
        ->assertOk()->assertJsonPath('data.valid', true);
    expect(collect($validate->json('data.diff.policies.added'))->pluck('id')->sort()->values()->all())->toBe(collect([$stripe, $github])->sort()->values()->all());

    $deployment = publishDraft('acme', 'dev');
    reconcile();
    expect($deployment->refresh()->state)->toBe('applied');
    $version = ConfigurationVersion::query()->findOrFail($deployment->configuration_version_id);

    // The snapshot carries the policy config and nothing about secrets.
    $specPolicies = collect($version->spec['policies'])->keyBy('id');
    // (jsonb does not keep key order; the canonical bytes are checked through the fragment.)
    $stripeSpec = $specPolicies[$stripe];
    ksort($stripeSpec['config']);
    expect($stripeSpec)->toEqual(['id' => $stripe, 'name' => 'Stripe hooks', 'type' => 'webhook_signature', 'config' => ['max_body_bytes' => 65536, 'provider' => 'stripe', 'tolerance_seconds' => 300]])
        ->and(array_keys($stripeSpec))->toEqualCanonicalizing(['id', 'name', 'type', 'config']);

    // WH-11 through the publish path: the `apishield.webhook_authz` entry (wh_* context and
    // the per-route body limit) in rds.json; the main ext_authz entry never carries either.
    $files = app(ConfigFiles::class);
    $routes = collect(json_decode((string) $files->read('rds'), true)['resources'][0]['virtual_hosts'])
        ->firstWhere('domains.0', 'dev.storefront.acme.localhost')['routes'];
    $hook = collect($routes)->firstWhere('name', 'rt_'.str_replace('-', '', $gw['routes'][2]['id']))['typed_per_filter_config'];
    $rest = collect($routes)->firstWhere('name', 'rt_'.str_replace('-', '', $gw['routes'][0]['id']))['typed_per_filter_config'];
    expect(array_key_first($hook))->toBe('apishield.webhook_authz')
        ->and($hook['apishield.webhook_authz'])->toBe([
            '@type' => 'type.googleapis.com/envoy.extensions.filters.http.ext_authz.v3.ExtAuthzPerRoute',
            'check_settings' => [
                'context_extensions' => [
                    'auth' => 'none', 'env' => Tenants::environment('acme', 'dev'), 'route' => $gw['routes'][2]['id'],
                    'wh_policy' => $stripe, 'wh_provider' => 'stripe', 'wh_tolerance_s' => '300',
                ],
                'with_request_body' => ['max_request_bytes' => 65536],
            ],
        ])
        ->and($rest['apishield.webhook_authz']['check_settings']['context_extensions'])->not->toHaveKey('wh_tolerance_s')
        ->and($rest['apishield.webhook_authz']['check_settings']['context_extensions']['wh_provider'])->toBe('github');

    foreach ([$hook, $rest] as $config) {
        $main = $config['envoy.filters.http.ext_authz'];
        expect($main['check_settings'] ?? [])->not->toHaveKey('with_request_body')
            ->and(collect(array_keys($main['check_settings']['context_extensions'] ?? []))->filter(fn ($key) => str_starts_with($key, 'wh_'))->all())->toBe([]);
    }

    // Every later API response a member can read.
    $owner = as_('acme', 'owner');
    $diff = $owner->get('/api/v1/configurations/'.$version->id.'/diff')->assertOk();
    $reads = [
        $owner->get("/api/v1/policies/{$stripe}/webhook-secrets"),
        $owner->get("/api/v1/policies/{$github}/webhook-secrets"),
        $owner->get("/api/v1/policies/{$stripe}"),
        $owner->get(whPolicies()),
        $owner->get('/api/v1/configurations/'.$version->id),
        $diff,
        $owner->get('/api/v1/organizations/'.Tenants::org('acme').'/audit-logs', ['limit' => 100]),
        $validate,
    ];
    foreach (AuditLog::query()->where('resource_type', 'webhook_secret')->pluck('id') as $auditId) {
        $reads[] = $owner->get('/api/v1/audit-logs/'.$auditId)->assertOk();
    }
    $reads[] = $owner->post('/api/v1/webhook-secrets/'.$pasted->json('data.id').'/revoke')->assertOk();

    $haystacks = [
        'responses' => implode("\n", array_map(fn (TestResponse $r) => (string) $r->assertSuccessful()->getContent(), $reads)),
        'audit rows' => json_encode(DB::table('audit_logs')->get()),
        'snapshots' => json_encode(DB::table('configuration_versions')->get(['spec', 'fragment', 'digest'])),
        'gateway files' => $files->read('cds').$files->read('rds').$files->read('jwt'),
        'logs' => implode("\n", $logged),
        'redis' => implode("\n", array_map(fn (string $k) => $k.' '.RuntimeRedis::get($k), RuntimeRedis::keys())),
        'secret rows' => json_encode(DB::table('webhook_secrets')->get()),
    ];

    foreach ($haystacks as $where => $haystack) {
        foreach ([$canary, $generated, base64_encode($canary), base64_encode($generated)] as $needle) {
            expect(str_contains($haystack, $needle))->toBeFalse("A webhook secret leaked into {$where}.");
        }
    }

    // Invariant 8: no secret id or fingerprint reaches a snapshot or a gateway file.
    foreach ([...$ids, ...$fingerprints] as $needle) {
        expect(str_contains($haystacks['snapshots'].$haystacks['gateway files'], $needle))->toBeFalse("Secret metadata {$needle} reached a snapshot or file.");
    }
});

// ---------------------------------------------------------------- migration

it('the Phase 6 migration rolls back only while no webhook_signature policy exists', function () {
    $migration = require database_path('migrations/2026_12_09_000600_create_webhook_secrets_table.php');
    $type = fn (string $table, string $column) => DB::selectOne('select character_maximum_length as n from information_schema.columns where table_name = ? and column_name = ?', [$table, $column])->n;

    expect($type('policies', 'type'))->toBe(32)->and($type('route_policies', 'policy_type'))->toBe(32);

    $policy = whPolicy(WH_GITHUB);
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'webhook_signature');
    expect(DB::selectOne("select to_regclass('webhook_secrets') as t")->t)->toBe('webhook_secrets');

    // Without webhook policies (rows deleted for the test only) the schema returns to Phase 5.
    DB::table('policies')->where('id', $policy)->delete();
    $migration->down();
    expect(DB::selectOne("select to_regclass('webhook_secrets') as t")->t)->toBeNull()
        ->and($type('policies', 'type'))->toBe(16)
        ->and($type('route_policies', 'policy_type'))->toBe(16);
    expect(fn () => DB::transaction(fn () => DB::table('policies')->insert([
        'id' => '0190a1b2-0000-7000-8000-0000000000aa', 'organization_id' => Tenants::org('acme'), 'environment_id' => Tenants::environment('acme', 'dev'),
        'type' => 'cors', 'name' => 'x', 'config' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ])))->not->toThrow(Throwable::class);

    $migration->up();
    expect(DB::selectOne("select to_regclass('webhook_secrets') as t")->t)->toBe('webhook_secrets')
        ->and($type('policies', 'type'))->toBe(32);

    // The CHECK constraints are back, with the new type.
    expect(fn () => DB::transaction(fn () => DB::table('policies')->insert([
        'id' => '0190a1b2-0000-7000-8000-0000000000ab', 'organization_id' => Tenants::org('acme'), 'environment_id' => Tenants::environment('acme', 'dev'),
        'type' => 'graphql', 'name' => 'y', 'config' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ])))->toThrow(QueryException::class);
});

it('webhook_secrets CHECK constraints reject malformed rows', function () {
    $policy = whPolicy(WH_GITHUB);
    $row = [
        'organization_id' => Tenants::org('acme'), 'environment_id' => Tenants::environment('acme', 'dev'), 'policy_id' => $policy,
        'ciphertext' => 'x', 'fingerprint' => 'abcdef01', 'source' => 'generated', 'created_at' => now(), 'updated_at' => now(),
    ];

    foreach ([
        ['fingerprint' => 'ABCDEF01'],
        ['source' => 'imported'],
        ['revoked_at' => now()],
        ['revoked_reason' => 'user'],
        ['revoked_at' => now(), 'revoked_reason' => 'expired'],
        ['environment_id' => Tenants::environment('acme', 'staging')],
    ] as $i => $override) {
        expect(fn () => DB::transaction(fn () => DB::table('webhook_secrets')->insert(['id' => sprintf('0190a1b2-0000-7000-8000-%012d', $i + 1)] + $override + $row)))
            ->toThrow(QueryException::class);
    }
});

it('webhook_secrets rows cannot be deleted or truncated (BEFORE DELETE trigger, as on api_keys)', function (string $sql) {
    $policy = whPolicy(WH_GITHUB);
    $id = whAdd($policy)->assertCreated()->json('data.id');

    DB::beginTransaction(); // savepoint: the failing statement must not poison the test transaction
    try {
        DB::statement(str_replace(':id', $id, $sql));
        $this->fail("Statement was not rejected: {$sql}");
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('42501')
            ->and($e->getMessage())->toContain('webhook_secrets rows cannot be deleted');
    } finally {
        DB::rollBack();
    }

    expect(WebhookSecret::query()->whereKey($id)->exists())->toBeTrue();
})->with([
    'delete one row' => "DELETE FROM webhook_secrets WHERE id = ':id'",
    'delete all' => 'DELETE FROM webhook_secrets',
    'truncate' => 'TRUNCATE webhook_secrets',
]);

it('the runtime role loses DELETE and TRUNCATE on webhook_secrets', function () {
    $role = 'apishield_test_probe_role';
    DB::statement("CREATE ROLE {$role} NOLOGIN"); // transactional: rolled back with the test
    DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE, TRUNCATE ON webhook_secrets TO {$role}");
    RuntimeRolePrivileges::revokeIfRoleExists(DB::connection(), $role, 'webhook_secrets');

    $privileges = collect(DB::select(
        "select privilege_type from information_schema.role_table_grants where table_name = 'webhook_secrets' and grantee = ?",
        [$role],
    ))->pluck('privilege_type')->sort()->values()->all();

    expect($privileges)->toBe(['INSERT', 'SELECT', 'UPDATE']);
});

// ---------------------------------------------------------------- route policy_ids: up to 4 (one of each type)

it('WH-11 a route can carry all four policy types at once (policy_ids max 4) and publishes', function () {
    $gw = DemoTenants::gateway('acme');
    $route = $gw['routes'][2]['id'];
    $client = as_('acme', 'editor');
    $make = fn (string $type, array $config): string => $client->post(whPolicies(), ['name' => ucfirst($type).' '.uniqid(), 'type' => $type, 'config' => $config])
        ->assertCreated()->json('data.id');
    $limit = $make('rate_limit', ['requests' => 10, 'window_seconds' => 1, 'key_by' => 'ip']);
    $ip = $make('ip', ['allow' => ['10.0.0.0/8'], 'deny' => []]);
    $cors = $make('cors', ['allow_origins' => ['https://app.example.com'], 'allow_methods' => ['POST'], 'allow_headers' => ['Content-Type'], 'expose_headers' => [], 'max_age_seconds' => 600, 'allow_credentials' => false]);
    $hook = whPolicy(WH_STRIPE);
    $all = [$limit, $ip, $cors, $hook];

    $client->patch('/api/v1/routes/'.$route, ['methods' => ['POST', 'OPTIONS'], 'auth' => 'api_key', 'policy_ids' => $all, 'version' => 1])
        ->assertOk()->assertJsonPath('data.policy_ids', collect($all)->sort()->values()->all());

    // A fifth entry is over the limit (422 on policy_ids) and changes nothing.
    $fifth = $make('rate_limit', ['requests' => 20, 'window_seconds' => 1, 'key_by' => 'ip']);
    $client->patch('/api/v1/routes/'.$route, ['policy_ids' => [...$all, $fifth], 'version' => 2])
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonStructure(['error' => ['fields' => ['policy_ids']]]);

    as_('acme', 'viewer')->post('/api/v1/environments/'.Tenants::environment('acme', 'dev').'/configurations/validate', [])
        ->assertOk()->assertJsonPath('data.valid', true);
    $deployment = publishDraft('acme', 'dev');
    reconcile();
    expect($deployment->refresh()->state)->toBe('applied');

    $routes = collect(json_decode((string) app(ConfigFiles::class)->read('rds'), true)['resources'][0]['virtual_hosts'])
        ->firstWhere('domains.0', 'dev.storefront.acme.localhost')['routes'];
    $config = collect($routes)->firstWhere('name', 'rt_'.str_replace('-', '', $route))['typed_per_filter_config'];

    expect(array_keys($config))->toBe(['apishield.webhook_authz', 'envoy.filters.http.cors', 'envoy.filters.http.ext_authz', 'envoy.filters.http.rbac'])
        ->and($config['envoy.filters.http.ext_authz']['check_settings']['context_extensions'])->toMatchArray(['auth' => 'api_key', 'rl_policy' => $limit])
        ->and($config['envoy.filters.http.ext_authz']['check_settings'])->not->toHaveKey('with_request_body')
        ->and($config['apishield.webhook_authz']['check_settings']['context_extensions'])->toMatchArray(['auth' => 'none', 'wh_policy' => $hook, 'wh_provider' => 'stripe']);
});
