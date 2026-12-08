<?php

use App\Domain\ApiKeys\ApiKeyGenerator;
use App\Domain\ApiKeys\ApiKeyRecord;
use App\Domain\ApiKeys\ApiKeySync;
use App\Domain\ApiKeys\ApiKeyWriter;
use App\Domain\ApiKeys\RuntimeKeyStore;
use App\Jobs\SyncApiKeyRecord;
use App\Models\ApiKey;
use App\Models\AuditLog;
use App\Models\Consumer;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiKeys\RuntimeRedis;
use Tests\Support\Tenants;

/*
| Consumers and API keys (API.md §14, GATEWAY_CONTRACT §13.5): KEY-02…05, KEY-07, KEY-11,
| KEY-12. Redis assertions use the real prefix-less runtime connection (database 14).
*/

beforeEach(function () {
    tenants();
    RuntimeRedis::flush();
});

afterEach(fn () => RuntimeRedis::flush());

function keyConsumer(string $env = 'dev', string $name = 'Mobile app'): string
{
    return as_('acme', 'editor')
        ->post('/api/v1/environments/'.Tenants::environment('acme', $env).'/consumers', ['name' => $name])
        ->assertCreated()
        ->json('data.id');
}

/**
 * @return array{id: string, secret: string, prefix: string, response: TestResponse}
 */
function issueKey(string $consumerId, array $body = ['name' => 'primary']): array
{
    $response = as_('acme', 'editor')->post("/api/v1/consumers/{$consumerId}/keys", $body)->assertCreated();

    return ['id' => $response->json('data.id'), 'secret' => $response->json('data.secret'), 'prefix' => $response->json('data.prefix'), 'response' => $response];
}

function recordKey(string $prefix, string $env = 'dev'): string
{
    return 'apikey:'.Tenants::environment('acme', $env).':'.$prefix;
}

it('KEY-03 KEY-12 creates a key: secret once, no-store, exact Redis record without a Laravel prefix', function () {
    $consumer = keyConsumer();
    $issued = issueKey($consumer);
    $response = $issued['response'];
    $env = Tenants::environment('acme', 'dev');

    $response->assertHeader('Cache-Control', 'no-store')
        ->assertHeader('Location', '/api/v1/keys/'.$issued['id'])
        ->assertJsonPath('meta.propagation', 'synced')
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.consumer_id', $consumer)
        ->assertJsonPath('data.created_by.id', Tenants::user('acme', 'editor'));

    $secret = $issued['secret'];
    $envTag = substr(str_replace('-', '', $env), -8);
    expect($secret)->toMatch(ApiKeyGenerator::FORMAT)
        ->and(strlen($secret))->toBe(65)
        ->and(substr($secret, 4, 8))->toBe($envTag)
        ->and(substr($secret, 13, 8))->toBe($issued['prefix'])
        ->and($response->json('data.masked_key'))->toBe("ask_{$envTag}_{$issued['prefix']}_…");

    $key = ApiKey::query()->findOrFail($issued['id']);
    expect($key->digest)->toBe(hash_hmac('sha256', $secret, (string) hex2bin((string) config('apishield.api_keys.pepper'))));

    // Byte-exact canonical record at the exact key; no EXAT without expires_at.
    expect(RuntimeRedis::keys())->toBe([recordKey($issued['prefix'])])
        ->and(RuntimeRedis::get(recordKey($issued['prefix'])))->toBe(
            '{"consumer_id":"'.$consumer.'","digest":"'.$key->digest.'","env":"'.$env.'","expires_at":null,"pepper_version":1,"revoked":false,"v":1}'
        )
        ->and(RuntimeRedis::ttl(recordKey($issued['prefix'])))->toBe(-1);

    // Later responses never carry the secret or the digest.
    $client = as_('acme', 'viewer');
    foreach ([$client->get('/api/v1/keys/'.$issued['id']), $client->get("/api/v1/consumers/{$consumer}/keys")] as $later) {
        $later->assertOk();
        expect($later->getContent())->not->toContain($secret)->not->toContain($key->digest)
            ->and($later->getContent())->not->toContain('"secret"');
    }

    $audit = AuditLog::query()->where('action', 'api_key.created')->sole();
    expect(collect($audit->after)->sortKeys()->all())->toBe(['consumer_id' => $consumer, 'expires_at' => null, 'name' => 'primary', 'prefix' => $issued['prefix']]);
});

it('KEY-12 writes EXAT exactly when the key expires', function () {
    $expires = CarbonImmutable::now()->addDays(3)->startOfSecond();
    $issued = issueKey(keyConsumer(), ['name' => 'temp', 'expires_at' => $expires->toIso8601ZuluString()]);

    $issued['response']->assertJsonPath('data.expires_at', $expires->utc()->format('Y-m-d\TH:i:s.v\Z'));
    $value = json_decode((string) RuntimeRedis::get(recordKey($issued['prefix'])), true);

    expect($value['expires_at'])->toBe($expires->getTimestamp())
        ->and(RuntimeRedis::expireTime(recordKey($issued['prefix'])))->toBe($expires->getTimestamp());
});

it('KEY-02 CFG-14 canary: the raw key is in no table, audit row, log line or later response; digests never reach snapshots', function () {
    $logged = [];
    Log::listen(function ($event) use (&$logged): void {
        $logged[] = $event->message.' '.json_encode($event->context);
    });

    $consumer = keyConsumer();
    $first = issueKey($consumer);
    $rotated = as_('acme', 'editor')->post('/api/v1/keys/'.$first['id'].'/rotate', [])->assertCreated();
    $second = $rotated->json('data.key.secret');
    publishDraft('acme', 'dev');

    // A failed sync logs: it must not contain the key either.
    RuntimeRedis::outage();
    Queue::fake([SyncApiKeyRecord::class]);
    $third = issueKey($consumer, ['name' => 'third'])['secret'];
    app()->forgetInstance(RuntimeKeyStore::class);

    $digests = ApiKey::query()->pluck('digest')->all();
    $tables = collect(DB::select("select tablename from pg_tables where schemaname = 'public'"))->pluck('tablename');
    $dump = '';
    foreach ($tables as $table) {
        $dump .= json_encode(DB::select("select row_to_json(t)::text as j from \"{$table}\" t"));
    }

    foreach ([$first['secret'], $second, $third] as $secret) {
        expect($dump)->not->toContain($secret)
            ->and(implode("\n", $logged))->not->toContain($secret)
            ->and(json_encode(RuntimeRedis::keys()))->not->toContain($secret);
    }

    // Digests live only in api_keys (and Redis), never in audit rows or configuration snapshots.
    $outsideKeys = '';
    foreach ($tables->reject(fn ($t) => $t === 'api_keys') as $table) {
        $outsideKeys .= json_encode(DB::select("select row_to_json(t)::text as j from \"{$table}\" t"));
    }
    foreach ($digests as $digest) {
        expect($outsideKeys)->not->toContain($digest);
    }
    expect($logged)->not->toBeEmpty();
});

it('KEY-04 rotates with immediate revocation: new key active, old key revoked and deleted from Redis', function () {
    $consumer = keyConsumer();
    $old = issueKey($consumer);

    $response = as_('acme', 'editor')->post('/api/v1/keys/'.$old['id'].'/rotate', ['name' => 'next'])
        ->assertCreated()
        ->assertHeader('Cache-Control', 'no-store')
        ->assertJsonPath('meta.propagation', 'synced')
        ->assertJsonPath('data.key.name', 'next')
        ->assertJsonPath('data.key.rotated_from_key_id', $old['id'])
        ->assertJsonPath('data.previous_key.status', 'revoked')
        ->assertJsonPath('data.previous_key.revoked_reason', 'rotated');

    $new = $response->json('data.key');
    expect($response->json('data.previous_key.rotated_to_key_id'))->toBe($new['id'])
        ->and($new['secret'])->toMatch(ApiKeyGenerator::FORMAT)
        ->and($response->json('data.previous_key'))->not->toHaveKey('secret')
        ->and(RuntimeRedis::keys())->toBe([recordKey($new['prefix'])]);

    $audit = AuditLog::query()->where('action', 'api_key.rotated')->sole();
    expect($audit->resource_id)->toBe($new['id'])
        ->and($audit->after)->toMatchArray(['rotated_from_key_id' => $old['id'], 'old_key_revoked' => true, 'prefix' => $new['prefix']]);
});

it('KEY-04 rotates with a grace period: the old key stays valid until old_key_expires_at (EXAT re-set)', function () {
    $consumer = keyConsumer();
    $old = issueKey($consumer);
    $grace = CarbonImmutable::now()->addHours(2)->startOfSecond();

    $response = as_('acme', 'editor')->post('/api/v1/keys/'.$old['id'].'/rotate', ['old_key_expires_at' => $grace->toIso8601ZuluString()])
        ->assertCreated()
        ->assertJsonPath('data.previous_key.status', 'active')
        ->assertJsonPath('data.previous_key.revoked_at', null)
        ->assertJsonPath('data.key.name', 'primary');

    expect(RuntimeRedis::keys())->toHaveCount(2)
        ->and(RuntimeRedis::expireTime(recordKey($old['prefix'])))->toBe($grace->getTimestamp())
        ->and(RuntimeRedis::ttl(recordKey($response->json('data.key.prefix'))))->toBe(-1);

    $audit = AuditLog::query()->where('action', 'api_key.rotated')->sole();
    expect($audit->after['old_key_expires_at'])->toBe($grace->format('Y-m-d\TH:i:s.v\Z'));
});

it('KEY-11 rotation rules: grace window bounds, rotate once, only active keys, guard trigger', function () {
    $consumer = keyConsumer();
    $key = issueKey($consumer);
    $client = as_('acme', 'editor');

    foreach ([CarbonImmutable::now()->addSeconds(30), CarbonImmutable::now()->addDays(8)] as $bad) {
        $client->post('/api/v1/keys/'.$key['id'].'/rotate', ['old_key_expires_at' => $bad->toIso8601ZuluString()])
            ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')
            ->assertJsonStructure(['error' => ['fields' => ['old_key_expires_at']]]);
    }

    $grace = CarbonImmutable::now()->addHour()->toIso8601ZuluString();
    $new = $client->post('/api/v1/keys/'.$key['id'].'/rotate', ['old_key_expires_at' => $grace])->assertCreated()->json('data.key.id');

    $client->post('/api/v1/keys/'.$key['id'].'/rotate', [])
        ->assertStatus(409)->assertJsonPath('error.code', 'key_already_rotated')->assertJsonPath('error.details.rotated_to_key_id', $new);

    $client->post('/api/v1/keys/'.$new.'/revoke')->assertOk();
    $client->post('/api/v1/keys/'.$new.'/rotate', [])
        ->assertStatus(409)->assertJsonPath('error.code', 'key_not_active')->assertJsonPath('error.details.status', 'revoked');

    // An expired key (expiry may only be shortened, so the trigger allows moving it into the past).
    $expiring = issueKey($consumer, ['name' => 'soon', 'expires_at' => CarbonImmutable::now()->addHour()->toIso8601ZuluString()]);
    ApiKey::query()->whereKey($expiring['id'])->update(['expires_at' => CarbonImmutable::now()->subMinute()]);
    $client->post('/api/v1/keys/'.$expiring['id'].'/rotate', [])
        ->assertStatus(409)->assertJsonPath('error.code', 'key_not_active')->assertJsonPath('error.details.status', 'expired');

    // api_keys_guard: credential columns are immutable and an expiry can never be extended.
    $guarded = [
        fn () => ApiKey::query()->whereKey($expiring['id'])->update(['digest' => str_repeat('a', 64)]),
        fn () => ApiKey::query()->whereKey($expiring['id'])->update(['prefix' => 'AAAAAAAA']),
        fn () => ApiKey::query()->whereKey($expiring['id'])->update(['expires_at' => CarbonImmutable::now()->addYear()]),
        fn () => ApiKey::query()->whereKey($expiring['id'])->update(['expires_at' => null]),
        fn () => ApiKey::query()->whereKey($expiring['id'])->delete(),
    ];
    foreach ($guarded as $change) {
        DB::beginTransaction();
        try {
            expect($change)->toThrow(QueryException::class);
        } finally {
            DB::rollBack();
        }
    }
});

it('KEY-05 revoke is idempotent and audited once; Redis is deleted after commit', function () {
    $consumer = keyConsumer();
    $key = issueKey($consumer);
    $client = as_('acme', 'editor');

    $first = $client->post('/api/v1/keys/'.$key['id'].'/revoke')->assertOk()
        ->assertHeader('Cache-Control', 'no-store')
        ->assertJsonPath('data.status', 'revoked')
        ->assertJsonPath('data.revoked_reason', 'user')
        ->assertJsonPath('meta.propagation', 'synced');
    expect(RuntimeRedis::keys())->toBe([]);

    $second = $client->post('/api/v1/keys/'.$key['id'].'/revoke')->assertOk()->assertJsonPath('meta.propagation', 'synced');
    expect($second->json('data'))->toBe($first->json('data'))
        ->and(AuditLog::query()->where('action', 'api_key.revoked')->count())->toBe(1)
        ->and(collect(AuditLog::query()->where('action', 'api_key.revoked')->sole()->after)->sortKeys()->all())->toBe(['prefix' => $key['prefix'], 'revoked_reason' => 'user']);
});

it('KEY-05 a rolled-back revoke leaves the key valid and Redis unchanged', function () {
    $key = issueKey(keyConsumer());
    $before = RuntimeRedis::get(recordKey($key['prefix']));
    $editor = User::query()->findOrFail(Tenants::user('acme', 'editor'));

    try {
        DB::transaction(function () use ($editor, $key): void {
            app(ApiKeyWriter::class)->revoke($editor, ApiKey::query()->findOrFail($key['id']));

            throw new RuntimeException('abort');
        });
    } catch (RuntimeException) {
    }

    expect(ApiKey::query()->findOrFail($key['id'])->revoked_at)->toBeNull()
        ->and(RuntimeRedis::get(recordKey($key['prefix'])))->toBe($before)
        ->and(AuditLog::query()->where('action', 'api_key.revoked')->count())->toBe(0);
});

it('reports pending propagation and queues SyncApiKeyRecord when the synchronous Redis write fails', function () {
    $consumer = keyConsumer();
    Queue::fake([SyncApiKeyRecord::class]);
    RuntimeRedis::outage();

    $issued = issueKey($consumer);
    $issued['response']->assertJsonPath('meta.propagation', 'pending');
    Queue::assertPushed(SyncApiKeyRecord::class, fn (SyncApiKeyRecord $job) => $job->apiKeyId === $issued['id']);

    // Redis is back: the job (re-reading the row) writes the record.
    app()->forgetInstance(RuntimeKeyStore::class);
    expect(RuntimeRedis::keys())->toBe([]);
    (new SyncApiKeyRecord($issued['id']))->handle(app(ApiKeySync::class));
    expect(RuntimeRedis::keys())->toBe([recordKey($issued['prefix'])]);

    $job = new SyncApiKeyRecord($issued['id']);
    expect($job->tries)->toBe(10)->and($job->timeout)->toBe(10)->and($job->backoff())->toBe([1, 2, 5, 10, 30, 60, 60, 60, 60, 60]);
});

it('KEY-07 api-keys:resync rewrites active records and removes stale or injected ones', function () {
    $consumer = keyConsumer();
    $active = issueKey($consumer);
    $revoked = issueKey($consumer, ['name' => 'old']);
    as_('acme', 'editor')->post('/api/v1/keys/'.$revoked['id'].'/revoke')->assertOk();

    // A stale "valid" record for the revoked key, an unknown record, and a lost write.
    $forged = '{"consumer_id":"'.$consumer.'","digest":"'.str_repeat('0', 64).'","env":"'.Tenants::environment('acme', 'dev').'","expires_at":null,"pepper_version":1,"revoked":false,"v":1}';
    RuntimeRedis::set(recordKey($revoked['prefix']), $forged);
    RuntimeRedis::set('apikey:00000000-0000-7000-8000-000000000000:ZZZZZZZZ', $forged);
    $expected = RuntimeRedis::get(recordKey($active['prefix']));
    RuntimeRedis::connection()->executeRaw(['DEL', recordKey($active['prefix'])]);

    expect(Artisan::call('api-keys:resync'))->toBe(0);

    expect(RuntimeRedis::keys())->toBe([recordKey($active['prefix'])])
        ->and(RuntimeRedis::get(recordKey($active['prefix'])))->toBe($expected)
        ->and(Artisan::output())->toContain('written: 1, stale records deleted: 2');
});

it('deleting a consumer revokes its active keys, audits each one and removes them from Redis', function () {
    $consumer = keyConsumer();
    $a = issueKey($consumer, ['name' => 'a']);
    $b = issueKey($consumer, ['name' => 'b']);
    expect(RuntimeRedis::keys())->toHaveCount(2);

    as_('acme', 'editor')->delete('/api/v1/consumers/'.$consumer)->assertNoContent();

    expect(RuntimeRedis::keys())->toBe([])
        ->and(ApiKey::query()->whereIn('id', [$a['id'], $b['id']])->pluck('revoked_reason')->unique()->all())->toBe(['consumer_deleted'])
        ->and(AuditLog::query()->where('action', 'api_key.revoked')->count())->toBe(2)
        ->and(AuditLog::query()->where('action', 'consumer.deleted')->count())->toBe(1);

    // A deleted consumer is 404 for new keys; its old keys stay readable history.
    as_('acme', 'editor')->post("/api/v1/consumers/{$consumer}/keys", ['name' => 'x'])->assertNotFound();
    as_('acme', 'viewer')->get('/api/v1/keys/'.$a['id'])->assertOk()->assertJsonPath('data.status', 'revoked');
});

it('enforces 10 active keys per consumer (expired and revoked keys do not count)', function () {
    $consumer = keyConsumer();
    for ($i = 0; $i < 10; $i++) {
        issueKey($consumer, ['name' => "k{$i}"]);
    }

    as_('acme', 'editor')->post("/api/v1/consumers/{$consumer}/keys", ['name' => 'eleventh'])
        ->assertStatus(422)->assertJsonPath('error.code', 'limit_exceeded')
        ->assertJsonPath('error.details.limit', 'active_keys_per_consumer')->assertJsonPath('error.details.max', 10);

    $first = ApiKey::query()->where('consumer_id', $consumer)->orderBy('created_at')->firstOrFail();
    as_('acme', 'editor')->post('/api/v1/keys/'.$first->id.'/revoke')->assertOk();
    issueKey($consumer, ['name' => 'eleventh']);

    as_('acme', 'viewer')->get("/api/v1/consumers/{$consumer}/keys", ['status' => 'revoked'])->assertOk()->assertJsonCount(1, 'data');
    as_('acme', 'viewer')->get("/api/v1/consumers/{$consumer}/keys", ['status' => 'active', 'limit' => 100])->assertOk()->assertJsonCount(10, 'data');
    $listed = collect(as_('acme', 'viewer')->get('/api/v1/environments/'.Tenants::environment('acme', 'dev').'/consumers')->assertOk()->json('data'));
    expect($listed->firstWhere('id', $consumer)['active_key_count'])->toBe(10);
});

it('a key kept in a rotation grace period is active and counts toward the 10-key limit (DOMAIN_MODEL §6.9)', function () {
    $consumer = keyConsumer();
    $client = as_('acme', 'editor');
    $keys = [];
    for ($i = 0; $i < 9; $i++) {
        $keys[] = issueKey($consumer, ['name' => "k{$i}"])['id'];
    }
    $grace = fn (): string => CarbonImmutable::now()->addHour()->toIso8601ZuluString();
    $active = fn (): int => ApiKey::query()->where('consumer_id', $consumer)->active()->count();

    // Lower edge: 9 active, a grace rotation makes 10 (old key still active + new key).
    $client->post('/api/v1/keys/'.$keys[0].'/rotate', ['old_key_expires_at' => $grace()])->assertCreated();
    expect($active())->toBe(10);

    // At 10: creating a key and a second grace rotation are both refused, and nothing changes.
    $client->post("/api/v1/consumers/{$consumer}/keys", ['name' => 'eleventh'])
        ->assertStatus(422)->assertJsonPath('error.code', 'limit_exceeded')
        ->assertJsonPath('error.details.limit', 'active_keys_per_consumer')->assertJsonPath('error.details.max', 10);
    $client->post('/api/v1/keys/'.$keys[1].'/rotate', ['old_key_expires_at' => $grace()])
        ->assertStatus(422)->assertJsonPath('error.code', 'limit_exceeded')
        ->assertJsonPath('error.details.limit', 'active_keys_per_consumer')->assertJsonPath('error.details.max', 10);
    expect($active())->toBe(10)
        ->and(ApiKey::query()->where('consumer_id', $consumer)->count())->toBe(10)
        ->and(ApiKey::query()->findOrFail($keys[1])->expires_at)->toBeNull()
        ->and(ApiKey::query()->where('rotated_from_key_id', $keys[1])->exists())->toBeFalse()
        ->and(AuditLog::query()->where('action', 'api_key.rotated')->count())->toBe(1)
        ->and(RuntimeRedis::keys())->toHaveCount(10);

    // Immediate revocation does not grow the set, so it is allowed at the limit.
    $client->post('/api/v1/keys/'.$keys[1].'/rotate', [])->assertCreated()->assertJsonPath('data.previous_key.status', 'revoked');
    expect($active())->toBe(10);

    // When the grace period ends the old key stops counting and the slot frees up.
    ApiKey::query()->whereKey($keys[0])->update(['expires_at' => CarbonImmutable::now()->subSecond()]);
    expect($active())->toBe(9);
    issueKey($consumer, ['name' => 'tenth']);
    expect($active())->toBe(10);
});

it('key create and rotate share a per-user issue budget (throttle:api-keys)', function () {
    config(['apishield.api_key_issue_rate_limit_per_minute' => 3]);
    $consumer = keyConsumer();
    $client = as_('acme', 'editor');
    $first = issueKey($consumer, ['name' => 'a']);
    issueKey($consumer, ['name' => 'b']);
    $client->post('/api/v1/keys/'.$first['id'].'/rotate', [])->assertCreated();

    // 429 is outside the per-operation responses in docs/openapi.yaml (API.md §5 documents it
    // globally); the contract check is off for the throttled calls only.
    $client->validateContract = false;
    $limited = $client->post("/api/v1/consumers/{$consumer}/keys", ['name' => 'c'])->assertStatus(429)->assertJsonPath('error.code', 'rate_limited');
    expect((int) $limited->headers->get('Retry-After'))->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(60);
    $client->validateContract = true;

    expect(ApiKey::query()->where('consumer_id', $consumer)->count())->toBe(3);
    // Revoking is never throttled by this budget, and another user has their own.
    $client->post('/api/v1/keys/'.$first['id'].'/revoke')->assertOk();
    as_('acme', 'admin')->post("/api/v1/consumers/{$consumer}/keys", ['name' => 'd'])->assertCreated();
});

it('validates key expiry and keeps keys tenant-isolated', function () {
    $consumer = keyConsumer();
    $client = as_('acme', 'editor');

    foreach (['2020-01-01T00:00:00Z', CarbonImmutable::now()->addSeconds(10)->toIso8601ZuluString(), 'tomorrow', '2030-01-01'] as $bad) {
        $client->post("/api/v1/consumers/{$consumer}/keys", ['name' => 'x', 'expires_at' => $bad])
            ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['expires_at']]]);
    }

    $key = issueKey($consumer);
    $globex = as_('globex', 'owner');
    $globex->get('/api/v1/keys/'.$key['id'])->assertNotFound();
    $globex->post('/api/v1/keys/'.$key['id'].'/revoke')->assertNotFound();
    $globex->get("/api/v1/consumers/{$consumer}/keys")->assertNotFound();
    expect(ApiKey::query()->findOrFail($key['id'])->revoked_at)->toBeNull();
});

it('consumers: CRUD, case-insensitive unique names, optimistic version, limit of 1000', function () {
    $env = Tenants::environment('acme', 'dev');
    $client = as_('acme', 'editor');
    $id = keyConsumer('dev', 'Partner');

    $client->post("/api/v1/environments/{$env}/consumers", ['name' => 'PARTNER'])
        ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['name']]]);

    $client->patch('/api/v1/consumers/'.$id, ['description' => 'B2B', 'version' => 1])->assertOk()->assertJsonPath('data.version', 2);
    $client->patch('/api/v1/consumers/'.$id, ['name' => 'Again', 'version' => 1])->assertStatus(409)->assertJsonPath('error.code', 'stale_version');
    $client->patch('/api/v1/consumers/'.$id, ['version' => 2])->assertStatus(422);
    as_('acme', 'viewer')->get('/api/v1/consumers/'.$id)->assertOk()->assertJsonPath('data.description', 'B2B')->assertJsonPath('data.active_key_count', 0);

    $consumer = Consumer::query()->findOrFail($id);
    $rows = [];
    for ($i = 0; $i < 999; $i++) {
        $rows[] = ['id' => (string) Str::uuid7(), 'organization_id' => $consumer->organization_id, 'environment_id' => $env, 'name' => "bulk {$i}", 'created_at' => now(), 'updated_at' => now()];
    }
    DB::table('consumers')->insert($rows);

    $client->post("/api/v1/environments/{$env}/consumers", ['name' => 'One too many'])
        ->assertStatus(422)->assertJsonPath('error.code', 'limit_exceeded')->assertJsonPath('error.details.limit', 'consumers');

    expect(AuditLog::query()->whereIn('action', ['consumer.created', 'consumer.updated'])->count())->toBe(2);
});

it('ApiKeyRecord::desired omits revoked, expired and deleted-consumer keys', function () {
    $key = new ApiKey(['environment_id' => Tenants::environment('acme', 'dev'), 'consumer_id' => Tenants::org('acme'), 'prefix' => 'abcdEFGH', 'digest' => str_repeat('b', 64)]);
    expect(ApiKeyRecord::desired($key, false, false))->not->toBeNull()
        ->and(ApiKeyRecord::desired($key, true, false))->toBeNull()
        ->and(ApiKeyRecord::desired($key, false, true))->toBeNull();

    $key->expires_at = CarbonImmutable::now()->subSecond();
    expect(ApiKeyRecord::desired($key, false, false))->toBeNull();
});
