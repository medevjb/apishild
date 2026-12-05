<?php

use App\Domain\Audit\AppendOnlyViolation;
use App\Domain\Audit\AuditLogger;
use App\Domain\Audit\AuditRedactor;
use App\Models\AuditLog;
use App\Models\Project;
use App\Support\Database\AuditLogPrivileges;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Tenants;

beforeEach(fn () => tenants());

/**
 * Every mutating endpoint with the request that triggers it and the audit expectation.
 *
 * @return list<array{string, string, string, array<string, mixed>|null, string, string, string|null}>
 */
function auditedMutations(): array
{
    $org = Tenants::org('acme');

    return [
        // [actor role, method, url, body, action, resource_type, organization_id]
        ['owner', 'POST', "/api/v1/organizations/{$org}/projects", ['name' => 'Audited', 'slug' => 'audited'], 'project.created', 'project', $org],
        ['owner', 'PATCH', '/api/v1/projects/'.Tenants::project('acme'), ['name' => 'Audited v2', 'version' => 1], 'project.updated', 'project', $org],
        ['owner', 'POST', '/api/v1/projects/'.Tenants::project('acme').'/environments', ['name' => 'QA', 'slug' => 'qa'], 'environment.created', 'environment', $org],
        ['owner', 'PATCH', '/api/v1/environments/'.Tenants::environment('acme', 'staging'), ['name' => 'Stage', 'version' => 1], 'environment.updated', 'environment', $org],
        ['owner', 'DELETE', '/api/v1/environments/'.Tenants::environment('acme', 'staging'), null, 'environment.deleted', 'environment', $org],
        ['owner', 'PATCH', '/api/v1/memberships/'.Tenants::membership('acme', 'viewer'), ['role' => 'editor', 'version' => 1], 'membership.role_changed', 'membership', $org],
        ['owner', 'DELETE', '/api/v1/memberships/'.Tenants::membership('acme', 'editor'), null, 'membership.removed', 'membership', $org],
        ['owner', 'POST', '/api/v1/auth/logout', null, 'auth.logout', 'user', null],
    ];
}

it('AUD-01 every mutating endpoint writes exactly one complete audit row in the same request', function () {
    foreach (auditedMutations() as [$role, $method, $url, $body, $action, $resourceType, $orgId]) {
        $client = as_('acme', $role);
        $countBefore = AuditLog::query()->count();
        $requestId = 'aud01-'.substr(md5($action), 0, 10);

        $response = $client->request($method, $url, $body, ['X-Request-Id' => $requestId, 'User-Agent' => 'pest-audit/1.0']);
        expect($response->getStatusCode())->toBeLessThan(300, "{$method} {$url}: ".$response->getContent());

        $rows = AuditLog::query()->where('request_id', $requestId)->get();
        expect(AuditLog::query()->count())->toBe($countBefore + 1, $action)
            ->and($rows)->toHaveCount(1);

        $row = $rows->sole();
        expect($row->action)->toBe($action)
            ->and($row->resource_type)->toBe($resourceType)
            ->and($row->resource_id)->not->toBeNull()
            ->and($row->organization_id)->toBe($orgId)
            ->and($row->actor_type)->toBe('user')
            ->and($row->actor_user_id)->toBe(Tenants::user('acme', $role))
            ->and($row->ip_address)->toBe('127.0.0.1')
            ->and($row->user_agent)->toBe('pest-audit/1.0')
            ->and($row->occurred_at)->not->toBeNull();
    }

    // Project deletion (needs an empty project).
    $client = as_('acme', 'admin');
    $id = $client->post('/api/v1/organizations/'.Tenants::org('acme').'/projects', ['name' => 'Del', 'slug' => 'del'])->json('data.id');
    $client->delete('/api/v1/projects/'.$id, ['X-Request-Id' => 'aud01-project-deleted'])->assertNoContent();
    $row = AuditLog::query()->where('request_id', 'aud01-project-deleted')->sole();
    expect($row->action)->toBe('project.deleted')
        ->and($row->before['deleted_at'])->toBeNull()
        ->and($row->after['deleted_at'])->not->toBeNull();
});

it('AUD-01 login is audited without an organization', function () {
    api()->login(Tenants::email('globex', 'viewer'))->assertOk();

    $row = AuditLog::query()->where('action', 'auth.login_succeeded')->sole();
    expect($row->organization_id)->toBeNull()
        ->and($row->actor_user_id)->toBe(Tenants::user('globex', 'viewer'))
        ->and($row->resource_id)->toBe(Tenants::user('globex', 'viewer'));
});

it('AUD-01 rejected mutations (403, 404, 409, 422) write no audit row', function () {
    $viewer = as_('acme', 'viewer');
    $count = AuditLog::query()->count();

    $viewer->post('/api/v1/organizations/'.Tenants::org('acme').'/projects', ['name' => 'x', 'slug' => 'x'])->assertForbidden();
    $viewer->patch('/api/v1/projects/'.Tenants::project('globex'), ['name' => 'x', 'version' => 1])->assertNotFound();
    $owner = as_('acme', 'owner');
    $count = AuditLog::query()->count();
    $owner->patch('/api/v1/projects/'.Tenants::project('acme'), ['name' => 'x', 'version' => 9])->assertStatus(409);
    $owner->post('/api/v1/organizations/'.Tenants::org('acme').'/projects', ['slug' => 'Bad'])->assertStatus(422);

    expect(AuditLog::query()->count())->toBe($count);
});

it('AUD-01 before/after snapshots describe the change', function () {
    as_('acme', 'owner')->patch('/api/v1/memberships/'.Tenants::membership('acme', 'viewer'), ['role' => 'admin', 'version' => 1])->assertOk();

    $row = AuditLog::query()->where('action', 'membership.role_changed')->sole();
    expect($row->before['role'])->toBe('viewer')
        ->and($row->after['role'])->toBe('admin')
        ->and($row->before['version'])->toBe(1)
        ->and($row->after['version'])->toBe(2);
});

it('AUD-02 audit snapshots are allow-list redacted (secrets and unknown fields dropped)', function () {
    $logger = app(AuditLogger::class);
    $canary = 'CANARY7f3a-audit';

    DB::transaction(fn () => $logger->record(
        action: 'project.updated',
        resourceType: 'project',
        resourceId: Tenants::project('acme'),
        actor: null,
        organizationId: Tenants::org('acme'),
        before: ['name' => 'ok', 'password' => $canary, 'api_key' => $canary, 'token' => $canary],
        after: ['name' => 'ok2', 'secret' => $canary, 'remember_token' => $canary],
    ));

    $row = AuditLog::query()->where('action', 'project.updated')->sole();
    expect($row->before)->toBe(['name' => 'ok'])
        ->and($row->after)->toBe(['name' => 'ok2'])
        ->and($row->actor_type)->toBe('system')
        ->and(DB::table('audit_logs')->whereRaw('before::text like ? or after::text like ?', ["%{$canary}%", "%{$canary}%"])->exists())->toBeFalse();
});

it('AUD-02 login/logout audit rows never contain credentials', function () {
    $client = api();
    $client->login(Tenants::email('acme', 'owner'))->assertOk();
    $client->post('/api/v1/auth/logout')->assertNoContent();

    $rows = DB::table('audit_logs')->whereIn('action', ['auth.login_succeeded', 'auth.logout'])->get();
    expect($rows)->toHaveCount(2);
    foreach ($rows as $row) {
        expect($row->before)->toBeNull()->and($row->after)->toBeNull();
    }
});

it('AUD-03 the change and its audit row roll back together when auditing fails', function () {
    $client = as_('acme', 'owner');

    $this->mock(AuditLogger::class)
        ->shouldReceive('record')
        ->andThrow(new RuntimeException('audit store unavailable'));

    $client->validateContract = false;
    $before = Project::query()->count();

    $client->post('/api/v1/organizations/'.Tenants::org('acme').'/projects', ['name' => 'Ghost', 'slug' => 'ghost'])
        ->assertStatus(500)
        ->assertJsonPath('error.code', 'server_error');

    expect(Project::query()->count())->toBe($before)
        ->and(Project::withTrashed()->where('slug', 'ghost')->exists())->toBeFalse();
});

it('AUD-03 the audit logger refuses to write outside a transaction', function () {
    $tx = DB::transactionLevel();
    // RefreshDatabase wraps the test in a transaction; emulate "no transaction" by
    // checking the guard directly with a connection double.
    $connection = Mockery::mock(ConnectionInterface::class);
    $connection->shouldReceive('transactionLevel')->andReturn(0);
    $logger = new AuditLogger($connection, new AuditRedactor, request());

    expect(fn () => $logger->record('project.created', 'project', null, null))
        ->toThrow(LogicException::class)
        ->and(DB::transactionLevel())->toBe($tx);
});

it('AUD-04 the Postgres trigger rejects UPDATE, DELETE and TRUNCATE on audit_logs', function (string $sql) {
    as_('acme', 'owner'); // writes an auth.login_succeeded row
    expect(AuditLog::query()->count())->toBeGreaterThan(0);

    DB::beginTransaction(); // savepoint: the failing statement must not poison the test transaction
    try {
        DB::statement($sql);
        $this->fail("Statement was not rejected: {$sql}");
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('42501')
            ->and($e->getMessage())->toContain('audit_logs is append-only');
    } finally {
        DB::rollBack();
    }
})->with([
    'update' => "UPDATE audit_logs SET action = 'project.tampered'",
    'delete' => 'DELETE FROM audit_logs',
    'truncate' => 'TRUNCATE audit_logs',
]);

it('AUD-04 the model refuses updates and deletes', function () {
    as_('acme', 'owner');
    $row = AuditLog::query()->firstOrFail();

    expect(fn () => $row->update(['action' => 'project.tampered']))->toThrow(AppendOnlyViolation::class)
        ->and(fn () => $row->delete())->toThrow(AppendOnlyViolation::class);
});

it('AUD-05 the runtime role cannot mutate audit rows or drop/alter the trigger', function () {
    as_('acme', 'owner');
    $role = 'apishield_test_probe_role';

    // Role creation is transactional: it disappears with the test transaction rollback.
    DB::statement("CREATE ROLE {$role} NOLOGIN");
    DB::statement("GRANT USAGE ON SCHEMA public TO {$role}");
    DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE, TRUNCATE ON audit_logs TO {$role}");
    AuditLogPrivileges::revokeMutationsIfRoleExists(DB::connection(), $role);

    $attempt = function (string $sql) use ($role): string {
        DB::beginTransaction();
        try {
            DB::statement("SET LOCAL ROLE {$role}");
            DB::statement($sql);

            return 'allowed';
        } catch (QueryException $e) {
            return (string) $e->getCode();
        } finally {
            DB::rollBack();
        }
    };

    expect($attempt("UPDATE audit_logs SET action = 'project.tampered'"))->toBe('42501')
        ->and($attempt('DELETE FROM audit_logs'))->toBe('42501')
        ->and($attempt('TRUNCATE audit_logs'))->toBe('42501')
        ->and($attempt('ALTER TABLE audit_logs DISABLE TRIGGER audit_logs_no_update_delete'))->toBe('42501')
        ->and($attempt('DROP TRIGGER audit_logs_no_update_delete ON audit_logs'))->toBe('42501')
        ->and($attempt('SELECT count(*) FROM audit_logs'))->toBe('allowed');
});

it('AUD-05 the revoke helper is a no-op when the role does not exist and rejects unsafe names', function () {
    AuditLogPrivileges::revokeMutationsIfRoleExists(DB::connection(), 'apishield_role_that_does_not_exist');

    expect(fn () => AuditLogPrivileges::revokeMutationsIfRoleExists(DB::connection(), "x'; DROP TABLE audit_logs; --"))
        ->toThrow(InvalidArgumentException::class);
});
