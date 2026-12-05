#!/usr/bin/env bash
# Runs once, on first initialisation of the pgdata volume.
# Creates separate roles so the runtime app user cannot alter schema or drop the
# audit append-only trigger (THREAT_MODEL; owner decision 2026-12-05):
#   apishield_migrator  owns the database and runs migrations (DDL)
#   apishield_app       runtime: DML only, granted through default privileges
set -euo pipefail
: "${APISHIELD_DB:?}" "${DB_MIGRATION_PASSWORD:?}" "${DB_PASSWORD:?}"

psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname postgres \
  -v db="$APISHIELD_DB" -v migpw="$DB_MIGRATION_PASSWORD" -v apppw="$DB_PASSWORD" <<'SQL'
CREATE ROLE apishield_migrator LOGIN PASSWORD :'migpw';
CREATE ROLE apishield_app LOGIN PASSWORD :'apppw' NOSUPERUSER NOCREATEDB NOCREATEROLE;
CREATE DATABASE :"db" OWNER apishield_migrator;
REVOKE ALL ON DATABASE :"db" FROM PUBLIC;
GRANT CONNECT, TEMPORARY ON DATABASE :"db" TO apishield_app;
SQL

psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$APISHIELD_DB" <<'SQL'
REVOKE CREATE ON SCHEMA public FROM PUBLIC;
ALTER SCHEMA public OWNER TO apishield_migrator;
GRANT USAGE ON SCHEMA public TO apishield_app;
ALTER DEFAULT PRIVILEGES FOR ROLE apishield_migrator IN SCHEMA public
  GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO apishield_app;
ALTER DEFAULT PRIVILEGES FOR ROLE apishield_migrator IN SCHEMA public
  GRANT USAGE, SELECT ON SEQUENCES TO apishield_app;
SQL
