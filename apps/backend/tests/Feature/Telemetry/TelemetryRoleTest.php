<?php

use Database\Seeders\DemoTenants;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Tenants;

/*
| TEL-14 (backend part): a throwaway role with exactly the grants of GATEWAY_CONTRACT §14.9
| can do what the receiver does (COPY/INSERT request_logs, upsert-add metric_aggregates and
| telemetry_ingestion_stats, read three columns of routes) and nothing else. The real role
| is created by scripts/db/ensure-telemetry-role.sh (lead); migrations never create roles.
| Role DDL is transactional, so the role disappears with the test transaction.
*/

const TELEMETRY_PROBE_ROLE = 'apishield_test_telemetry_probe';

beforeEach(function () {
    tenants();

    $role = TELEMETRY_PROBE_ROLE;
    DB::statement("CREATE ROLE {$role} NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS");
    // GATEWAY_CONTRACT §14.9, the statements run against the application database.
    DB::statement("GRANT USAGE ON SCHEMA public TO {$role}");
    DB::statement("REVOKE ALL ON ALL TABLES IN SCHEMA public FROM {$role}");
    DB::statement("REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM {$role}");
    DB::statement("GRANT INSERT ON request_logs TO {$role}");
    DB::statement("GRANT SELECT, INSERT, UPDATE ON metric_aggregates, telemetry_ingestion_stats TO {$role}");
    DB::statement("GRANT SELECT (id, environment_id, organization_id) ON routes TO {$role}");
});

/**
 * Runs SQL as the probe role inside a savepoint; returns 'allowed' or the SQLSTATE.
 *
 * @param  list<mixed>  $bindings
 */
function asTelemetryRole(string $sql, array $bindings = [], string $role = TELEMETRY_PROBE_ROLE): string
{
    DB::beginTransaction();
    try {
        DB::statement("SET LOCAL ROLE {$role}");
        DB::statement($sql, $bindings);

        return 'allowed';
    } catch (QueryException $e) {
        return (string) $e->getCode();
    } finally {
        DB::rollBack();
    }
}

function aggregateUpsertSql(): string
{
    // DOMAIN_MODEL §7.2, verbatim apart from the VALUES list.
    return <<<'SQL'
        INSERT INTO metric_aggregates AS m (organization_id, environment_id, route_id, bucket_start,
          status_class, boundary_set, request_count, duration_sum_us, bucket_counts)
        VALUES (?, ?, ?, '2026-11-20 10:05:00+00', 2, 1, 2, 1500, '{0,0,2,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0}')
        ON CONFLICT (environment_id, route_id, bucket_start, status_class, boundary_set) DO UPDATE SET
          request_count   = m.request_count + EXCLUDED.request_count,
          duration_sum_us = m.duration_sum_us + EXCLUDED.duration_sum_us,
          bucket_counts   = ARRAY(SELECT a.c + b.c
                                  FROM unnest(m.bucket_counts) WITH ORDINALITY AS a(c, i)
                                  JOIN unnest(EXCLUDED.bucket_counts) WITH ORDINALITY AS b(c, i) USING (i)
                                  ORDER BY i),
          updated_at      = now()
        SQL;
}

function statsUpsertSql(): string
{
    return <<<'SQL'
        INSERT INTO telemetry_ingestion_stats AS s (bucket_start, entries_received, entries_written, batches_written, last_write_at)
        VALUES ('2026-11-20 10:05:00+00', 2, 2, 1, '2026-11-20 10:05:01+00')
        ON CONFLICT (bucket_start) DO UPDATE SET
          entries_received = s.entries_received + EXCLUDED.entries_received,
          entries_written  = s.entries_written + EXCLUDED.entries_written,
          batches_written  = s.batches_written + EXCLUDED.batches_written,
          last_write_at    = GREATEST(s.last_write_at, EXCLUDED.last_write_at)
        SQL;
}

function routeKeys(): array
{
    $route = DemoTenants::gateway('acme')['routes'][0];

    return [Tenants::org('acme'), Tenants::environment('acme'), $route['id']];
}

it('TEL-14 the receiver role can COPY and INSERT request logs (ids from uuidv7())', function () {
    [$org, $env, $route] = routeKeys();
    $insert = "INSERT INTO request_logs (organization_id, environment_id, route_id, occurred_at, request_id, method, path, has_query, status, status_class, duration_us, request_bytes, response_bytes)
               VALUES (?, ?, ?, now(), ?, 'GET', '/v1/x', false, 200, 2, 900, 0, 10)";

    expect(asTelemetryRole($insert, [$org, $env, $route, (string) Str::uuid()]))->toBe('allowed');

    // COPY … FROM STDIN needs only INSERT (GATEWAY_CONTRACT §14.9).
    DB::beginTransaction();
    try {
        DB::statement('SET LOCAL ROLE '.TELEMETRY_PROBE_ROLE);
        $requestId = (string) Str::uuid();
        $copied = DB::connection()->getPdo()->pgsqlCopyFromArray(
            'request_logs',
            [implode("\t", [$org, $env, $route, '2026-11-20 10:05:00+00', $requestId, 'POST', '/graphql', 'f', '200', '2', '1200', '17', '3'])],
            "\t",
            '\\N',
            'organization_id,environment_id,route_id,occurred_at,request_id,method,path,has_query,status,status_class,duration_us,request_bytes,response_bytes',
        );
        DB::statement('RESET ROLE');
        expect($copied)->toBeTrue()
            ->and(DB::table('request_logs')->where('request_id', $requestId)->value('id'))->toBeString();
    } finally {
        DB::rollBack();
    }
});

it('TEL-14 the receiver role can upsert-add metric_aggregates and telemetry_ingestion_stats', function () {
    [$org, $env, $route] = routeKeys();

    DB::beginTransaction();
    try {
        DB::statement('SET LOCAL ROLE '.TELEMETRY_PROBE_ROLE);
        DB::statement(aggregateUpsertSql(), [$org, $env, $route]);
        DB::statement(aggregateUpsertSql(), [$org, $env, $route]);
        DB::statement(statsUpsertSql());
        DB::statement(statsUpsertSql());
        // The routes lookup of ADR-0017 §14: exactly three columns.
        $lookup = DB::selectOne('SELECT environment_id, organization_id FROM routes WHERE id = ?', [$route]);
        DB::statement('RESET ROLE');

        $row = DB::table('metric_aggregates')->where('route_id', $route)->sole();
        expect($row->request_count)->toBe(4)
            ->and($row->duration_sum_us)->toBe(3000)
            ->and($row->bucket_counts)->toBe('{0,0,4,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0}')
            ->and(DB::table('telemetry_ingestion_stats')->value('entries_written'))->toBe(4)
            ->and($lookup->environment_id)->toBe($env);
    } finally {
        DB::rollBack();
    }
});

it('TEL-14 ON CONFLICT DO UPDATE needs SELECT on the upsert tables (INSERT and UPDATE alone are denied)', function () {
    [$org, $env, $route] = routeKeys();
    $role = TELEMETRY_PROBE_ROLE.'_noselect';
    DB::statement("CREATE ROLE {$role} NOLOGIN");
    DB::statement("GRANT USAGE ON SCHEMA public TO {$role}");
    DB::statement("GRANT INSERT, UPDATE ON metric_aggregates, telemetry_ingestion_stats TO {$role}");

    expect(asTelemetryRole(aggregateUpsertSql(), [$org, $env, $route], $role))->toBe('42501')
        ->and(asTelemetryRole(statsUpsertSql(), [], $role))->toBe('42501');
});

it('TEL-14 the receiver role can read and change nothing else', function (string $sql) {
    expect(asTelemetryRole($sql))->toBe('42501');
})->with([
    'read request logs' => 'SELECT count(*) FROM request_logs',
    'update request logs' => "UPDATE request_logs SET path = '/x'",
    'delete request logs' => 'DELETE FROM request_logs',
    'truncate request logs' => 'TRUNCATE request_logs',
    'delete aggregates' => 'DELETE FROM metric_aggregates',
    'truncate aggregates' => 'TRUNCATE metric_aggregates',
    'delete stats' => 'DELETE FROM telemetry_ingestion_stats',
    'route name' => 'SELECT name FROM routes',
    'route path' => 'SELECT path FROM routes',
    'all route columns' => 'SELECT * FROM routes',
    'update routes' => "UPDATE routes SET name = 'x'",
    'users' => 'SELECT email FROM users',
    'api keys' => 'SELECT digest FROM api_keys',
    'audit log' => 'SELECT count(*) FROM audit_logs',
    'services' => 'SELECT count(*) FROM services',
    'environments' => 'SELECT count(*) FROM environments',
    'sessions' => 'SELECT count(*) FROM sessions',
    'gateway nodes' => 'SELECT count(*) FROM gateway_nodes',
    'insert audit' => "INSERT INTO audit_logs (id, actor_type, action, resource_type) VALUES (gen_random_uuid(), 'system', 'x.y', 'x')",
    'create table' => 'CREATE TABLE telemetry_probe (id int)',
    'alter table' => 'ALTER TABLE request_logs ADD COLUMN x int',
    'drop table' => 'DROP TABLE metric_aggregates',
]);
