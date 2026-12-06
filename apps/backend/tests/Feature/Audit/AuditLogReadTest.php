<?php

use App\Models\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\Tenants;

/*
| Audit read API (openapi listAuditLogs/getAuditLog, API.md §15.7, ADR-0017 §29):
| AUD-06 scoping, AUD-07 RBAC, AUD-08 filters and cursor stability.
*/

beforeEach(fn () => tenants());

function auditUrl(string $tenant = 'acme'): string
{
    return '/api/v1/organizations/'.Tenants::org($tenant).'/audit-logs';
}

/**
 * A stored audit row with an explicit time (rows are append-only; created directly).
 *
 * @param  array<string, mixed>  $attributes
 */
function auditRow(array $attributes): AuditLog
{
    return AuditLog::query()->create($attributes + [
        'organization_id' => Tenants::org('acme'),
        'actor_type' => 'user',
        'actor_user_id' => Tenants::user('acme', 'owner'),
        'action' => 'project.updated',
        'resource_type' => 'project',
        'resource_id' => Tenants::project('acme'),
        'request_id' => 'aud-'.Str::random(8),
        'ip_address' => '10.1.2.3',
        'user_agent' => 'pest-audit/2.0',
        'occurred_at' => CarbonImmutable::now('UTC'),
    ]);
}

it('AUD-07 owners and admins read the audit log; editors and viewers get 403; non-members 404', function () {
    $row = auditRow(['before' => ['name' => 'A'], 'after' => ['name' => 'B']]);

    foreach (['owner', 'admin'] as $role) {
        $client = as_('acme', $role);
        expect($client->get(auditUrl())->assertOk()->json('data.*.id'))->toContain($row->id);
        $client->get('/api/v1/audit-logs/'.$row->id)->assertOk()->assertJsonPath('data.id', $row->id);
    }

    foreach (['editor', 'viewer'] as $role) {
        $client = as_('acme', $role);
        $client->get(auditUrl())->assertForbidden()->assertJsonPath('error.code', 'forbidden');
        $client->get('/api/v1/audit-logs/'.$row->id)->assertForbidden();
    }

    $outsider = as_('globex', 'owner');
    $outsider->get(auditUrl('acme'))->assertNotFound();
    $outsider->get('/api/v1/audit-logs/'.$row->id)->assertNotFound();
    $outsider->get('/api/v1/audit-logs/'.Str::uuid())->assertNotFound();
    api()->get(auditUrl())->assertUnauthorized();
});

it('AUD-07 rows without an organization (auth.*) are never returned', function () {
    $owner = as_('acme', 'owner'); // writes an auth.login_succeeded row without organization
    $login = AuditLog::query()->where('action', 'auth.login_succeeded')->where('actor_user_id', Tenants::user('acme', 'owner'))->firstOrFail();
    expect($login->organization_id)->toBeNull();

    $actions = collect($owner->get(auditUrl(), ['limit' => 100])->assertOk()->json('data'))->pluck('action');
    expect($actions)->not->toContain('auth.login_succeeded');
    $owner->get('/api/v1/audit-logs/'.$login->id)->assertNotFound();
    expect($owner->get(auditUrl(), ['action' => 'auth.login_succeeded'])->json('data'))->toBe([]);
});

it('AUD-06 lists only this organization\'s rows, newest first, without before/after; the detail has the stored redacted snapshots', function () {
    $owner = as_('acme', 'owner');
    $owner->patch('/api/v1/projects/'.Tenants::project('acme'), ['name' => 'Audited', 'version' => 1], ['User-Agent' => 'pest-audit/1.0', 'X-Request-Id' => 'aud06-req'])->assertOk();
    as_('globex', 'owner')->patch('/api/v1/projects/'.Tenants::project('globex'), ['name' => 'Other', 'version' => 1])->assertOk();

    $list = $owner->get(auditUrl())->assertOk();
    expect($list->json('data'))->toHaveCount(1)
        ->and($list->json('data.0'))->toBe([
            'id' => AuditLog::query()->where('request_id', 'aud06-req')->value('id'),
            'organization_id' => Tenants::org('acme'),
            'environment_id' => null,
            'actor' => ['type' => 'user', 'user' => ['id' => Tenants::user('acme', 'owner'), 'name' => 'Acme Owner', 'email' => 'owner@acme.test']],
            'action' => 'project.updated',
            'resource_type' => 'project',
            'resource_id' => Tenants::project('acme'),
            'request_id' => 'aud06-req',
            'ip_address' => '127.0.0.1',
            'user_agent' => 'pest-audit/1.0',
            'occurred_at' => $list->json('data.0.occurred_at'),
        ])
        ->and($list->json('data.0'))->not->toHaveKeys(['before', 'after']);

    $detail = $owner->get('/api/v1/audit-logs/'.$list->json('data.0.id'))->assertOk()->json('data');
    $stored = AuditLog::query()->findOrFail($list->json('data.0.id'));
    expect($detail['before'])->toBe($stored->before)
        ->and($detail['after'])->toBe($stored->after)
        ->and($detail['before']['name'])->toBe('Storefront API')
        ->and($detail['after']['name'])->toBe('Audited');
});

it('AUD-08 filters by actor, action list, resource, environment and window', function () {
    $t = CarbonImmutable::parse('2026-11-20T10:00:00Z');
    $dev = Tenants::environment('acme', 'dev');
    $a = auditRow(['occurred_at' => $t, 'action' => 'route.created', 'resource_type' => 'route', 'resource_id' => (string) Str::uuid(), 'environment_id' => $dev]);
    $b = auditRow(['occurred_at' => $t->addMinute(), 'action' => 'route.deleted', 'resource_type' => 'route', 'resource_id' => $a->resource_id, 'environment_id' => $dev, 'actor_user_id' => Tenants::user('acme', 'editor')]);
    $c = auditRow(['occurred_at' => $t->addMinutes(2), 'action' => 'configuration_deployment.applied', 'resource_type' => 'configuration_deployment', 'actor_type' => 'system', 'actor_user_id' => null, 'ip_address' => null, 'user_agent' => null, 'environment_id' => $dev]);
    $d = auditRow(['occurred_at' => $t->addDays(2), 'action' => 'project.updated']);
    auditRow(['occurred_at' => $t, 'organization_id' => Tenants::org('globex'), 'actor_user_id' => Tenants::user('globex', 'owner'), 'environment_id' => Tenants::environment('globex'), 'action' => 'route.created']);

    $client = as_('acme', 'admin');
    $ids = fn (array $query): array => $client->get(auditUrl(), $query)->assertOk()->json('data.*.id');

    expect($ids([]))->toBe([$d->id, $c->id, $b->id, $a->id])
        ->and($ids(['sort' => 'occurred_at']))->toBe([$a->id, $b->id, $c->id, $d->id])
        ->and($ids(['actor_user_id' => Tenants::user('acme', 'editor')]))->toBe([$b->id])
        ->and($ids(['actor_type' => 'system']))->toBe([$c->id])
        ->and($ids(['action' => 'route.created,route.deleted']))->toBe([$b->id, $a->id])
        ->and($ids(['action' => 'route.created']))->toBe([$a->id])
        ->and($ids(['resource_type' => 'route', 'resource_id' => $a->resource_id]))->toBe([$b->id, $a->id])
        ->and($ids(['environment_id' => $dev]))->toBe([$c->id, $b->id, $a->id])
        ->and($ids(['environment_id' => Tenants::environment('globex')]))->toBe([])
        ->and($ids(['actor_user_id' => Tenants::user('globex', 'owner')]))->toBe([])
        ->and($ids(['from' => '2026-11-20T10:01:00Z', 'to' => '2026-11-20T10:02:00Z']))->toBe([$b->id])
        ->and($ids(['from' => '2026-11-21T00:00:00Z']))->toBe([$d->id])
        ->and($ids(['to' => '2026-11-20T10:01:00Z']))->toBe([$a->id]);

    $system = $client->get(auditUrl(), ['actor_type' => 'system'])->json('data.0.actor');
    expect($system)->toBe(['type' => 'system', 'user' => null]);

    foreach ([
        ['action' => 'Route.Created'], ['action' => implode(',', array_fill(0, 11, 'route.created'))], ['actor_type' => 'robot'],
        ['resource_type' => 'Route'], ['resource_id' => 'x'], ['environment_id' => '123'], ['sort' => 'action'], ['from' => 'now'],
    ] as $query) {
        $client->get(auditUrl(), $query)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    }

    $client->get(auditUrl(), ['from' => '2026-11-20T10:00:00Z', 'to' => '2026-11-20T10:00:00Z'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_time_range');
    $client->get(auditUrl(), ['from' => '2025-01-01T00:00:00Z', 'to' => '2026-01-03T00:00:00Z'])->assertStatus(422)
        ->assertJsonPath('error.code', 'invalid_time_range')->assertJsonPath('error.details.max_days', 366);
});

it('AUD-08 the cursor is stable across rows with equal occurred_at', function () {
    $t = CarbonImmutable::parse('2026-11-20T10:00:00.123456Z');
    foreach (range(1, 7) as $i) {
        auditRow(['occurred_at' => $t]);
    }
    $expected = AuditLog::query()->where('organization_id', Tenants::org('acme'))->orderByDesc('occurred_at')->orderByDesc('id')->pluck('id')->all();

    $client = as_('acme', 'owner');
    $seen = [];
    $cursor = null;
    do {
        $page = $client->get(auditUrl(), ['limit' => 3] + ($cursor === null ? [] : ['cursor' => $cursor]))->assertOk();
        $seen = array_merge($seen, $page->json('data.*.id'));
        $cursor = $page->json('meta.next_cursor');
    } while ($cursor !== null);

    expect($seen)->toBe($expected);

    $first = $client->get(auditUrl(), ['limit' => 3])->json('meta.next_cursor');
    $client->get(auditUrl(), ['limit' => 3, 'cursor' => $first, 'action' => 'project.updated'])->assertStatus(422);
});

it('AUD-07 actor details include former members', function () {
    $row = auditRow(['actor_user_id' => Tenants::user('acme', 'editor')]);
    as_('acme', 'owner')->delete('/api/v1/memberships/'.Tenants::membership('acme', 'editor'))->assertNoContent();

    $detail = as_('acme', 'owner')->get('/api/v1/audit-logs/'.$row->id)->assertOk()->json('data.actor');
    expect($detail)->toBe(['type' => 'user', 'user' => ['id' => Tenants::user('acme', 'editor'), 'name' => 'Acme Editor', 'email' => 'editor@acme.test']]);
});
