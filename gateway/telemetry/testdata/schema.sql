-- Telemetry test schema (CI only; never applied to a real database).
--
-- The three Phase 4 tables are copied from docs/DOMAIN_MODEL.md §7.1, §7.2 and
-- §7.4 (names, types, constraints, indexes). The backend migration
-- 2026_12_xx_000500_create_telemetry_tables.php is the source of truth; if
-- they differ, the migration wins and this file must be updated.
--
-- routes, users, api_keys and audit_logs are minimal stand-ins (only the
-- columns the receiver reads, plus one column it must NOT read) so the role
-- grants of GATEWAY_CONTRACT §14.9 can be proven (TEL-14, TEL-19).
-- Used by: pg_integration_test.go (embedded) and gateway/envoy/ci/smoke-p4.sh.

CREATE TABLE IF NOT EXISTS routes (
  id uuid PRIMARY KEY,
  organization_id uuid NOT NULL,
  environment_id uuid NOT NULL,
  name varchar(120) NOT NULL DEFAULT 'route'
);
CREATE TABLE IF NOT EXISTS users (id uuid PRIMARY KEY, email text NOT NULL DEFAULT 'u@example.test');
CREATE TABLE IF NOT EXISTS api_keys (id uuid PRIMARY KEY, prefix char(8) NOT NULL DEFAULT 'AAAAAAAA');
CREATE TABLE IF NOT EXISTS audit_logs (id uuid PRIMARY KEY, action varchar(64) NOT NULL DEFAULT 'x');

CREATE TABLE IF NOT EXISTS request_logs (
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
  method varchar(8) NOT NULL,
  path text NOT NULL,
  path_truncated boolean NOT NULL DEFAULT false,
  has_query boolean NOT NULL,
  status smallint NOT NULL,
  status_class smallint NOT NULL,
  duration_us integer NOT NULL CHECK (duration_us >= 0),
  request_bytes bigint NOT NULL CHECK (request_bytes >= 0),
  response_bytes bigint NOT NULL CHECK (response_bytes >= 0),
  upstream_attempts smallint NULL CHECK (upstream_attempts BETWEEN 0 AND 100),
  response_flags varchar(128) NOT NULL DEFAULT '',
  response_code_details varchar(128) NULL,
  user_agent varchar(256) NULL,
  request_content_type varchar(128) NULL,
  response_content_type varchar(128) NULL,
  CONSTRAINT request_logs_method_valid CHECK (method IN ('GET','HEAD','POST','PUT','DELETE','CONNECT','OPTIONS','TRACE','PATCH','OTHER')),
  CONSTRAINT request_logs_path_length CHECK (char_length(path) BETWEEN 1 AND 1024),
  CONSTRAINT request_logs_status_range CHECK (status = 0 OR status BETWEEN 100 AND 599),
  CONSTRAINT request_logs_status_class CHECK (status_class = CASE WHEN status = 0 THEN 0 ELSE status / 100 END),
  CONSTRAINT request_logs_flags_format CHECK (response_flags ~ '^([A-Z]{2,5}(,[A-Z]{2,5})*)?$'),
  CONSTRAINT request_logs_details_format CHECK (response_code_details ~ '^[A-Za-z0-9_.{}\[\]:,-]{1,128}$')
);
CREATE INDEX IF NOT EXISTS request_logs_env_time_idx ON request_logs (environment_id, occurred_at DESC, id DESC);
CREATE INDEX IF NOT EXISTS request_logs_env_route_time_idx ON request_logs (environment_id, route_id, occurred_at DESC, id DESC);
CREATE INDEX IF NOT EXISTS request_logs_env_request_id_idx ON request_logs (environment_id, request_id);
CREATE INDEX IF NOT EXISTS request_logs_env_consumer_time_idx ON request_logs (environment_id, consumer_id, occurred_at DESC) WHERE consumer_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS request_logs_time_idx ON request_logs (occurred_at);

CREATE TABLE IF NOT EXISTS metric_aggregates (
  organization_id uuid NOT NULL,
  environment_id uuid NOT NULL,
  route_id uuid NOT NULL,
  bucket_start timestamptz(0) NOT NULL,
  status_class smallint NOT NULL CHECK (status_class BETWEEN 0 AND 5),
  boundary_set smallint NOT NULL DEFAULT 1,
  request_count bigint NOT NULL CHECK (request_count > 0),
  duration_sum_us bigint NOT NULL CHECK (duration_sum_us >= 0),
  bucket_counts bigint[] NOT NULL,
  updated_at timestamptz(6) NOT NULL DEFAULT now(),
  PRIMARY KEY (environment_id, route_id, bucket_start, status_class, boundary_set),
  CONSTRAINT metric_aggregates_boundary_set CHECK (boundary_set = 1),
  CONSTRAINT metric_aggregates_buckets_shape CHECK (array_ndims(bucket_counts) = 1 AND cardinality(bucket_counts) = 25
    AND array_position(bucket_counts, NULL) IS NULL AND 0 <= ALL(bucket_counts))
);
CREATE INDEX IF NOT EXISTS metric_aggregates_env_time_idx ON metric_aggregates (environment_id, bucket_start);
CREATE INDEX IF NOT EXISTS metric_aggregates_time_idx ON metric_aggregates (bucket_start);

CREATE TABLE IF NOT EXISTS telemetry_ingestion_stats (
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
    entries_received >= 0 AND entries_written >= 0 AND entries_unattributed >= 0 AND entries_invalid >= 0
    AND entries_dropped_queue_full >= 0 AND entries_dropped_db_error >= 0 AND entries_commit_unknown >= 0
    AND messages_rejected >= 0 AND batches_written >= 0 AND batches_failed >= 0)
);
CREATE INDEX IF NOT EXISTS telemetry_ingestion_stats_last_write_idx ON telemetry_ingestion_stats (last_write_at DESC);
