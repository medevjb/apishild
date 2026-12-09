<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 6 module 1 (docs/DOMAIN_MODEL.md §8.1, §8.2; ADR-0019): the `webhook_signature`
 * policy type and the `webhook_secrets` table. Reversible only while no
 * webhook_signature policy exists (the down migration refuses otherwise).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE policies DROP CONSTRAINT policies_type_valid');
        DB::statement('ALTER TABLE route_policies DROP CONSTRAINT route_policies_policy_type_valid');
        DB::statement('ALTER TABLE policies ALTER COLUMN type TYPE varchar(32)');
        DB::statement('ALTER TABLE route_policies ALTER COLUMN policy_type TYPE varchar(32)');
        DB::statement("ALTER TABLE policies ADD CONSTRAINT policies_type_valid CHECK (type IN ('rate_limit', 'ip', 'cors', 'webhook_signature'))");
        DB::statement("ALTER TABLE route_policies ADD CONSTRAINT route_policies_policy_type_valid CHECK (policy_type IN ('rate_limit', 'ip', 'cors', 'webhook_signature'))");

        DB::statement(<<<'SQL'
            CREATE TABLE webhook_secrets (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL REFERENCES organizations (id) ON DELETE RESTRICT,
                environment_id uuid NOT NULL,
                policy_id uuid NOT NULL,
                ciphertext text NOT NULL,
                fingerprint char(8) NOT NULL CONSTRAINT webhook_secrets_fingerprint_format CHECK (fingerprint ~ '^[0-9a-f]{8}$'),
                source varchar(16) NOT NULL CONSTRAINT webhook_secrets_source_valid CHECK (source IN ('generated', 'provided')),
                expires_at timestamptz(6) NULL,
                revoked_at timestamptz(6) NULL,
                revoked_reason varchar(16) NULL CONSTRAINT webhook_secrets_revoked_reason_valid CHECK (revoked_reason IN ('user', 'rotated', 'policy_deleted')),
                created_by uuid NULL REFERENCES users (id) ON DELETE SET NULL,
                created_at timestamptz(6) NOT NULL,
                updated_at timestamptz(6) NOT NULL,
                CONSTRAINT webhook_secrets_revocation_pair CHECK ((revoked_at IS NULL) = (revoked_reason IS NULL)),
                CONSTRAINT webhook_secrets_policy_fk FOREIGN KEY (policy_id, environment_id, organization_id)
                    REFERENCES policies (id, environment_id, organization_id) ON DELETE RESTRICT,
                CONSTRAINT webhook_secrets_environment_fk FOREIGN KEY (environment_id, organization_id)
                    REFERENCES environments (id, organization_id) ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE INDEX webhook_secrets_policy_created_index ON webhook_secrets (policy_id, created_at DESC, id DESC)');
        DB::statement('CREATE INDEX webhook_secrets_environment_id_index ON webhook_secrets (environment_id)');
        DB::statement('CREATE INDEX webhook_secrets_organization_id_index ON webhook_secrets (organization_id)');
    }

    public function down(): void
    {
        $count = DB::table('policies')->where('type', 'webhook_signature')->count();

        if ($count > 0) {
            throw new RuntimeException("Refusing to roll back: {$count} webhook_signature polic".($count === 1 ? 'y exists' : 'ies exist').' (DOMAIN_MODEL §8.1).');
        }

        DB::statement('DROP TABLE IF EXISTS webhook_secrets');
        DB::statement('ALTER TABLE route_policies DROP CONSTRAINT route_policies_policy_type_valid');
        DB::statement('ALTER TABLE policies DROP CONSTRAINT policies_type_valid');
        DB::statement('ALTER TABLE route_policies ALTER COLUMN policy_type TYPE varchar(16)');
        DB::statement('ALTER TABLE policies ALTER COLUMN type TYPE varchar(16)');
        DB::statement("ALTER TABLE policies ADD CONSTRAINT policies_type_valid CHECK (type IN ('rate_limit', 'ip', 'cors'))");
        DB::statement("ALTER TABLE route_policies ADD CONSTRAINT route_policies_policy_type_valid CHECK (policy_type IN ('rate_limit', 'ip', 'cors'))");
    }
};
