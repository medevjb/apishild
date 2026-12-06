<?php

use App\Models\AuditLog;
use App\Models\Service;
use Database\Seeders\DemoTenants;
use Tests\Support\Tenants;

/*
| AUD-01 for Phase 2 mutations (DOMAIN_MODEL §5.11): exactly one complete audit row per
| request, written in the same transaction; validate and reads are not audited.
*/

it('AUD-01 every gateway mutation writes exactly one complete audit row', function () {
    tenants();
    $draft = DemoTenants::gateway('acme');
    $dev = '/api/v1/environments/'.Tenants::environment('acme');
    $staging = '/api/v1/environments/'.Tenants::environment('acme', 'staging');
    $client = as_('acme', 'editor');

    $steps = [
        ['POST', "{$staging}/services", ['name' => 'Audited', 'targets' => [['host' => 'upstream-graphql', 'port' => 8080]]], [], 'service.created', 'service'],
        ['PATCH', '/api/v1/services/'.$draft['services'][1]['id'], ['request_timeout_ms' => 20000, 'version' => 1], [], 'service.updated', 'service'],
        ['POST', "{$dev}/routes", ['name' => 'Audited', 'service_id' => $draft['services'][1]['id'], 'methods' => ['GET'], 'path_match' => 'exact', 'path' => '/audited'], [], 'route.created', 'route'],
        ['PATCH', '/api/v1/routes/'.$draft['routes'][1]['id'], ['priority' => 3, 'version' => 1], [], 'route.updated', 'route'],
        ['DELETE', '/api/v1/routes/'.$draft['routes'][2]['id'], null, [], 'route.deleted', 'route'],
        ['DELETE', '/api/v1/services/'.$draft['services'][2]['id'], null, [], 'service.deleted', 'service'],
        ['POST', "{$dev}/configurations/publish", ['note' => 'audited'], ['Idempotency-Key' => 'aud-1'], 'configuration.published', 'configuration_version'],
    ];

    foreach ($steps as $i => [$method, $url, $body, $headers, $action, $type]) {
        $requestId = 'aud01-gw-'.$i.'-'.substr(md5($action), 0, 6);
        $count = AuditLog::query()->count();
        $response = $client->request($method, $url, $body, $headers + ['X-Request-Id' => $requestId, 'User-Agent' => 'pest-audit/1.0']);
        expect($response->getStatusCode())->toBeLessThan(300, "{$method} {$url}: ".$response->getContent());

        $row = AuditLog::query()->where('request_id', $requestId)->sole();
        expect(AuditLog::query()->count())->toBe($count + 1)
            ->and($row->action)->toBe($action)
            ->and($row->resource_type)->toBe($type)
            ->and($row->resource_id)->not->toBeNull()
            ->and($row->organization_id)->toBe(Tenants::org('acme'))
            ->and($row->environment_id)->not->toBeNull()
            ->and($row->actor_user_id)->toBe(Tenants::user('acme', 'editor'))
            ->and($row->ip_address)->toBe('127.0.0.1')
            ->and($row->user_agent)->toBe('pest-audit/1.0');
    }

    $v1 = AuditLog::query()->where('action', 'configuration.published')->sole()->resource_id;
    Service::query()->whereKey($draft['services'][0]['id'])->update(['request_timeout_ms' => 21000]);
    reconcile();
    $client->post("{$dev}/configurations/publish", [], ['Idempotency-Key' => 'aud-2'])->assertStatus(202);
    reconcile();
    $client->post("{$dev}/configurations/rollback", ['configuration_version_id' => $v1], ['Idempotency-Key' => 'aud-3', 'X-Request-Id' => 'aud01-gw-rollback'])->assertStatus(202);
    expect(AuditLog::query()->where('request_id', 'aud01-gw-rollback')->sole()->action)->toBe('configuration.rolled_back');

    // Not audited: validate, reads, a replayed publish.
    $count = AuditLog::query()->count();
    $client->post("{$dev}/configurations/validate", [])->assertOk();
    $client->get("{$dev}/configurations")->assertOk();
    $client->post("{$dev}/configurations/publish", ['note' => 'audited'], ['Idempotency-Key' => 'aud-1'])->assertStatus(202);
    expect(AuditLog::query()->count())->toBe($count);
});

it('AUD-02 gateway audit snapshots are allow-listed', function () {
    tenants();
    $client = as_('acme', 'editor');
    $client->post('/api/v1/environments/'.Tenants::environment('acme', 'staging').'/services', ['name' => 'Snap', 'targets' => [['host' => 'upstream-graphql', 'port' => 8080]]])->assertCreated();

    $after = AuditLog::query()->where('action', 'service.created')->sole()->after;
    expect(array_keys($after))->toEqualCanonicalizing(['id', 'organization_id', 'environment_id', 'name', 'description', 'protocol', 'connect_timeout_ms', 'request_timeout_ms', 'targets', 'health_check', 'version', 'created_at', 'updated_at', 'deleted_at']);
});

it('AUD-01 an OpenAPI import apply that creates N routes writes N + 1 complete rows in one request; a preview writes none', function () {
    tenants();
    $client = as_('acme', 'editor');
    $url = '/api/v1/environments/'.Tenants::environment('acme').'/openapi-imports/';
    $document = (string) json_encode(['openapi' => '3.0.3', 'info' => ['title' => 'Audited', 'version' => '1'], 'paths' => ['/aud/a' => ['get' => []], '/aud/b' => ['post' => []]]]);
    $headers = ['User-Agent' => 'pest-audit/1.0'];

    $count = AuditLog::query()->count();
    $client->request('POST', $url.'preview', ['document' => $document], $headers + ['X-Request-Id' => 'aud01-import-preview'])->assertOk();
    expect(AuditLog::query()->count())->toBe($count);

    $client->request('POST', $url.'apply', [
        'document' => $document, 'document_sha256' => hash('sha256', $document),
        'service_id' => DemoTenants::gateway('acme')['services'][0]['id'],
        'routes' => [['key' => 'exact:/aud/a'], ['key' => 'exact:/aud/b']],
    ], $headers + ['X-Request-Id' => 'aud01-import-apply'])->assertCreated();

    $rows = AuditLog::query()->where('request_id', 'aud01-import-apply')->orderBy('id')->get();
    expect(AuditLog::query()->count())->toBe($count + 3)
        ->and($rows->pluck('action')->all())->toBe(['route.created', 'route.created', 'openapi_import.applied']);

    foreach ($rows as $row) {
        expect($row->organization_id)->toBe(Tenants::org('acme'))
            ->and($row->environment_id)->toBe(Tenants::environment('acme'))
            ->and($row->actor_type)->toBe('user')
            ->and($row->actor_user_id)->toBe(Tenants::user('acme', 'editor'))
            ->and($row->ip_address)->toBe('127.0.0.1')
            ->and($row->user_agent)->toBe('pest-audit/1.0')
            ->and($row->resource_id)->not->toBeNull();
    }

    // AUD-02: the import rows keep only allow-listed members.
    expect(array_keys($rows[2]->after))->toEqualCanonicalizing(['document_sha256', 'openapi_version', 'title', 'path_prefix', 'service_id', 'route_ids'])
        ->and($rows[0]->after['source'])->toBe('openapi_import');
});
