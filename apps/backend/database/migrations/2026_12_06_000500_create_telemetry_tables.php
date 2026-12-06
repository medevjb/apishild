<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 4 telemetry tables, gateway_nodes columns and the audit action index, exactly as
 * specified in docs/DOMAIN_MODEL.md §7 (ADR-0017).
 *
 * - request_logs, metric_aggregates and telemetry_ingestion_stats are written only by the
 *   telemetry receiver (Postgres role apishield_telemetry, GATEWAY_CONTRACT §14.9). The role
 *   and its grants are created by scripts/db/ensure-telemetry-role.sh, never here: the
 *   migrator has no CREATEROLE.
 * - No foreign keys on request_logs / metric_aggregates (ADR-0017 §24): high-volume,
 *   insert-only, retention-deleted; the ids come from the receiver's routes lookup.
 * - No partitioning (ADR-0017 §23).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE request_logs (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                organization_id uuid NOT NULL,
                environment_id uuid NOT NULL,
                route_id uuid NOT NULL,
                service_id uuid NULL,
                consumer_id uuid NULL,
                jwt_sub varchar(256) NULL,
                occurred_at timestamptz(6) NOT NULL,
                ingested_at timestamptz(6) NOT NULL DEFAULT now(),
                request_id uuid NOT NULL,
                method varchar(8) NOT NULL
                    CONSTRAINT request_logs_method_valid CHECK (method IN ('GET','HEAD','POST','PUT','DELETE','CONNECT','OPTIONS','TRACE','PATCH','OTHER')),
                path text NOT NULL CONSTRAINT request_logs_path_length CHECK (char_length(path) BETWEEN 1 AND 1024),
                path_truncated boolean NOT NULL DEFAULT false,
                has_query boolean NOT NULL,
                status smallint NOT NULL CONSTRAINT request_logs_status_range CHECK (status = 0 OR status BETWEEN 100 AND 599),
                status_class smallint NOT NULL
                    CONSTRAINT request_logs_status_class CHECK (status_class = CASE WHEN status = 0 THEN 0 ELSE status / 100 END),
                duration_us integer NOT NULL CONSTRAINT request_logs_duration_non_negative CHECK (duration_us >= 0),
                request_bytes bigint NOT NULL CONSTRAINT request_logs_request_bytes_non_negative CHECK (request_bytes >= 0),
                response_bytes bigint NOT NULL CONSTRAINT request_logs_response_bytes_non_negative CHECK (response_bytes >= 0),
                upstream_attempts smallint NULL CONSTRAINT request_logs_upstream_attempts_range CHECK (upstream_attempts BETWEEN 0 AND 100),
                response_flags varchar(128) NOT NULL DEFAULT ''
                    CONSTRAINT request_logs_flags_format CHECK (response_flags ~ '^([A-Z]{2,5}(,[A-Z]{2,5})*)?$'),
                response_code_details varchar(128) NULL
                    CONSTRAINT request_logs_details_format CHECK (response_code_details ~ '^[A-Za-z0-9_.{}\[\]:,-]{1,128}$'),
                user_agent varchar(256) NULL,
                request_content_type varchar(128) NULL,
                response_content_type varchar(128) NULL
            )
            SQL);
        DB::statement('CREATE INDEX request_logs_env_time_idx ON request_logs (environment_id, occurred_at DESC, id DESC)');
        DB::statement('CREATE INDEX request_logs_env_route_time_idx ON request_logs (environment_id, route_id, occurred_at DESC, id DESC)');
        DB::statement('CREATE INDEX request_logs_env_request_id_idx ON request_logs (environment_id, request_id)');
        DB::statement('CREATE INDEX request_logs_env_consumer_time_idx ON request_logs (environment_id, consumer_id, occurred_at DESC) WHERE consumer_id IS NOT NULL');
        DB::statement('CREATE INDEX request_logs_time_idx ON request_logs (occurred_at)');

        DB::statement(<<<'SQL'
            CREATE TABLE metric_aggregates (
                organization_id uuid NOT NULL,
                environment_id uuid NOT NULL,
                route_id uuid NOT NULL,
                bucket_start timestamptz(0) NOT NULL,
                status_class smallint NOT NULL CONSTRAINT metric_aggregates_status_class_range CHECK (status_class BETWEEN 0 AND 5),
                boundary_set smallint NOT NULL DEFAULT 1 CONSTRAINT metric_aggregates_boundary_set CHECK (boundary_set = 1),
                request_count bigint NOT NULL CONSTRAINT metric_aggregates_request_count_positive CHECK (request_count > 0),
                duration_sum_us bigint NOT NULL CONSTRAINT metric_aggregates_duration_sum_non_negative CHECK (duration_sum_us >= 0),
                bucket_counts bigint[] NOT NULL CONSTRAINT metric_aggregates_buckets_shape CHECK (
                    array_ndims(bucket_counts) = 1
                    AND cardinality(bucket_counts) = 25
                    AND array_position(bucket_counts, NULL) IS NULL
                    AND 0 <= ALL (bucket_counts)
                ),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT metric_aggregates_pkey PRIMARY KEY (environment_id, route_id, bucket_start, status_class, boundary_set)
            )
            SQL);
        DB::statement('CREATE INDEX metric_aggregates_env_time_idx ON metric_aggregates (environment_id, bucket_start)');
        DB::statement('CREATE INDEX metric_aggregates_time_idx ON metric_aggregates (bucket_start)');

        DB::statement(<<<'SQL'
            CREATE TABLE telemetry_ingestion_stats (
                bucket_start timestamptz(0) PRIMARY KEY,
                entries_received bigint NOT NULL DEFAULT 0,
                entries_written bigint NOT NULL DEFAULT 0,
                entries_unattributed bigint NOT NULL DEFAULT 0,
                entries_invalid bigint NOT NULL DEFAULT 0,
                entries_dropped_queue_full bigint NOT NULL DEFAULT 0,
                entries_dropped_db_error bigint NOT NULL DEFAULT 0,
                entries_commit_unknown bigint NOT NULL DEFAULT 0,
                messages_rejected bigint NOT NULL DEFAULT 0,
                batches_written bigint NOT NULL DEFAULT 0,
                batches_failed bigint NOT NULL DEFAULT 0,
                last_write_at timestamptz(6) NOT NULL,
                CONSTRAINT telemetry_ingestion_stats_non_negative CHECK (
                    entries_received >= 0 AND entries_written >= 0 AND entries_unattributed >= 0
                    AND entries_invalid >= 0 AND entries_dropped_queue_full >= 0 AND entries_dropped_db_error >= 0
                    AND entries_commit_unknown >= 0 AND messages_rejected >= 0 AND batches_written >= 0
                    AND batches_failed >= 0
                )
            )
            SQL);
        DB::statement('CREATE INDEX telemetry_ingestion_stats_last_write_idx ON telemetry_ingestion_stats (last_write_at DESC)');

        // §7.5: Envoy access-log counters observed by the heartbeat (GATEWAY_CONTRACT §14.8).
        DB::statement('ALTER TABLE gateway_nodes ADD COLUMN als_logs_dropped bigint NULL, ADD COLUMN als_flush_failed bigint NULL, ADD COLUMN als_last_loss_at timestamptz NULL');

        // §7.5: action filter of the audit read API.
        DB::statement('CREATE INDEX audit_logs_org_action_time_idx ON audit_logs (organization_id, action, occurred_at DESC, id DESC)');
    }

    public function down(): void
    {
        // Forward-only in every deployed environment; down() exists for local test resets.
        DB::statement('DROP INDEX IF EXISTS audit_logs_org_action_time_idx');
        DB::statement('ALTER TABLE gateway_nodes DROP COLUMN IF EXISTS als_last_loss_at, DROP COLUMN IF EXISTS als_flush_failed, DROP COLUMN IF EXISTS als_logs_dropped');

        foreach (['telemetry_ingestion_stats', 'metric_aggregates', 'request_logs'] as $table) {
            DB::statement("DROP TABLE IF EXISTS {$table}");
        }
    }
};
