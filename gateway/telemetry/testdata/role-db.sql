-- GATEWAY_CONTRACT §14.9, part 2 (inside the application database). Run as
-- the Postgres superuser, after the migrations:
--   psql -v ON_ERROR_STOP=1 --single-transaction -d "$APISHIELD_DB" -f role-db.sql
GRANT USAGE ON SCHEMA public TO apishield_telemetry;
REVOKE ALL ON ALL TABLES IN SCHEMA public FROM apishield_telemetry;
REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM apishield_telemetry;
GRANT INSERT ON request_logs TO apishield_telemetry;
GRANT SELECT, INSERT, UPDATE ON metric_aggregates, telemetry_ingestion_stats TO apishield_telemetry;
GRANT SELECT (id, environment_id, organization_id) ON routes TO apishield_telemetry;
