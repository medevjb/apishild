<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 3 tables and column additions, exactly as specified in docs/DOMAIN_MODEL.md §6.
 * Forward-only; the api_keys guard trigger and runtime-role revocations are in the next
 * migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE consumers (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL REFERENCES organizations (id) ON DELETE RESTRICT,
                environment_id uuid NOT NULL,
                name varchar(120) NOT NULL CONSTRAINT consumers_name_not_blank CHECK (length(trim(name)) > 0),
                description text NULL CONSTRAINT consumers_description_length CHECK (char_length(description) <= 1000),
                version integer NOT NULL DEFAULT 1 CONSTRAINT consumers_version_positive CHECK (version >= 1),
                created_at timestamptz(6) NOT NULL,
                updated_at timestamptz(6) NOT NULL,
                deleted_at timestamptz(6) NULL,
                CONSTRAINT consumers_id_organization_unique UNIQUE (id, organization_id),
                CONSTRAINT consumers_id_environment_organization_unique UNIQUE (id, environment_id, organization_id),
                CONSTRAINT consumers_environment_fk FOREIGN KEY (environment_id, organization_id)
                    REFERENCES environments (id, organization_id) ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE UNIQUE INDEX consumers_environment_name_unique ON consumers (environment_id, lower(name)) WHERE deleted_at IS NULL');
        DB::statement('CREATE INDEX consumers_environment_name_id_index ON consumers (environment_id, name, id) WHERE deleted_at IS NULL');
        DB::statement('CREATE INDEX consumers_organization_id_index ON consumers (organization_id)');

        DB::statement(<<<'SQL'
            CREATE TABLE api_keys (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL REFERENCES organizations (id) ON DELETE RESTRICT,
                environment_id uuid NOT NULL,
                consumer_id uuid NOT NULL,
                name varchar(120) NOT NULL CONSTRAINT api_keys_name_not_blank CHECK (length(trim(name)) > 0),
                env_tag char(8) NOT NULL CONSTRAINT api_keys_env_tag_format CHECK (env_tag ~ '^[0-9a-f]{8}$'),
                prefix char(8) NOT NULL CONSTRAINT api_keys_prefix_format CHECK (prefix ~ '^[0-9A-Za-z]{8}$'),
                digest char(64) NOT NULL CONSTRAINT api_keys_digest_format CHECK (digest ~ '^[0-9a-f]{64}$'),
                pepper_version smallint NOT NULL DEFAULT 1 CONSTRAINT api_keys_pepper_version_positive CHECK (pepper_version >= 1),
                expires_at timestamptz(6) NULL,
                revoked_at timestamptz(6) NULL,
                revoked_reason varchar(16) NULL CONSTRAINT api_keys_revoked_reason_valid CHECK (revoked_reason IN ('user', 'rotated', 'consumer_deleted')),
                rotated_from_key_id uuid NULL,
                created_by_user_id uuid NOT NULL REFERENCES users (id) ON DELETE RESTRICT,
                revoked_by_user_id uuid NULL REFERENCES users (id) ON DELETE RESTRICT,
                created_at timestamptz(6) NOT NULL,
                updated_at timestamptz(6) NOT NULL,
                CONSTRAINT api_keys_id_environment_organization_unique UNIQUE (id, environment_id, organization_id),
                CONSTRAINT api_keys_consumer_fk FOREIGN KEY (consumer_id, environment_id, organization_id)
                    REFERENCES consumers (id, environment_id, organization_id) ON DELETE RESTRICT,
                CONSTRAINT api_keys_environment_fk FOREIGN KEY (environment_id, organization_id)
                    REFERENCES environments (id, organization_id) ON DELETE RESTRICT,
                CONSTRAINT api_keys_rotated_from_fk FOREIGN KEY (rotated_from_key_id, environment_id, organization_id)
                    REFERENCES api_keys (id, environment_id, organization_id) ON DELETE RESTRICT,
                CONSTRAINT api_keys_revocation_pair CHECK ((revoked_at IS NULL) = (revoked_reason IS NULL)),
                CONSTRAINT api_keys_revoked_by_requires_revocation CHECK (revoked_by_user_id IS NULL OR revoked_at IS NOT NULL)
            )
            SQL);
        DB::statement('CREATE UNIQUE INDEX api_keys_environment_prefix_unique ON api_keys (environment_id, prefix)');
        DB::statement('CREATE UNIQUE INDEX api_keys_digest_unique ON api_keys (digest)');
        DB::statement('CREATE UNIQUE INDEX api_keys_rotated_from_unique ON api_keys (rotated_from_key_id) WHERE rotated_from_key_id IS NOT NULL');
        DB::statement('CREATE INDEX api_keys_consumer_created_index ON api_keys (consumer_id, created_at DESC, id DESC)');
        DB::statement('CREATE INDEX api_keys_environment_active_index ON api_keys (environment_id) WHERE revoked_at IS NULL');
        DB::statement('CREATE INDEX api_keys_organization_id_index ON api_keys (organization_id)');

        DB::statement(<<<'SQL'
            CREATE TABLE jwt_issuers (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL REFERENCES organizations (id) ON DELETE RESTRICT,
                environment_id uuid NOT NULL,
                name varchar(120) NOT NULL CONSTRAINT jwt_issuers_name_not_blank CHECK (length(trim(name)) > 0),
                description text NULL CONSTRAINT jwt_issuers_description_length CHECK (char_length(description) <= 1000),
                issuer varchar(512) NOT NULL CONSTRAINT jwt_issuers_issuer_format CHECK (issuer ~ '^[\x21-\x7E]+$'),
                audiences text[] NOT NULL,
                algorithms text[] NOT NULL CONSTRAINT jwt_issuers_algorithms_valid CHECK (
                    cardinality(algorithms) >= 1 AND algorithms <@ ARRAY['RS256','RS384','RS512','ES256','ES384','PS256']::text[]),
                clock_skew_seconds smallint NOT NULL DEFAULT 60 CONSTRAINT jwt_issuers_clock_skew_range CHECK (clock_skew_seconds BETWEEN 0 AND 300),
                jwks_source varchar(8) NOT NULL CONSTRAINT jwt_issuers_jwks_source_valid CHECK (jwks_source IN ('inline', 'url')),
                jwks_url varchar(2048) NULL CONSTRAINT jwt_issuers_jwks_url_https CHECK (jwks_url IS NULL OR jwks_url ~ '^https://'),
                jwks jsonb NOT NULL CONSTRAINT jwt_issuers_jwks_object CHECK (jsonb_typeof(jwks) = 'object'),
                jwks_digest char(64) NOT NULL CONSTRAINT jwt_issuers_jwks_digest_format CHECK (jwks_digest ~ '^[0-9a-f]{64}$'),
                jwks_key_count smallint NOT NULL CONSTRAINT jwt_issuers_jwks_key_count_range CHECK (jwks_key_count BETWEEN 1 AND 20),
                jwks_fetched_at timestamptz(6) NULL,
                jwks_last_attempt_at timestamptz(6) NULL,
                jwks_last_error varchar(32) NULL CONSTRAINT jwt_issuers_jwks_last_error_valid CHECK (jwks_last_error IN (
                    'not_https', 'port_not_allowed', 'internal_name', 'ip_denied_range', 'resolves_to_denied_range', 'unresolvable',
                    'connect_failed', 'tls_failed', 'timeout', 'redirect_not_allowed', 'http_status', 'too_large', 'invalid_json',
                    'invalid_jwks', 'no_usable_keys', 'too_many_keys')),
                version integer NOT NULL DEFAULT 1 CONSTRAINT jwt_issuers_version_positive CHECK (version >= 1),
                created_at timestamptz(6) NOT NULL,
                updated_at timestamptz(6) NOT NULL,
                deleted_at timestamptz(6) NULL,
                CONSTRAINT jwt_issuers_audiences_valid CHECK (
                  cardinality(audiences) BETWEEN 1 AND 5
                  AND array_to_string(audiences, E'\n') ~ '^[\x21-\x7E]{1,255}[\x21-\x7E]?(\n[\x21-\x7E]{1,255}[\x21-\x7E]?)*$'),
                CONSTRAINT jwt_issuers_source_url CHECK ((jwks_source = 'url') = (jwks_url IS NOT NULL)),
                CONSTRAINT jwt_issuers_fetch_fields CHECK (jwks_source = 'url' OR (jwks_fetched_at IS NULL AND jwks_last_attempt_at IS NULL AND jwks_last_error IS NULL)),
                CONSTRAINT jwt_issuers_id_organization_unique UNIQUE (id, organization_id),
                CONSTRAINT jwt_issuers_id_environment_organization_unique UNIQUE (id, environment_id, organization_id),
                CONSTRAINT jwt_issuers_environment_fk FOREIGN KEY (environment_id, organization_id)
                    REFERENCES environments (id, organization_id) ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE UNIQUE INDEX jwt_issuers_environment_name_unique ON jwt_issuers (environment_id, lower(name)) WHERE deleted_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX jwt_issuers_environment_issuer_unique ON jwt_issuers (environment_id, issuer) WHERE deleted_at IS NULL');
        DB::statement('CREATE INDEX jwt_issuers_environment_name_id_index ON jwt_issuers (environment_id, name, id) WHERE deleted_at IS NULL');
        DB::statement("CREATE INDEX jwt_issuers_refresh_index ON jwt_issuers (jwks_last_attempt_at) WHERE jwks_source = 'url' AND deleted_at IS NULL");
        DB::statement('CREATE INDEX jwt_issuers_organization_id_index ON jwt_issuers (organization_id)');

        DB::statement(<<<'SQL'
            CREATE TABLE policies (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL REFERENCES organizations (id) ON DELETE RESTRICT,
                environment_id uuid NOT NULL,
                type varchar(16) NOT NULL CONSTRAINT policies_type_valid CHECK (type IN ('rate_limit', 'ip', 'cors')),
                name varchar(120) NOT NULL CONSTRAINT policies_name_not_blank CHECK (length(trim(name)) > 0),
                description text NULL CONSTRAINT policies_description_length CHECK (char_length(description) <= 1000),
                config jsonb NOT NULL CONSTRAINT policies_config_object CHECK (jsonb_typeof(config) = 'object'),
                version integer NOT NULL DEFAULT 1 CONSTRAINT policies_version_positive CHECK (version >= 1),
                created_at timestamptz(6) NOT NULL,
                updated_at timestamptz(6) NOT NULL,
                deleted_at timestamptz(6) NULL,
                CONSTRAINT policies_id_organization_unique UNIQUE (id, organization_id),
                CONSTRAINT policies_id_environment_organization_unique UNIQUE (id, environment_id, organization_id),
                CONSTRAINT policies_id_type_unique UNIQUE (id, type),
                CONSTRAINT policies_environment_fk FOREIGN KEY (environment_id, organization_id)
                    REFERENCES environments (id, organization_id) ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE UNIQUE INDEX policies_environment_name_unique ON policies (environment_id, lower(name)) WHERE deleted_at IS NULL');
        DB::statement('CREATE INDEX policies_environment_type_name_id_index ON policies (environment_id, type, name, id) WHERE deleted_at IS NULL');
        DB::statement('CREATE INDEX policies_organization_id_index ON policies (organization_id)');

        // §6.6 / §6.7: column additions (existing rows get the documented defaults).
        DB::statement(<<<'SQL'
            ALTER TABLE services
                ADD COLUMN health_check jsonb NULL
                    CONSTRAINT services_health_check_object CHECK (health_check IS NULL OR jsonb_typeof(health_check) = 'object')
            SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE routes
                ADD COLUMN auth varchar(8) NOT NULL DEFAULT 'none'
                    CONSTRAINT routes_auth_valid CHECK (auth IN ('none', 'api_key', 'jwt')),
                ADD COLUMN jwt_issuer_id uuid NULL,
                ADD COLUMN retries jsonb NULL
                    CONSTRAINT routes_retries_object CHECK (retries IS NULL OR jsonb_typeof(retries) = 'object'),
                ADD CONSTRAINT routes_jwt_issuer_pair CHECK ((auth = 'jwt') = (jwt_issuer_id IS NOT NULL)),
                ADD CONSTRAINT routes_retries_safe_methods CHECK (
                    retries IS NULL OR methods <@ ARRAY['GET','HEAD','OPTIONS']::text[]),
                ADD CONSTRAINT routes_id_environment_organization_unique UNIQUE (id, environment_id, organization_id),
                ADD CONSTRAINT routes_jwt_issuer_fk FOREIGN KEY (jwt_issuer_id, environment_id, organization_id)
                    REFERENCES jwt_issuers (id, environment_id, organization_id) ON DELETE RESTRICT
            SQL);
        DB::statement('CREATE INDEX routes_jwt_issuer_id_index ON routes (jwt_issuer_id) WHERE jwt_issuer_id IS NOT NULL AND deleted_at IS NULL');

        DB::statement(<<<'SQL'
            CREATE TABLE route_policies (
                route_id uuid NOT NULL,
                policy_id uuid NOT NULL,
                policy_type varchar(16) NOT NULL CONSTRAINT route_policies_policy_type_valid CHECK (policy_type IN ('rate_limit', 'ip', 'cors')),
                organization_id uuid NOT NULL,
                environment_id uuid NOT NULL,
                created_at timestamptz(6) NOT NULL,
                CONSTRAINT route_policies_pkey PRIMARY KEY (route_id, policy_id),
                CONSTRAINT route_policies_route_type_unique UNIQUE (route_id, policy_type),
                CONSTRAINT route_policies_route_fk FOREIGN KEY (route_id, environment_id, organization_id)
                    REFERENCES routes (id, environment_id, organization_id) ON DELETE RESTRICT,
                CONSTRAINT route_policies_policy_fk FOREIGN KEY (policy_id, environment_id, organization_id)
                    REFERENCES policies (id, environment_id, organization_id) ON DELETE RESTRICT,
                CONSTRAINT route_policies_policy_type_fk FOREIGN KEY (policy_id, policy_type)
                    REFERENCES policies (id, type) ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE INDEX route_policies_policy_id_index ON route_policies (policy_id)');

        // §6.8: the ECDS file can be the rejected resource.
        DB::statement('ALTER TABLE configuration_deployments DROP CONSTRAINT configuration_deployments_rejected_resource_valid');
        DB::statement("ALTER TABLE configuration_deployments ADD CONSTRAINT configuration_deployments_rejected_resource_valid CHECK (rejected_resource IN ('cds', 'rds', 'jwt'))");
    }

    public function down(): void
    {
        // Forward-only in every deployed environment; down() exists for local test resets.
        DB::statement('ALTER TABLE configuration_deployments DROP CONSTRAINT configuration_deployments_rejected_resource_valid');
        DB::statement("ALTER TABLE configuration_deployments ADD CONSTRAINT configuration_deployments_rejected_resource_valid CHECK (rejected_resource IN ('cds', 'rds'))");
        DB::statement('DROP TABLE IF EXISTS route_policies');
        DB::statement('DROP INDEX IF EXISTS routes_jwt_issuer_id_index');
        DB::statement('ALTER TABLE routes DROP CONSTRAINT IF EXISTS routes_jwt_issuer_fk, DROP CONSTRAINT IF EXISTS routes_id_environment_organization_unique, DROP CONSTRAINT IF EXISTS routes_retries_safe_methods, DROP CONSTRAINT IF EXISTS routes_jwt_issuer_pair, DROP COLUMN IF EXISTS retries, DROP COLUMN IF EXISTS jwt_issuer_id, DROP COLUMN IF EXISTS auth');
        DB::statement('ALTER TABLE services DROP COLUMN IF EXISTS health_check');

        foreach (['policies', 'jwt_issuers', 'api_keys', 'consumers'] as $table) {
            DB::statement("DROP TABLE IF EXISTS {$table}");
        }
    }
};
