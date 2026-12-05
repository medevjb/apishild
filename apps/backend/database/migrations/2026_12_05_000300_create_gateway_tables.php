<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 2 gateway tables, exactly as specified in docs/DOMAIN_MODEL.md §5. Triggers and
 * runtime-role revocations are in the next migration.
 */
return new class extends Migration
{
    private const HOST_CHECK = "host ~ '^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$'";

    public function up(): void
    {
        $host = self::HOST_CHECK;

        DB::statement(<<<'SQL'
            CREATE TABLE services (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL REFERENCES organizations (id) ON DELETE RESTRICT,
                environment_id uuid NOT NULL,
                name varchar(120) NOT NULL CONSTRAINT services_name_not_blank CHECK (length(trim(name)) > 0),
                description text NULL CONSTRAINT services_description_length CHECK (char_length(description) <= 1000),
                protocol varchar(16) NOT NULL DEFAULT 'http1' CONSTRAINT services_protocol_valid CHECK (protocol IN ('http1')),
                connect_timeout_ms integer NOT NULL DEFAULT 2000 CONSTRAINT services_connect_timeout_range CHECK (connect_timeout_ms BETWEEN 100 AND 10000),
                request_timeout_ms integer NOT NULL DEFAULT 15000 CONSTRAINT services_request_timeout_range CHECK (request_timeout_ms BETWEEN 100 AND 300000),
                version integer NOT NULL DEFAULT 1 CONSTRAINT services_version_positive CHECK (version >= 1),
                created_at timestamptz(6) NOT NULL,
                updated_at timestamptz(6) NOT NULL,
                deleted_at timestamptz(6) NULL,
                CONSTRAINT services_id_organization_unique UNIQUE (id, organization_id),
                CONSTRAINT services_id_environment_organization_unique UNIQUE (id, environment_id, organization_id),
                CONSTRAINT services_environment_fk FOREIGN KEY (environment_id, organization_id)
                    REFERENCES environments (id, organization_id) ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE UNIQUE INDEX services_environment_name_unique ON services (environment_id, lower(name)) WHERE deleted_at IS NULL');
        DB::statement('CREATE INDEX services_environment_name_id_index ON services (environment_id, name, id) WHERE deleted_at IS NULL');
        DB::statement('CREATE INDEX services_organization_id_index ON services (organization_id)');

        DB::statement(<<<SQL
            CREATE TABLE upstream_targets (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL,
                service_id uuid NOT NULL,
                host varchar(253) NOT NULL CONSTRAINT upstream_targets_host_format CHECK ({$host}),
                port integer NOT NULL CONSTRAINT upstream_targets_port_range CHECK (port BETWEEN 1 AND 65535),
                weight smallint NOT NULL DEFAULT 100 CONSTRAINT upstream_targets_weight_range CHECK (weight BETWEEN 1 AND 100),
                created_at timestamptz(6) NOT NULL,
                CONSTRAINT upstream_targets_service_fk FOREIGN KEY (service_id, organization_id)
                    REFERENCES services (id, organization_id) ON DELETE CASCADE,
                CONSTRAINT upstream_targets_service_host_port_unique UNIQUE (service_id, host, port)
            )
            SQL);
        DB::statement('CREATE INDEX upstream_targets_organization_id_index ON upstream_targets (organization_id)');

        DB::statement(<<<'SQL'
            CREATE TABLE routes (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL REFERENCES organizations (id) ON DELETE RESTRICT,
                environment_id uuid NOT NULL,
                service_id uuid NOT NULL,
                name varchar(120) NOT NULL CONSTRAINT routes_name_not_blank CHECK (length(trim(name)) > 0),
                description text NULL CONSTRAINT routes_description_length CHECK (char_length(description) <= 1000),
                methods text[] NOT NULL,
                path_match varchar(8) NOT NULL CONSTRAINT routes_path_match_valid CHECK (path_match IN ('prefix', 'exact')),
                path varchar(512) NOT NULL,
                priority integer NOT NULL DEFAULT 0 CONSTRAINT routes_priority_range CHECK (priority BETWEEN 0 AND 1000),
                prefix_rewrite varchar(512) NULL,
                version integer NOT NULL DEFAULT 1 CONSTRAINT routes_version_positive CHECK (version >= 1),
                created_at timestamptz(6) NOT NULL,
                updated_at timestamptz(6) NOT NULL,
                deleted_at timestamptz(6) NULL,
                CONSTRAINT routes_methods_valid CHECK (
                  cardinality(methods) >= 1 AND (
                    methods = ARRAY['*']::text[]
                    OR (methods <@ ARRAY['DELETE','GET','HEAD','OPTIONS','PATCH','POST','PUT']::text[])
                  )),
                CONSTRAINT routes_path_format CHECK (
                  (path = '/' OR path ~ '^(/[A-Za-z0-9._~-]+)+/?$')
                  AND path !~ '(^|/)\.\.?(/|$)'
                  AND (path_match = 'exact' OR path = '/' OR right(path, 1) <> '/')),
                CONSTRAINT routes_prefix_rewrite_valid CHECK (
                  prefix_rewrite IS NULL OR (
                    path_match = 'prefix'
                    AND (prefix_rewrite = '/' OR prefix_rewrite ~ '^(/[A-Za-z0-9._~-]+)+$')
                    AND prefix_rewrite !~ '(^|/)\.\.?(/|$)'
                    AND prefix_rewrite <> path)),
                CONSTRAINT routes_id_organization_unique UNIQUE (id, organization_id),
                CONSTRAINT routes_environment_fk FOREIGN KEY (environment_id, organization_id)
                    REFERENCES environments (id, organization_id) ON DELETE RESTRICT,
                CONSTRAINT routes_service_fk FOREIGN KEY (service_id, environment_id, organization_id)
                    REFERENCES services (id, environment_id, organization_id) ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE UNIQUE INDEX routes_environment_name_unique ON routes (environment_id, lower(name)) WHERE deleted_at IS NULL');
        DB::statement('CREATE INDEX routes_environment_priority_id_index ON routes (environment_id, priority DESC, id) WHERE deleted_at IS NULL');
        DB::statement('CREATE INDEX routes_environment_name_id_index ON routes (environment_id, name, id) WHERE deleted_at IS NULL');
        DB::statement('CREATE INDEX routes_service_id_index ON routes (service_id) WHERE deleted_at IS NULL');
        DB::statement('CREATE INDEX routes_organization_id_index ON routes (organization_id)');

        DB::statement(<<<'SQL'
            CREATE TABLE configuration_versions (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL REFERENCES organizations (id) ON DELETE RESTRICT,
                environment_id uuid NOT NULL,
                number integer NOT NULL CONSTRAINT configuration_versions_number_positive CHECK (number >= 1),
                source varchar(16) NOT NULL CONSTRAINT configuration_versions_source_valid CHECK (source IN ('publish', 'rollback')),
                rolled_back_from_version_id uuid NULL,
                spec jsonb NOT NULL CONSTRAINT configuration_versions_spec_object CHECK (jsonb_typeof(spec) = 'object'),
                fragment text NOT NULL
                    CONSTRAINT configuration_versions_fragment_object CHECK (jsonb_typeof(fragment::jsonb) = 'object')
                    CONSTRAINT configuration_versions_fragment_size CHECK (octet_length(fragment) <= 262144),
                digest char(64) NOT NULL CONSTRAINT configuration_versions_digest_format CHECK (digest ~ '^[0-9a-f]{64}$'),
                renderer_version smallint NOT NULL CONSTRAINT configuration_versions_renderer_version_positive CHECK (renderer_version >= 1),
                note varchar(500) NULL,
                created_by_user_id uuid NULL REFERENCES users (id) ON DELETE RESTRICT,
                created_at timestamptz(6) NOT NULL,
                CONSTRAINT configuration_versions_id_env_org_unique UNIQUE (id, environment_id, organization_id),
                CONSTRAINT configuration_versions_environment_number_unique UNIQUE (environment_id, number),
                CONSTRAINT configuration_versions_environment_fk FOREIGN KEY (environment_id, organization_id)
                    REFERENCES environments (id, organization_id) ON DELETE RESTRICT,
                CONSTRAINT configuration_versions_rolled_back_from_fk FOREIGN KEY (rolled_back_from_version_id, environment_id, organization_id)
                    REFERENCES configuration_versions (id, environment_id, organization_id) ON DELETE RESTRICT,
                CONSTRAINT configuration_versions_rollback_source CHECK ((source = 'rollback') = (rolled_back_from_version_id IS NOT NULL))
            )
            SQL);
        DB::statement('CREATE INDEX configuration_versions_environment_digest_index ON configuration_versions (environment_id, digest)');

        DB::statement(<<<'SQL'
            CREATE TABLE configuration_deployments (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL REFERENCES organizations (id) ON DELETE RESTRICT,
                environment_id uuid NOT NULL,
                configuration_version_id uuid NOT NULL,
                kind varchar(16) NOT NULL CONSTRAINT configuration_deployments_kind_valid CHECK (kind IN ('publish', 'rollback')),
                state varchar(16) NOT NULL DEFAULT 'queued'
                    CONSTRAINT configuration_deployments_state_valid CHECK (state IN ('queued', 'writing', 'observing', 'applied', 'failed', 'superseded')),
                reason varchar(40) NULL CONSTRAINT configuration_deployments_reason_valid CHECK (reason IN (
                    'envoy_rejected', 'observe_timeout', 'gateway_unreachable', 'destination_not_allowed', 'digest_mismatch',
                    'limit_exceeded', 'environment_deleted', 'reconciler_interrupted', 'write_failed')),
                message varchar(500) NULL,
                rejected_resource varchar(8) NULL CONSTRAINT configuration_deployments_rejected_resource_valid CHECK (rejected_resource IN ('cds', 'rds')),
                composition_digest char(64) NULL CONSTRAINT configuration_deployments_composition_digest_format CHECK (composition_digest ~ '^[0-9a-f]{64}$'),
                composition jsonb NULL CONSTRAINT configuration_deployments_composition_array CHECK (composition IS NULL OR jsonb_typeof(composition) = 'array'),
                previous_applied_version_id uuid NULL,
                superseded_by_deployment_id uuid NULL,
                requested_by_user_id uuid NULL REFERENCES users (id) ON DELETE RESTRICT,
                queued_at timestamptz(6) NOT NULL,
                writing_at timestamptz(6) NULL,
                observing_at timestamptz(6) NULL,
                finished_at timestamptz(6) NULL,
                updated_at timestamptz(6) NOT NULL,
                CONSTRAINT configuration_deployments_id_env_org_unique UNIQUE (id, environment_id, organization_id),
                CONSTRAINT configuration_deployments_environment_fk FOREIGN KEY (environment_id, organization_id)
                    REFERENCES environments (id, organization_id) ON DELETE RESTRICT,
                CONSTRAINT configuration_deployments_version_fk FOREIGN KEY (configuration_version_id, environment_id, organization_id)
                    REFERENCES configuration_versions (id, environment_id, organization_id) ON DELETE RESTRICT,
                CONSTRAINT configuration_deployments_previous_version_fk FOREIGN KEY (previous_applied_version_id, environment_id, organization_id)
                    REFERENCES configuration_versions (id, environment_id, organization_id) ON DELETE RESTRICT,
                CONSTRAINT configuration_deployments_superseded_by_fk FOREIGN KEY (superseded_by_deployment_id, environment_id, organization_id)
                    REFERENCES configuration_deployments (id, environment_id, organization_id) ON DELETE RESTRICT,
                CONSTRAINT configuration_deployments_finished_terminal CHECK ((state IN ('applied', 'failed', 'superseded')) = (finished_at IS NOT NULL)),
                CONSTRAINT configuration_deployments_failed_reason CHECK ((state = 'failed') = (reason IS NOT NULL)),
                CONSTRAINT configuration_deployments_superseded_by CHECK ((state = 'superseded') = (superseded_by_deployment_id IS NOT NULL)),
                CONSTRAINT configuration_deployments_applied_composed CHECK (state <> 'applied' OR (composition_digest IS NOT NULL AND writing_at IS NOT NULL)),
                CONSTRAINT configuration_deployments_rejected_resource_reason CHECK (rejected_resource IS NULL OR reason = 'envoy_rejected')
            )
            SQL);
        DB::statement('CREATE INDEX configuration_deployments_history_index ON configuration_deployments (environment_id, queued_at DESC, id DESC)');
        DB::statement("CREATE INDEX configuration_deployments_queue_index ON configuration_deployments (queued_at, id) WHERE state = 'queued'");
        DB::statement("CREATE INDEX configuration_deployments_active_index ON configuration_deployments (environment_id) WHERE state IN ('queued', 'writing', 'observing')");
        DB::statement("CREATE INDEX configuration_deployments_applied_index ON configuration_deployments (environment_id, finished_at DESC, id DESC) WHERE state = 'applied'");
        DB::statement('CREATE INDEX configuration_deployments_composition_digest_index ON configuration_deployments (composition_digest) WHERE composition_digest IS NOT NULL');
        DB::statement("CREATE UNIQUE INDEX configuration_deployments_one_in_flight ON configuration_deployments ((true)) WHERE state IN ('writing', 'observing')");

        DB::statement(<<<'SQL'
            CREATE TABLE gateway_nodes (
                id uuid PRIMARY KEY,
                node_id varchar(128) NOT NULL CONSTRAINT gateway_nodes_node_id_format CHECK (node_id ~ '^[A-Za-z0-9._-]{1,128}$'),
                cluster varchar(128) NOT NULL,
                envoy_version varchar(128) NULL,
                server_state varchar(32) NULL,
                cds_version varchar(80) NULL,
                rds_version varchar(80) NULL,
                last_seen_at timestamptz(6) NULL,
                last_attempt_at timestamptz(6) NULL,
                last_error varchar(32) NULL CONSTRAINT gateway_nodes_last_error_valid CHECK (last_error IN ('socket_unreachable', 'timeout', 'bad_response')),
                created_at timestamptz(6) NOT NULL,
                updated_at timestamptz(6) NOT NULL,
                CONSTRAINT gateway_nodes_node_id_unique UNIQUE (node_id)
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE idempotency_keys (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL REFERENCES organizations (id) ON DELETE RESTRICT,
                environment_id uuid NOT NULL,
                user_id uuid NOT NULL REFERENCES users (id) ON DELETE CASCADE,
                endpoint varchar(64) NOT NULL CONSTRAINT idempotency_keys_endpoint_valid CHECK (endpoint IN ('configurations.publish', 'configurations.rollback')),
                key varchar(128) NOT NULL CONSTRAINT idempotency_keys_key_format CHECK (key ~ '^[A-Za-z0-9_-]{1,128}$'),
                request_hash char(64) NOT NULL,
                status varchar(16) NOT NULL CONSTRAINT idempotency_keys_status_valid CHECK (status IN ('processing', 'completed')),
                response_status smallint NULL,
                response_body jsonb NULL,
                created_at timestamptz(6) NOT NULL,
                expires_at timestamptz(6) NOT NULL,
                CONSTRAINT idempotency_keys_environment_fk FOREIGN KEY (environment_id, organization_id)
                    REFERENCES environments (id, organization_id) ON DELETE RESTRICT,
                CONSTRAINT idempotency_keys_scope_unique UNIQUE (user_id, environment_id, endpoint, key)
            )
            SQL);
        DB::statement('CREATE INDEX idempotency_keys_expires_at_index ON idempotency_keys (expires_at)');
    }

    public function down(): void
    {
        foreach (['idempotency_keys', 'gateway_nodes', 'configuration_deployments', 'configuration_versions', 'routes', 'upstream_targets', 'services'] as $table) {
            DB::statement("DROP TABLE IF EXISTS {$table}");
        }
    }
};
