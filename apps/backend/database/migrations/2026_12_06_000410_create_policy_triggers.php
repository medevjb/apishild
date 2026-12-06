<?php

use App\Support\Database\RuntimeRolePrivileges;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Credential-immutability guard on api_keys (docs/DOMAIN_MODEL.md §6.2, TEST_MATRIX KEY-02).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION api_keys_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
              IF TG_OP <> 'UPDATE' THEN
                RAISE EXCEPTION 'api_keys rows cannot be deleted' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF (NEW.id, NEW.organization_id, NEW.environment_id, NEW.consumer_id, NEW.env_tag, NEW.prefix,
                  NEW.digest, NEW.pepper_version, NEW.rotated_from_key_id, NEW.created_by_user_id, NEW.created_at)
                 IS DISTINCT FROM
                 (OLD.id, OLD.organization_id, OLD.environment_id, OLD.consumer_id, OLD.env_tag, OLD.prefix,
                  OLD.digest, OLD.pepper_version, OLD.rotated_from_key_id, OLD.created_by_user_id, OLD.created_at) THEN
                RAISE EXCEPTION 'api_keys credential columns are immutable' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF OLD.revoked_at IS NOT NULL AND (NEW.revoked_at IS DISTINCT FROM OLD.revoked_at
                  OR NEW.expires_at IS DISTINCT FROM OLD.expires_at) THEN
                RAISE EXCEPTION 'revoked api key is immutable' USING ERRCODE = 'insufficient_privilege';
              END IF;
              IF NEW.expires_at IS DISTINCT FROM OLD.expires_at AND NOT (
                   NEW.expires_at IS NOT NULL AND (OLD.expires_at IS NULL OR NEW.expires_at <= OLD.expires_at)) THEN
                RAISE EXCEPTION 'api key expiry can only be shortened' USING ERRCODE = 'check_violation';
              END IF;
              RETURN NEW;
            END $$;
            CREATE TRIGGER api_keys_guard_update BEFORE UPDATE OR DELETE ON api_keys
              FOR EACH ROW EXECUTE FUNCTION api_keys_guard();
            CREATE TRIGGER api_keys_no_truncate BEFORE TRUNCATE ON api_keys
              FOR EACH STATEMENT EXECUTE FUNCTION api_keys_guard();
            SQL);

        $role = (string) config('database.app_role', '');

        if ($role !== '') {
            RuntimeRolePrivileges::revokeIfRoleExists(DB::connection(), $role, 'api_keys');
        }
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS api_keys_no_truncate ON api_keys;
            DROP TRIGGER IF EXISTS api_keys_guard_update ON api_keys;
            DROP FUNCTION IF EXISTS api_keys_guard();
            SQL);
    }
};
