#!/usr/bin/env bash
# Creates the root .env from .env.example with freshly generated local secrets,
# and the Redis ACL file. Idempotent: never overwrites an existing .env or ACL,
# so secrets are not rotated by accident (that would orphan encrypted data).
# Upgrades older files in place by adding only what is missing (Phase 3: the
# policy service's Redis user; Phase 4: the telemetry Postgres role and Grafana;
# Phase 6: the webhook secret key, and the apishield_policy ACL line, which is
# rewritten to the current contract line because it holds no credential of its own).
set -euo pipefail
cd "$(dirname "$0")/.."

rand() { openssl rand -hex 24; }

set_var() { # name value (replaces the line, or appends it if missing)
  local tmp; tmp=$(mktemp)
  if grep -q "^$1=" .env; then
    awk -v k="$1" -v v="$2" 'BEGIN{FS=OFS="="} $1==k{$0=k"="v} {print}' .env > "$tmp" && mv "$tmp" .env
  else
    cp .env "$tmp" && printf '%s=%s\n' "$1" "$2" >> "$tmp" && mv "$tmp" .env
  fi
  chmod 600 .env
}

if [[ -f .env ]]; then
  echo ".env exists; leaving existing values unchanged."
  if ! grep -q '^REDIS_POLICY_PASSWORD=.' .env; then
    set_var REDIS_POLICY_PASSWORD "$(rand)"
    echo "Added REDIS_POLICY_PASSWORD to .env."
  fi
  for var in DB_TELEMETRY_PASSWORD GRAFANA_ADMIN_PASSWORD; do
    if ! grep -q "^$var=." .env; then
      set_var "$var" "$(rand)"
      echo "Added $var to .env."
    fi
  done
else
  cp .env.example .env
  set_var APP_KEY "base64:$(openssl rand -base64 32)"
  set_var POSTGRES_PASSWORD "$(rand)"
  set_var DB_PASSWORD "$(rand)"
  set_var DB_MIGRATION_PASSWORD "$(rand)"
  set_var REDIS_PASSWORD "$(rand)"
  set_var REDIS_HEALTH_PASSWORD "$(rand)"
  set_var REDIS_POLICY_PASSWORD "$(rand)"
  set_var DB_TELEMETRY_PASSWORD "$(rand)"
  set_var GRAFANA_ADMIN_PASSWORD "$(rand)"
  # 64 lowercase hex chars (GATEWAY_CONTRACT §13.5.2); Laravel and the policy service
  # both refuse to start with any other format.
  set_var APISHIELD_API_KEY_PEPPER "$(openssl rand -hex 32)"
  chmod 600 .env
  echo "Created .env with generated secrets."
fi

# Webhook secret key (GATEWAY_CONTRACT §16.6): generated only when absent or empty in .env.
# An existing value is never replaced: records sealed under it would become undecryptable.
if ! grep -q '^APISHIELD_WEBHOOK_SECRET_KEY=.' .env; then
  set_var APISHIELD_WEBHOOK_SECRET_KEY "$(openssl rand -hex 32)"
  echo "Added APISHIELD_WEBHOOK_SECRET_KEY to .env."
fi

# shellcheck disable=SC1091
set -a; source .env; set +a
if [[ ! "${APISHIELD_API_KEY_PEPPER:-}" =~ ^[0-9a-f]{64}$ ]]; then
  echo "APISHIELD_API_KEY_PEPPER in .env must be 64 lowercase hex characters (openssl rand -hex 32)." >&2
  echo "Changing it invalidates every existing API key; replace it only if you have none." >&2
  exit 1
fi
if [[ ! "${APISHIELD_WEBHOOK_SECRET_KEY:-}" =~ ^[0-9a-f]{64}$ ]]; then
  echo "APISHIELD_WEBHOOK_SECRET_KEY in .env must be 64 lowercase hex characters (openssl rand -hex 32)." >&2
  echo "Changing it makes every stored webhook secret record undecryptable until the next resync." >&2
  exit 1
fi

sha() { printf '%s' "$1" | openssl dgst -sha256 -r | cut -d' ' -f1; }
# Policy service (GATEWAY_CONTRACT §16.6, PS-08): read-only API key and webhook secret records,
# read/write rate-limit counters and webhook replay markers, nothing else.
policy_acl() {
  echo "user apishield_policy on #$(sha "$REDIS_POLICY_PASSWORD") resetkeys %R~apikey:* %R~whsec:* ~rl:* resetchannels -@all +get +eval +evalsha +incr +pexpire +pttl +ping +hello +client|setinfo (~whreplay:* +set)"
}

mkdir -p .secrets
if [[ -f .secrets/redis.acl ]]; then
  echo ".secrets/redis.acl exists; leaving existing users unchanged."
  if ! grep -q '^user apishield_policy ' .secrets/redis.acl; then
    policy_acl >> .secrets/redis.acl
    echo "Added the apishield_policy user to .secrets/redis.acl (restart redis to load it)."
  else
    # Rewrite only the apishield_policy line (derived from REDIS_POLICY_PASSWORD, so this changes
    # no credential); every other line is copied byte for byte.
    want=$(policy_acl)
    if [[ "$(grep '^user apishield_policy ' .secrets/redis.acl)" != "$want" ]]; then
      tmp=$(mktemp .secrets/redis.acl.XXXXXX)
      LINE="$want" awk 'index($0, "user apishield_policy ") == 1 { print ENVIRON["LINE"]; next } { print }' .secrets/redis.acl > "$tmp"
      chmod 644 "$tmp"
      mv "$tmp" .secrets/redis.acl
      echo "Updated the apishield_policy line in .secrets/redis.acl (restart redis to load it)."
    fi
  fi
else
  cat > .secrets/redis.acl <<ACL
user default off
user apishield_app on #$(sha "$REDIS_PASSWORD") ~* &* +@all -flushall -config -shutdown -debug -module -acl -replicaof -failover -monitor
user apishield_health on #$(sha "$REDIS_HEALTH_PASSWORD") +ping
$(policy_acl)
ACL
  # Passwords are stored as SHA-256 hashes; the file must be readable by the redis user in the container.
  chmod 644 .secrets/redis.acl
  echo "Created .secrets/redis.acl."
fi
