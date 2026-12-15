-- GATEWAY_CONTRACT §14.9, part 1 (cluster level). Exactly the SQL that
-- scripts/db/ensure-telemetry-role.sh runs (see gateway/COMPOSE_INTEGRATION.md
-- Phase 4). Run as the Postgres superuser:
--   psql -v ON_ERROR_STOP=1 -d postgres -f role-cluster.sql
-- with DB_TELEMETRY_PASSWORD and APISHIELD_DB in the environment (never argv).
\getenv telpw DB_TELEMETRY_PASSWORD
\getenv db APISHIELD_DB
SELECT format('CREATE ROLE apishield_telemetry LOGIN PASSWORD %L', :'telpw')
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'apishield_telemetry') \gexec
ALTER ROLE apishield_telemetry WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT
  NOREPLICATION NOBYPASSRLS CONNECTION LIMIT 8 PASSWORD :'telpw';
ALTER ROLE apishield_telemetry SET statement_timeout = '5s';
ALTER ROLE apishield_telemetry SET search_path = public;
GRANT CONNECT ON DATABASE :"db" TO apishield_telemetry;
