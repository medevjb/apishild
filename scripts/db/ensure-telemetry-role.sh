#!/usr/bin/env bash
# Creates or resyncs the least-privilege Postgres role used by the telemetry receiver
# (GATEWAY_CONTRACT §14.9). Runs in the telemetry-db-init one-shot after migrate, as the
# Postgres superuser. Idempotent: re-applies exactly this grant set on every run.
# The password is read with \getenv, never passed on a command line.
set -euo pipefail
: "${APISHIELD_DB:?}" "${DB_TELEMETRY_PASSWORD:?}"
if [[ ! "$DB_TELEMETRY_PASSWORD" =~ ^[A-Za-z0-9]{16,}$ ]]; then
  echo "DB_TELEMETRY_PASSWORD must be at least 16 alphanumeric characters (run make setup)." >&2
  exit 1
fi

psql -X -q -v ON_ERROR_STOP=1 -d postgres -f - <<'SQL'
\getenv telpw DB_TELEMETRY_PASSWORD
\getenv db APISHIELD_DB
SELECT format('CREATE ROLE apishield_telemetry LOGIN PASSWORD %L', :'telpw')
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'apishield_telemetry') \gexec
ALTER ROLE apishield_telemetry WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT
  NOREPLICATION NOBYPASSRLS CONNECTION LIMIT 8 PASSWORD :'telpw';
ALTER ROLE apishield_telemetry SET statement_timeout = '5s';
ALTER ROLE apishield_telemetry SET search_path = public;
GRANT CONNECT ON DATABASE :"db" TO apishield_telemetry;
SQL

psql -X -q -v ON_ERROR_STOP=1 --single-transaction -d "$APISHIELD_DB" -f - <<'SQL'  # --single-transaction needs -f
GRANT USAGE ON SCHEMA public TO apishield_telemetry;
REVOKE ALL ON ALL TABLES IN SCHEMA public FROM apishield_telemetry;
REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM apishield_telemetry;
GRANT INSERT ON request_logs TO apishield_telemetry;
GRANT SELECT, INSERT, UPDATE ON metric_aggregates, telemetry_ingestion_stats TO apishield_telemetry;
GRANT SELECT (id, environment_id, organization_id) ON routes TO apishield_telemetry;
SQL
echo "apishield_telemetry role ensured."
