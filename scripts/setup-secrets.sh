#!/usr/bin/env bash
# Creates the root .env from .env.example with freshly generated local secrets,
# and the Redis ACL file. Idempotent: never overwrites an existing .env or ACL,
# so secrets are not rotated by accident (that would orphan encrypted data).
set -euo pipefail
cd "$(dirname "$0")/.."

rand() { openssl rand -hex 24; }

if [[ -f .env ]]; then
  echo ".env exists; leaving it unchanged."
else
  cp .env.example .env
  set_var() { # name value
    local tmp; tmp=$(mktemp)
    awk -v k="$1" -v v="$2" 'BEGIN{FS=OFS="="} $1==k{$0=k"="v} {print}' .env > "$tmp" && mv "$tmp" .env
  }
  set_var APP_KEY "base64:$(openssl rand -base64 32)"
  set_var POSTGRES_PASSWORD "$(rand)"
  set_var DB_PASSWORD "$(rand)"
  set_var DB_MIGRATION_PASSWORD "$(rand)"
  set_var REDIS_PASSWORD "$(rand)"
  set_var REDIS_HEALTH_PASSWORD "$(rand)"
  set_var APISHIELD_API_KEY_PEPPER "$(openssl rand -base64 32)"
  chmod 600 .env
  echo "Created .env with generated secrets."
fi

mkdir -p .secrets
if [[ -f .secrets/redis.acl ]]; then
  echo ".secrets/redis.acl exists; leaving it unchanged."
else
  # shellcheck disable=SC1091
  set -a; source .env; set +a
  sha() { printf '%s' "$1" | openssl dgst -sha256 -r | cut -d' ' -f1; }
  cat > .secrets/redis.acl <<ACL
user default off
user apishield_app on #$(sha "$REDIS_PASSWORD") ~* &* +@all -flushall -config -shutdown -debug -module -acl -replicaof -failover -monitor
user apishield_health on #$(sha "$REDIS_HEALTH_PASSWORD") +ping
ACL
  # Passwords are stored as SHA-256 hashes; the file must be readable by the redis user in the container.
  chmod 644 .secrets/redis.acl
  echo "Created .secrets/redis.acl."
fi
