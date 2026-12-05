<?php

use App\Support\Database\RuntimeRolePrivileges;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Append-only trigger on configuration_versions and the state-machine guard on
 * configuration_deployments (docs/DOMAIN_MODEL.md §5.4, §5.6, TEST_MATRIX CFG-18).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION configuration_versions_reject_mutation() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
              RAISE EXCEPTION 'configuration_versions is append-only (% rejected)', TG_OP
                USING ERRCODE = 'insufficient_privilege';
            END $$;
            CREATE TRIGGER configuration_versions_no_update_delete BEFORE UPDATE OR DELETE ON configuration_versions
              FOR EACH ROW EXECUTE FUNCTION configuration_versions_reject_mutation();
            CREATE TRIGGER configuration_versions_no_truncate BEFORE TRUNCATE ON configuration_versions
              FOR EACH STATEMENT EXECUTE FUNCTION configuration_versions_reject_mutation();

            CREATE OR REPLACE FUNCTION configuration_deployments_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
              IF TG_OP <> 'UPDATE' THEN
                RAISE EXCEPTION 'configuration_deployments rows cannot be deleted' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF (NEW.id, NEW.organization_id, NEW.environment_id, NEW.configuration_version_id, NEW.kind,
                  NEW.queued_at, NEW.requested_by_user_id, NEW.previous_applied_version_id)
                 IS DISTINCT FROM
                 (OLD.id, OLD.organization_id, OLD.environment_id, OLD.configuration_version_id, OLD.kind,
                  OLD.queued_at, OLD.requested_by_user_id, OLD.previous_applied_version_id) THEN
                RAISE EXCEPTION 'configuration_deployments identity columns are immutable' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF NEW.state IS DISTINCT FROM OLD.state AND NOT (
                   (OLD.state = 'queued'    AND NEW.state IN ('writing','failed','superseded')) OR
                   (OLD.state = 'writing'   AND NEW.state IN ('observing','applied','failed'))   OR
                   (OLD.state = 'observing' AND NEW.state IN ('applied','failed'))) THEN
                RAISE EXCEPTION 'illegal deployment transition % -> %', OLD.state, NEW.state USING ERRCODE = 'check_violation';
              END IF;
              IF OLD.state IN ('applied','failed','superseded') THEN
                RAISE EXCEPTION 'terminal deployment is immutable' USING ERRCODE = 'insufficient_privilege';
              END IF;
              RETURN NEW;
            END $$;
            CREATE TRIGGER configuration_deployments_guard_update BEFORE UPDATE OR DELETE ON configuration_deployments
              FOR EACH ROW EXECUTE FUNCTION configuration_deployments_guard();
            CREATE TRIGGER configuration_deployments_no_truncate BEFORE TRUNCATE ON configuration_deployments
              FOR EACH STATEMENT EXECUTE FUNCTION configuration_deployments_guard();
            SQL);

        $role = (string) config('database.app_role', '');

        if ($role !== '') {
            RuntimeRolePrivileges::revokeIfRoleExists(DB::connection(), $role, 'configuration_versions');
            RuntimeRolePrivileges::revokeIfRoleExists(DB::connection(), $role, 'configuration_deployments');
        }
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS configuration_deployments_no_truncate ON configuration_deployments;
            DROP TRIGGER IF EXISTS configuration_deployments_guard_update ON configuration_deployments;
            DROP FUNCTION IF EXISTS configuration_deployments_guard();
            DROP TRIGGER IF EXISTS configuration_versions_no_truncate ON configuration_versions;
            DROP TRIGGER IF EXISTS configuration_versions_no_update_delete ON configuration_versions;
            DROP FUNCTION IF EXISTS configuration_versions_reject_mutation();
            SQL);
    }
};
