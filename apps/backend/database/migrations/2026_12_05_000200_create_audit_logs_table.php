<?php

use App\Support\Database\AuditLogPrivileges;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Append-only audit log (docs/DOMAIN_MODEL.md §3, ADR-0012). `user_agent` is an owner
 * addition to the documented columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE audit_logs (
                id uuid PRIMARY KEY,
                organization_id uuid NULL REFERENCES organizations (id) ON DELETE RESTRICT,
                environment_id uuid NULL REFERENCES environments (id) ON DELETE RESTRICT,
                actor_type varchar(16) NOT NULL CONSTRAINT audit_logs_actor_type_valid CHECK (actor_type IN ('user', 'system')),
                actor_user_id uuid NULL REFERENCES users (id) ON DELETE RESTRICT,
                action varchar(100) NOT NULL CONSTRAINT audit_logs_action_format CHECK (action ~ '^[a-z_]+\.[a-z_]+$'),
                resource_type varchar(60) NOT NULL,
                resource_id uuid NULL,
                request_id varchar(64) NULL,
                ip_address inet NULL,
                user_agent varchar(512) NULL,
                before jsonb NULL CONSTRAINT audit_logs_before_object CHECK (before IS NULL OR jsonb_typeof(before) = 'object'),
                after jsonb NULL CONSTRAINT audit_logs_after_object CHECK (after IS NULL OR jsonb_typeof(after) = 'object'),
                occurred_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT audit_logs_actor_consistent CHECK ((actor_type = 'user') = (actor_user_id IS NOT NULL))
            )
            SQL);

        DB::statement('CREATE INDEX audit_logs_org_occurred_index ON audit_logs (organization_id, occurred_at DESC, id DESC)');
        DB::statement('CREATE INDEX audit_logs_org_resource_index ON audit_logs (organization_id, resource_type, resource_id, occurred_at DESC)');
        DB::statement('CREATE INDEX audit_logs_org_actor_index ON audit_logs (organization_id, actor_user_id, occurred_at DESC)');
        DB::statement('CREATE INDEX audit_logs_environment_index ON audit_logs (environment_id, occurred_at DESC) WHERE environment_id IS NOT NULL');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION audit_logs_reject_mutation() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
              RAISE EXCEPTION 'audit_logs is append-only (% rejected)', TG_OP
                USING ERRCODE = 'insufficient_privilege';
            END $$;
            CREATE TRIGGER audit_logs_no_update_delete BEFORE UPDATE OR DELETE ON audit_logs
              FOR EACH ROW EXECUTE FUNCTION audit_logs_reject_mutation();
            CREATE TRIGGER audit_logs_no_truncate BEFORE TRUNCATE ON audit_logs
              FOR EACH STATEMENT EXECUTE FUNCTION audit_logs_reject_mutation();
            SQL);

        // Defence in depth when a separate runtime role exists (no-op otherwise).
        $role = (string) config('database.app_role', '');

        if ($role !== '') {
            AuditLogPrivileges::revokeMutationsIfRoleExists(DB::connection(), $role);
        }
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS audit_logs');
        DB::statement('DROP FUNCTION IF EXISTS audit_logs_reject_mutation()');
    }
};
