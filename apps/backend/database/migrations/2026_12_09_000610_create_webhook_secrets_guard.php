<?php

use App\Support\Database\RuntimeRolePrivileges;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * webhook_secrets rows are never deleted, like api_keys (DOMAIN_MODEL §8.2): revocation is a
 * state change and the row stays as the audit anchor. DELETE and TRUNCATE raise; the runtime
 * role also loses both privileges where it exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION webhook_secrets_reject_delete() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
              RAISE EXCEPTION 'webhook_secrets rows cannot be deleted' USING ERRCODE = 'insufficient_privilege';
            END $$;
            CREATE TRIGGER webhook_secrets_no_delete BEFORE DELETE ON webhook_secrets
              FOR EACH ROW EXECUTE FUNCTION webhook_secrets_reject_delete();
            CREATE TRIGGER webhook_secrets_no_truncate BEFORE TRUNCATE ON webhook_secrets
              FOR EACH STATEMENT EXECUTE FUNCTION webhook_secrets_reject_delete();
            SQL);

        $role = (string) config('database.app_role', '');

        if ($role !== '') {
            RuntimeRolePrivileges::revokeIfRoleExists(DB::connection(), $role, 'webhook_secrets');
        }
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS webhook_secrets_no_truncate ON webhook_secrets;
            DROP TRIGGER IF EXISTS webhook_secrets_no_delete ON webhook_secrets;
            DROP FUNCTION IF EXISTS webhook_secrets_reject_delete();
            SQL);
    }
};
