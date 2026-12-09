<?php

return [

    /*
    | Host header allow-list (exact host names, no port). Requests with any other
    | Host are rejected with 400 in every environment, including local, to blunt
    | DNS-rebinding attacks against loopback ports (THREAT_MODEL T-WEB-10).
    | `backend` is the Compose service name used by the Next.js proxy.
    */
    'trusted_hosts' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('APP_TRUSTED_HOSTS', 'localhost,127.0.0.1,[::1],backend')),
    ))),

    /*
    | Platform operators allowed to open Horizon (review P5-02): explicit user ids
    | (UUIDs, immutable), comma-separated. Horizon shows every tenant's jobs, so no tenant
    | role grants it. Empty (the default) = nobody, in every environment.
    */
    'horizon_operator_user_ids' => array_values(array_filter(array_map(
        static fn (string $id): string => strtolower(trim($id)),
        explode(',', (string) env('APISHIELD_HORIZON_OPERATOR_USER_IDS', '')),
    ), static fn (string $id): bool => $id !== '')),

    'auth' => [
        // Failed logins allowed per (normalised email, client IP) within the decay window.
        'login_max_attempts' => (int) env('AUTH_LOGIN_MAX_ATTEMPTS', 5),
        'login_decay_seconds' => (int) env('AUTH_LOGIN_DECAY_SECONDS', 60),
        // Login attempts per normalised email regardless of client IP (the client IP can be
        // forged through a proxy; THREAT_MODEL R-06). A successful login clears it.
        'login_per_email_max_attempts' => (int) env('AUTH_LOGIN_PER_EMAIL_MAX_ATTEMPTS', 10),
        'login_per_email_decay_seconds' => (int) env('AUTH_LOGIN_PER_EMAIL_DECAY_SECONDS', 900),
        // Login requests allowed per client IP per minute (credential stuffing across emails).
        'login_per_ip_per_minute' => (int) env('AUTH_LOGIN_PER_IP_PER_MINUTE', 30),
    ],

    // Requests per minute per authenticated user (or IP) on /api/*.
    'api_rate_limit_per_minute' => (int) env('API_RATE_LIMIT_PER_MINUTE', 300),

    /*
    | Password for seeded demo users. Defaults to "password" only in local/testing;
    | the seeder refuses to run elsewhere unless DEMO_USER_PASSWORD is set, and
    | always refuses when APP_ENV=production.
    */
    'demo_user_password' => env('DEMO_USER_PASSWORD'),

    /*
    | Phase 3 API keys (GATEWAY_CONTRACT §13.5). The pepper is exactly 64 lower-case hex
    | characters (32 bytes, the HMAC key); processes that issue or sync keys refuse to boot
    | without a valid one (KEY-09). Never logged, stored or returned.
    */
    'api_keys' => [
        'pepper' => env('APISHIELD_API_KEY_PEPPER'),
        'redis_connection' => 'runtime',
    ],

    /*
    | Phase 6 webhook signing secrets (GATEWAY_CONTRACT §16.5, §16.6). The key is exactly 64
    | lower-case hex characters (32 bytes): the AES-256-GCM key of the Redis records and the
    | HMAC key of the fingerprints. Processes that store or sync secrets refuse to boot
    | without a valid one. Never logged, stored or returned.
    */
    'webhooks' => [
        'secret_key' => env('APISHIELD_WEBHOOK_SECRET_KEY'),
        'redis_connection' => 'runtime',
    ],

    /*
    | Phase 2 gateway (docs/GATEWAY_CONTRACT.md). The upstream destination policy is
    | platform configuration only; no API can change it (SSRF-05).
    */
    'gateway' => [
        'config_dir' => (string) env('APISHIELD_ENVOY_CONFIG_DIR', '/var/lib/apishield/envoy-config'),
        'admin_socket' => (string) env('APISHIELD_ENVOY_ADMIN_SOCKET', '/var/run/apishield/envoy-admin.sock'),
        // Per-call timeout for admin requests over the unix socket (contract §7: 2 s).
        'admin_timeout_seconds' => (int) env('APISHIELD_ENVOY_ADMIN_TIMEOUT_SECONDS', 2),
        'observe_timeout_seconds' => (int) env('APISHIELD_RECONCILE_OBSERVE_TIMEOUT_SECONDS', 15),
        'stale_seconds' => (int) env('APISHIELD_GATEWAY_STALE_SECONDS', 30),
        // Node recorded when the admin socket cannot be reached (bootstrap node.id / cluster).
        'node_id' => (string) env('APISHIELD_GATEWAY_NODE_ID', 'apishield-gateway-1'),
        'node_cluster' => (string) env('APISHIELD_GATEWAY_NODE_CLUSTER', 'apishield-gateway'),
        // Cache store for the global `gateway:reconcile` lock (null = default store; Redis in Compose).
        'lock_store' => env('APISHIELD_GATEWAY_LOCK_STORE'),
        // Queue for the reconciler (a single Horizon process, see config/horizon.php).
        'queue' => (string) env('APISHIELD_GATEWAY_QUEUE', 'gateway'),
        'upstream_allowed_hosts' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('APISHIELD_UPSTREAM_ALLOWED_HOSTS', '')),
        ), static fn (string $host): bool => $host !== '')),
        'upstream_allow_public' => (bool) env('APISHIELD_UPSTREAM_ALLOW_PUBLIC', false),
        // Synchronous DNS lookups at write/validate/publish/render time (contract §9 check 7).
        // Per-user budget for validate/publish/rollback (each does DNS lookups and rendering).
        'configuration_rate_limit_per_minute' => (int) env('APISHIELD_CONFIGURATION_RATE_LIMIT_PER_MINUTE', 30),
        'dns_timeout_seconds' => (int) env('APISHIELD_UPSTREAM_DNS_TIMEOUT_SECONDS', 2),
    ],

    /*
    | Phase 4 telemetry retention (DOMAIN_MODEL §7.6). Request logs 1-90 days, metric
    | aggregates and ingestion stats 1-400 days and never shorter than the log retention;
    | an invalid value stops the application from booting. Deleted by `telemetry:prune`.
    */
    'telemetry' => [
        'request_log_retention_days' => env('APISHIELD_REQUEST_LOG_RETENTION_DAYS', 7),
        'metric_retention_days' => env('APISHIELD_METRIC_RETENTION_DAYS', 30),
    ],

    /*
    | Phase 4 OpenAPI import (API.md §15.6): per-user budget for preview + apply.
    */
    'openapi_import_rate_limit_per_minute' => (int) env('APISHIELD_OPENAPI_IMPORT_RATE_LIMIT_PER_MINUTE', 10),

    /*
    | Phase 5: per-user budget for issuing API keys (create + rotate). Each issue writes a key
    | row and an audit row that are never deleted, plus a synchronous Redis write.
    */
    'api_key_issue_rate_limit_per_minute' => (int) env('APISHIELD_API_KEY_ISSUE_RATE_LIMIT_PER_MINUTE', 60),

];
