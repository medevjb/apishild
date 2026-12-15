/**
 * GENERATED FILE - do not edit by hand.
 * Source: docs/openapi.yaml. Regenerate with `npm run api:types`;
 * CI runs `npm run api:check` to make sure this file matches the contract.
 */

export interface paths {
    "/api/v1/audit-logs/{audit_log}": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                audit_log: components["parameters"]["AuditLogId"];
            };
            cookie?: never;
        };
        /**
         * Get one audit log row with its redacted before/after
         * @description Owner or admin of the row's organization. Rows without an organization, and rows of
         *     organizations the user is not a member of, are 404. Editors and viewers of the
         *     organization get 403.
         */
        get: operations["getAuditLog"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/auth/login": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Sign in with email and password
         * @description Starts an authenticated session and regenerates the session ID. Unknown email and wrong
         *     password produce the same 422 `invalid_credentials` response. Throttled per
         *     (normalised email, client IP).
         */
        post: operations["login"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/auth/logout": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Sign out
         * @description Invalidates the session and rotates the CSRF token.
         */
        post: operations["logout"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/configurations/{configuration}": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                configuration: components["parameters"]["ConfigurationId"];
            };
            cookie?: never;
        };
        /** Get a configuration version with its snapshot */
        get: operations["getConfigurationVersion"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/configurations/{configuration}/diff": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                configuration: components["parameters"]["ConfigurationId"];
            };
            cookie?: never;
        };
        /**
         * Structured diff between two versions of one environment
         * @description Changes **from** `against` **to** `{configuration}`. `against` defaults to the version
         *     with `number - 1` (or the empty configuration for number 1). `against` must belong to
         *     the same environment; otherwise 422 `validation_failed` on `against` (identical message
         *     for unknown and other-tenant IDs).
         */
        get: operations["diffConfigurationVersions"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/consumers/{consumer}": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                consumer: components["parameters"]["ConsumerId"];
            };
            cookie?: never;
        };
        /**
         * Get a consumer
         * @description Any member.
         */
        get: operations["getConsumer"];
        put?: never;
        post?: never;
        /**
         * Delete a consumer and revoke its keys
         * @description Owner, admin or editor. Soft delete. Every active key of the consumer is revoked in the same
         *     transaction (`revoked_reason = consumer_deleted`) and removed from the gateway's runtime state
         *     after commit. Takes effect at the gateway without a publish. Audited as `consumer.deleted` plus
         *     one `api_key.revoked` per key.
         */
        delete: operations["deleteConsumer"];
        options?: never;
        head?: never;
        /**
         * Update a consumer
         * @description Owner, admin or editor. Requires current `version`. Audited as `consumer.updated`.
         */
        patch: operations["updateConsumer"];
        trace?: never;
    };
    "/api/v1/consumers/{consumer}/keys": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                consumer: components["parameters"]["ConsumerId"];
            };
            cookie?: never;
        };
        /**
         * List API keys of a consumer
         * @description Any member. Metadata only: the secret is never returned after creation. Default sort `-created_at`.
         */
        get: operations["listApiKeys"];
        put?: never;
        /**
         * Create an API key (secret shown once)
         * @description Owner, admin or editor. Returns the full key in `data.secret` **once**; it is never
         *     retrievable again (FR-05). Format `ask_{env_tag}_{prefix}_{secret}`
         *     (docs/GATEWAY_CONTRACT.md §13.5). The key works at the gateway as soon as `meta.propagation`
         *     is `synced`; `pending` means the runtime store will be updated by a retrying job. More than 10
         *     active keys on the consumer → 422 `limit_exceeded` (`details.limit = active_keys_per_consumer`).
         *     A deleted consumer is 404. Audited as `api_key.created` (prefix only).
         *
         *     Throttled: a per-user budget of 60 key issues (create + rotate) per minute.
         */
        post: operations["createApiKey"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/deployments/{deployment}": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                deployment: components["parameters"]["DeploymentId"];
            };
            cookie?: never;
        };
        /**
         * Get a deployment (poll target after publish/rollback)
         * @description Any member. While the state is `queued`, `writing` or `observing` the response carries
         *     `Retry-After: 1`. States and reasons: docs/GATEWAY_CONTRACT.md §7–§8.
         */
        get: operations["getDeployment"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/environments/{environment}": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        /** Get an environment */
        get: operations["getEnvironment"];
        put?: never;
        post?: never;
        /**
         * Delete an environment
         * @description Owner or admin. Soft delete. Phase 2: 409 `environment_published` while a deployment
         *     is in flight or the current applied configuration is non-empty (to unpublish, delete
         *     routes and services, publish, wait for `applied`). Audited as `environment.deleted`.
         */
        delete: operations["deleteEnvironment"];
        options?: never;
        head?: never;
        /**
         * Update an environment
         * @description Owner or admin. Slug is immutable. Requires current `version`. Audited as `environment.updated`.
         */
        patch: operations["updateEnvironment"];
        trace?: never;
    };
    "/api/v1/environments/{environment}/configurations": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        /**
         * Configuration version history of an environment
         * @description Any member. Default sort `-number`. Snapshots are not included (use `GET /configurations/{id}`).
         */
        get: operations["listConfigurationVersions"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/environments/{environment}/configurations/publish": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Publish the current draft
         * @description Owner, admin or editor. Requires `Idempotency-Key`. In one transaction under the
         *     environment publish lock: validate, render, create an immutable configuration version
         *     (`source: publish`), create a `queued` deployment, write audit
         *     `configuration.published`; then enqueue the reconciler. Returns **202** with the
         *     deployment; poll `GET /deployments/{id}`.
         *
         *     Errors: draft invalid → 422 `configuration_invalid` with `details.problems`
         *     (same items as validate). Candidate digest equal to the effective version → 409
         *     `no_changes` (`details.configuration_version_id`). Idempotency: missing/invalid key →
         *     400 `idempotency_key_required`; same key + different body → 422
         *     `idempotency_key_reused`; same key in flight → 409 `idempotency_key_in_flight`;
         *     same key + same body → original status and body replayed.
         *     Another deployment in flight for this environment is **not** an error: the new one
         *     queues and older still-queued ones become `superseded`.
         */
        post: operations["publishConfiguration"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/environments/{environment}/configurations/rollback": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Roll back to a prior configuration version
         * @description Owner, admin or editor. Requires `Idempotency-Key`. `configuration_version_id` must be
         *     a version of **this** environment; any other ID (other environment, other tenant,
         *     unknown) → 422 `validation_failed` on `configuration_version_id` with one identical
         *     message. The version's `spec` is copied into a **new** version (`source: rollback`,
         *     `rolled_back_from_version_id` set), re-validated with the current rules (destinations,
         *     limits, hostname) and re-rendered, then deployed exactly like publish. History is never
         *     mutated. Rollback does **not** change the draft (services/routes tables); after a
         *     rollback, validate shows the draft's difference from the rolled-back config.
         *     Audited as `configuration.rolled_back`. Error codes as for publish
         *     (`configuration_invalid`, `no_changes`, idempotency codes).
         */
        post: operations["rollbackConfiguration"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/environments/{environment}/configurations/validate": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Validate the current draft (no side effects)
         * @description Any member. Runs the full domain validation of the environment's current services and
         *     routes (schema, references, collisions, limits, destination rules with live DNS
         *     resolution), renders the fragment and diffs it against the environment's
         *     **effective** version (in-flight deployment if any, else current applied;
         *     docs/DOMAIN_MODEL.md §5.6). Writes nothing, creates no audit row. An invalid draft
         *     is a successful validation call: **200 with `valid: false`** and `problems`.
         *     Request body is ignored (send `{}`).
         */
        post: operations["validateConfiguration"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/environments/{environment}/consumers": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        /**
         * List consumers in an environment
         * @description Any member. Default sort `name`. `q` searches name.
         */
        get: operations["listConsumers"];
        put?: never;
        /**
         * Create a consumer
         * @description Owner, admin or editor. Name unique (case-insensitive) within the environment (409 `conflict`
         *     on a lost race, 422 on a known duplicate). More than 1000 consumers → 422 `limit_exceeded`
         *     (`details.limit = consumers`). Consumers are runtime state: no publish is needed. Audited as
         *     `consumer.created`.
         */
        post: operations["createConsumer"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/environments/{environment}/deployments": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        /**
         * Deployments of an environment
         * @description Any member. Default sort `-queued_at`.
         */
        get: operations["listDeployments"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/environments/{environment}/gateway-nodes": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        /**
         * Gateway nodes as seen by this environment (desired vs applied)
         * @description Any member. One entry per Envoy node (one in Phase 2), projected through this
         *     environment. `status` is never `healthy` while `stale` is true. Rules:
         *     docs/GATEWAY_CONTRACT.md §11. Sorted by `node_id`.
         */
        get: operations["listGatewayNodes"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/environments/{environment}/jwt-issuers": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        /**
         * List JWT issuers in an environment
         * @description Any member. Default sort `name`.
         */
        get: operations["listJwtIssuers"];
        put?: never;
        /**
         * Create a JWT issuer
         * @description Owner, admin or editor. `jwks_source: inline` requires `jwks` (pasted JWKS, ≤ 64 KiB);
         *     `jwks_source: url` requires `jwks_url` (https, port 443, public addresses only), which is fetched
         *     synchronously through the SSRF-safe client (5 s): failure → 422 `jwks_fetch_failed` with
         *     `details.reason`. The JWKS is normalised before storage (private members and `oct` keys
         *     removed; docs/GATEWAY_CONTRACT.md §13.4.6.1); no usable key → 422 `jwks_invalid`. `issuer` is
         *     unique per environment. More than 20 issuers → 422 `limit_exceeded`. Audited as
         *     `jwt_issuer.created`.
         *
         *     Throttled with validate/publish: a per-user budget of 30 outbound-fetch calls per minute (429 before any DNS lookup or connection).
         */
        post: operations["createJwtIssuer"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/environments/{environment}/metrics": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        /**
         * Request counts, error rates and latency percentiles from real traffic
         * @description Any member. Computed from `metric_aggregates` (minute buckets written by the telemetry
         *     receiver from the same rows as the request logs). Give either `range` (default `1h`, the
         *     window ending now) or both `from` and `to` (at most 30 days apart). The window is aligned
         *     to the granularity: `from` is floored and `to` is ceiled. `granularity` defaults by window
         *     length (≤ 1 h → `1m`, ≤ 24 h → `5m`, ≤ 7 d → `1h`, else `1d`); more than 1,440 points →
         *     422 `too_many_points`. Percentiles are computed by summing histogram buckets and
         *     interpolating inside the bucket that holds the rank; they are `null` with reason
         *     `insufficient_samples` below `min_samples` (100) observations. `group_by=route` returns
         *     per-route totals in `groups` (no time points); otherwise `series` holds time points (one
         *     series, or one per status class).
         */
        get: operations["getEnvironmentMetrics"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/environments/{environment}/openapi-imports/apply": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Create selected proposed routes in the draft (nothing is published)
         * @description Owner, admin or editor. Re-send the same `document`, `format` and `path_prefix` as the
         *     preview, its `document_sha256`, the target `service_id` (a non-deleted service of this
         *     environment) and the selected proposal `key`s. The server parses the document again with
         *     the same limits, rejects a digest that differs from the SHA-256 of the document bytes
         *     (422 `document_digest_mismatch`), recomputes the proposals, and creates every selected
         *     route in one transaction under the environment lock. A key that is unknown or whose
         *     proposal is not `ready` → 422 `validation_failed` on `routes.N.key`. A collision found now
         *     → 409 `route_conflict` and nothing is created; more than 200 routes → 422
         *     `limit_exceeded`. Created routes have `auth: none`, `priority: 0`, no policies and no
         *     retries, and reach the gateway only after a publish. Audited as one `route.created` per
         *     route plus one `openapi_import.applied`.
         */
        post: operations["applyOpenApiImport"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/environments/{environment}/openapi-imports/preview": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Parse a local OpenAPI document and propose routes (no side effects)
         * @description Owner, admin or editor. Nothing is stored. The document is sent as text (JSON or YAML,
         *     OpenAPI 3.0.x or 3.1.x). Limits are checked in this order, each before the next step:
         *     document size ≤ 1,048,576 UTF-8 bytes (413 `document_too_large`), then parsing with YAML
         *     aliases (`yaml_alias_not_allowed`) and custom tags (`yaml_tag_not_allowed`) rejected,
         *     depth ≤ 64 (`document_too_deep`), ≤ 100,000 nodes, ≤ 500 paths and ≤ 1,000 operations
         *     (`too_many_operations`), every `$ref` a local `#/` pointer (`external_ref_not_allowed`;
         *     nothing is fetched or opened), then OpenAPI structure (`invalid_openapi`). Each proposal is
         *     validated against the route grammar and checked for collisions with existing routes, but
         *     nothing is created. Text from the document (titles, summaries, operation ids) is returned
         *     as plain strings and must be rendered as text. Throttled to 10 import requests per minute
         *     per user (429). See docs/API.md §15.5.
         */
        post: operations["previewOpenApiImport"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/environments/{environment}/policies": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        /**
         * List policies in an environment
         * @description Any member. Default sort `name`.
         */
        get: operations["listPolicies"];
        put?: never;
        /**
         * Create a policy
         * @description Owner, admin or editor. `type` is `rate_limit`, `ip`, `cors` or `webhook_signature` and cannot
         *     change later (a `webhook_signature` policy's `config.provider` cannot change either).
         *     `config` is validated against the type's schema (docs/DOMAIN_MODEL.md §6.4): non-canonical
         *     CIDRs → 422 `cidr_not_canonical`; `*` origin with credentials → 422 `cors_credentials_wildcard`.
         *     More than 100 policies → 422 `limit_exceeded`. A policy affects the gateway only when attached
         *     to a route (`policy_ids`) and the environment is published. Audited as `policy.created`.
         */
        post: operations["createPolicy"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/environments/{environment}/request-logs": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        /**
         * List gateway request logs of an environment
         * @description Any member. Rows come only from real gateway traffic, ingested from Envoy's access log by
         *     the telemetry receiver (docs/GATEWAY_CONTRACT.md §14). Sort `-occurred_at` (default) or
         *     `occurred_at`, then `id`. The time window defaults to the last 24 hours; `to - from` may be
         *     at most 31 days and `from` must be before `to` (otherwise 422 `invalid_time_range`). Bodies,
         *     query strings and header values other than user agent and content types are never stored.
         *     `meta.telemetry` reports ingestion health; when `loss_detected` is true the list may be
         *     incomplete. Filters naming IDs of another environment or tenant simply match nothing.
         */
        get: operations["listRequestLogs"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/environments/{environment}/routes": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        /**
         * List routes in an environment
         * @description Any member may list. Default sort `-priority` (then `id`). The exact gateway evaluation
         *     order (priority desc, exact before prefix, longer path first, id) is defined in
         *     docs/GATEWAY_CONTRACT.md §5.2.
         */
        get: operations["listRoutes"];
        put?: never;
        /**
         * Create a route
         * @description Owner, admin or editor. `service_id` must be a non-deleted service in the **same
         *     environment** (otherwise 422 on `service_id`, identical for other tenants' IDs).
         *     Collisions (same priority, path_match and path, overlapping methods) → 409
         *     `route_conflict` with `details.conflicts`. More than 200 routes → 422
         *     `limit_exceeded`. Audited as `route.created`.
         */
        post: operations["createRoute"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/environments/{environment}/services": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        /**
         * List services in an environment
         * @description Any member may list. Default sort `name`. `q` searches name.
         */
        get: operations["listServices"];
        put?: never;
        /**
         * Create a service with its upstream targets
         * @description Owner, admin or editor. Name unique (case-insensitive) within the environment.
         *     Every target passes the destination rules (docs/GATEWAY_CONTRACT.md §9): a failing
         *     target returns 422 `destination_not_allowed` with `fields["targets.N.host"]` and
         *     `details.targets[] = {index, reason}`. More than 50 services → 422 `limit_exceeded`.
         *     Creating a service does not change the gateway until the environment is published.
         *     Audited as `service.created`.
         */
        post: operations["createService"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/jwt-issuers/{issuer}": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                issuer: components["parameters"]["JwtIssuerId"];
            };
            cookie?: never;
        };
        /**
         * Get a JWT issuer
         * @description Any member. `jwks` contains public keys only.
         */
        get: operations["getJwtIssuer"];
        put?: never;
        post?: never;
        /**
         * Delete a JWT issuer
         * @description Owner, admin or editor. Soft delete. 409 `resource_in_use` while referenced by a non-deleted
         *     route (`details.route_ids`). Audited as `jwt_issuer.deleted`.
         */
        delete: operations["deleteJwtIssuer"];
        options?: never;
        head?: never;
        /**
         * Update a JWT issuer
         * @description Owner, admin or editor. Requires current `version`. Switching to `url` fetches synchronously
         *     (422 `jwks_fetch_failed`, nothing saved); switching to `inline` requires `jwks`. Changes reach
         *     the gateway on the next publish (the applied version keeps its keys). Audited as
         *     `jwt_issuer.updated`.
         *
         *     Throttled with validate/publish: a per-user budget of 30 outbound-fetch calls per minute (429 before any DNS lookup or connection).
         */
        patch: operations["updateJwtIssuer"];
        trace?: never;
    };
    "/api/v1/jwt-issuers/{issuer}/refresh-keys": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                issuer: components["parameters"]["JwtIssuerId"];
            };
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Fetch the JWKS of a url-sourced issuer now
         * @description Owner, admin or editor. Synchronous fetch through the SSRF-safe client (same rules as create).
         *     Success → 200 with the issuer (`jwks_fetched_at` updated; `version` bumped and audited as
         *     `jwt_issuer.keys_refreshed` only if the keys changed). Failure → 422 `jwks_fetch_failed`;
         *     the stored keys are kept and `jwks_last_error` is set. An `inline` issuer → 409
         *     `jwks_source_inline`. New keys reach the gateway on the next publish. The scheduler runs the
         *     same refresh every 15 minutes.
         *
         *     Throttled with validate/publish: a per-user budget of 30 outbound-fetch calls per minute.
         */
        post: operations["refreshJwtIssuerKeys"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/keys/{key}": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                key: components["parameters"]["ApiKeyId"];
            };
            cookie?: never;
        };
        /**
         * Get API key metadata
         * @description Any member. Never contains the secret or the digest.
         */
        get: operations["getApiKey"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/keys/{key}/revoke": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                key: components["parameters"]["ApiKeyId"];
            };
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Revoke an API key
         * @description Owner, admin or editor. Idempotent: revoking a revoked key returns 200 with the unchanged
         *     key and writes no second audit row. Takes effect at the gateway without a publish; target ≤ 5 s
         *     after this response when `meta.propagation` is `synced` (docs/GATEWAY_CONTRACT.md §13.5.4).
         *     Audited as `api_key.revoked`.
         */
        post: operations["revokeApiKey"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/keys/{key}/rotate": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                key: components["parameters"]["ApiKeyId"];
            };
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Rotate an API key
         * @description Owner, admin or editor. Creates a new key for the same consumer (secret shown once in
         *     `data.key.secret`) and either revokes the old key immediately (`old_key_expires_at` null or
         *     absent) or shortens its expiry to `old_key_expires_at` (> now + 60 s, ≤ now + 7 days). Only an
         *     active key can be rotated (409 `key_not_active`), and only once (409 `key_already_rotated`).
         *     Audited as `api_key.rotated`.
         *
         *     Throttled: a per-user budget of 60 key issues (create + rotate) per minute. With `old_key_expires_at` set, the old key stays active, so the consumer limit applies: at 10 active keys the answer is 422 `limit_exceeded` (`details.limit` = `active_keys_per_consumer`). Immediate revocation is always allowed.
         */
        post: operations["rotateApiKey"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/me": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /** Current user and memberships */
        get: operations["getMe"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/memberships/{membership}": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                membership: components["parameters"]["MembershipId"];
            };
            cookie?: never;
        };
        get?: never;
        put?: never;
        post?: never;
        /**
         * Remove a member (or leave)
         * @description Owners may remove anyone; admins may remove non-owner members; any member may remove
         *     their own membership. The last owner cannot be removed (409 `last_owner`).
         *     Audited as `membership.removed`.
         */
        delete: operations["removeMembership"];
        options?: never;
        head?: never;
        /**
         * Change a member's role
         * @description Owners may set any role. Admins may change roles among admin/editor/viewer for
         *     non-owner members only and cannot grant `owner` (403). The last owner cannot be
         *     demoted (409 `last_owner`). Audited as `membership.role_changed`.
         */
        patch: operations["updateMembershipRole"];
        trace?: never;
    };
    "/api/v1/organizations": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /**
         * List organizations the user belongs to
         * @description Default sort `name`. Only organizations with a membership are returned.
         */
        get: operations["listOrganizations"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/organizations/{organization}": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                organization: components["parameters"]["OrganizationId"];
            };
            cookie?: never;
        };
        /** Get an organization */
        get: operations["getOrganization"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/organizations/{organization}/audit-logs": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                organization: components["parameters"]["OrganizationId"];
            };
            cookie?: never;
        };
        /**
         * List the organization's audit log
         * @description Owner or admin (editor and viewer → 403; non-members → 404). Returns only rows of this
         *     organization; user-level rows without an organization (`auth.*`) are never listed. Sort
         *     `-occurred_at` (default) or `occurred_at`, then `id`. `to - from` at most 366 days. Items
         *     omit `before`/`after`; fetch one row for them.
         */
        get: operations["listAuditLogs"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/organizations/{organization}/memberships": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                organization: components["parameters"]["OrganizationId"];
            };
            cookie?: never;
        };
        /**
         * List members of an organization
         * @description Any member may list. Default sort `created_at`. `q` searches user name and email.
         */
        get: operations["listMemberships"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/organizations/{organization}/projects": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                organization: components["parameters"]["OrganizationId"];
            };
            cookie?: never;
        };
        /**
         * List projects in an organization
         * @description Any member may list. Default sort `name`.
         */
        get: operations["listProjects"];
        put?: never;
        /**
         * Create a project
         * @description Owner or admin. Slug unique within the organization. Audited as `project.created`.
         */
        post: operations["createProject"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/policies/{policy}": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                policy: components["parameters"]["PolicyId"];
            };
            cookie?: never;
        };
        /**
         * Get a policy
         * @description Any member.
         */
        get: operations["getPolicy"];
        put?: never;
        post?: never;
        /**
         * Delete a policy
         * @description Owner, admin or editor. Soft delete. 409 `resource_in_use` while attached to a non-deleted
         *     route (`details.route_ids`, sorted). Audited as `policy.deleted`.
         */
        delete: operations["deletePolicy"];
        options?: never;
        head?: never;
        /**
         * Update a policy
         * @description Owner, admin or editor. Requires current `version`. `config` replaces the whole config and is
         *     validated against the existing `type` (a config of another type → 422). If the policy is
         *     attached, the attachment rules are re-checked against every attached route
         *     (`rate_limit_requires_auth`, `cors_requires_options`). Changes reach the gateway on the next
         *     publish. Audited as `policy.updated`.
         */
        patch: operations["updatePolicy"];
        trace?: never;
    };
    "/api/v1/policies/{policy}/webhook-secrets": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                policy: components["parameters"]["PolicyId"];
            };
            cookie?: never;
        };
        /**
         * List signing secrets of a webhook_signature policy
         * @description Any member. Metadata only (fingerprint, source, status, expiry): the value is never returned
         *     after creation. Default sort `-created_at`. A policy of another type → 404.
         */
        get: operations["listWebhookSecrets"];
        put?: never;
        /**
         * Add or rotate a signing secret
         * @description Owner, admin or editor. Exactly one of `secret` (paste the value your provider issued) or
         *     `generate: true` (server generates it; only `github` and `standard_webhooks`, otherwise 422
         *     `validation_failed` on `generate`). The policy's current secret (the active one without an
         *     expiry) is revoked (`revoked_reason = rotated`) or, with `previous_expires_at`, kept valid until
         *     then (> now + 60 s, ≤ now + 7 days). More than 2 active secrets afterwards → 422
         *     `limit_exceeded` (`details.limit = webhook_secrets`, `details.max = 2`).
         *
         *     Secret rules by provider: `github`, `stripe`, `slack`: 16–512 printable ASCII characters, no
         *     whitespace (`stripe` must start with `whsec_`); `standard_webhooks`: `whsec_` + standard base64
         *     decoding to 24–64 bytes. A generated value is returned in `data.secret` **once**
         *     (`github`: 64 hex characters; `standard_webhooks`: `whsec_` + base64 of 32 random bytes); a pasted
         *     value is never echoed. Takes effect at the gateway without a publish once
         *     `meta.propagation` is `synced` (docs/GATEWAY_CONTRACT.md §16.5). Audited as
         *     `webhook_secret.created` (fingerprint only), plus `webhook_secret.revoked` for a revoked
         *     predecessor.
         *
         *     Throttled: shares the per-user budget of 60 credential issues per minute with API keys.
         */
        post: operations["createWebhookSecret"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/projects/{project}": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                project: components["parameters"]["ProjectId"];
            };
            cookie?: never;
        };
        /** Get a project */
        get: operations["getProject"];
        put?: never;
        post?: never;
        /**
         * Delete a project
         * @description Owner or admin. Soft delete. Rejected with 409 `resource_not_empty` while the project
         *     still has environments. Audited as `project.deleted`.
         */
        delete: operations["deleteProject"];
        options?: never;
        head?: never;
        /**
         * Update a project
         * @description Owner or admin. Slug is immutable. Requires current `version`. Audited as `project.updated`.
         */
        patch: operations["updateProject"];
        trace?: never;
    };
    "/api/v1/projects/{project}/environments": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                project: components["parameters"]["ProjectId"];
            };
            cookie?: never;
        };
        /**
         * List environments in a project
         * @description Any member may list. Default sort `name`.
         */
        get: operations["listEnvironments"];
        put?: never;
        /**
         * Create an environment
         * @description Owner or admin. Slug unique within the project. Audited as `environment.created`.
         */
        post: operations["createEnvironment"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/request-logs/{request_log}": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                request_log: components["parameters"]["RequestLogId"];
            };
            cookie?: never;
        };
        /**
         * Get one request log
         * @description Any member of the owning organization. Same representation as the list.
         */
        get: operations["getRequestLog"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/api/v1/routes/{route}": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                route: components["parameters"]["RouteId"];
            };
            cookie?: never;
        };
        /** Get a route */
        get: operations["getRoute"];
        put?: never;
        post?: never;
        /**
         * Delete a route
         * @description Owner, admin or editor. Soft delete. The gateway keeps serving it until the next
         *     publish. Audited as `route.deleted`.
         */
        delete: operations["deleteRoute"];
        options?: never;
        head?: never;
        /**
         * Update a route
         * @description Owner, admin or editor. Requires current `version`. The collision check runs against
         *     the route's resulting state. Setting `path_match` to `exact` while `prefix_rewrite`
         *     is non-null → 422 (send `prefix_rewrite: null` in the same request). Audited as
         *     `route.updated`.
         */
        patch: operations["updateRoute"];
        trace?: never;
    };
    "/api/v1/services/{service}": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                service: components["parameters"]["ServiceId"];
            };
            cookie?: never;
        };
        /** Get a service */
        get: operations["getService"];
        put?: never;
        post?: never;
        /**
         * Delete a service
         * @description Owner, admin or editor. Soft delete. 409 `resource_in_use` while non-deleted routes
         *     reference it (`details.route_ids`, sorted). The gateway keeps serving the service until
         *     the environment is published again. Audited as `service.deleted`.
         */
        delete: operations["deleteService"];
        options?: never;
        head?: never;
        /**
         * Update a service
         * @description Owner, admin or editor. Requires current `version`. If `targets` is present it
         *     **replaces the whole set** (1–16 entries); omit it to keep the current targets.
         *     Same destination rules as create. Audited as `service.updated`.
         */
        patch: operations["updateService"];
        trace?: never;
    };
    "/api/v1/webhook-secrets/{secret}/revoke": {
        parameters: {
            query?: never;
            header?: never;
            path: {
                secret: components["parameters"]["WebhookSecretId"];
            };
            cookie?: never;
        };
        get?: never;
        put?: never;
        /**
         * Revoke a signing secret
         * @description Owner, admin or editor. Idempotent: revoking a revoked or expired secret returns 200 with the
         *     unchanged secret and writes no audit row. Revoking the last active secret is allowed: every
         *     delivery to the attached routes is then rejected with 401. Takes effect without a publish
         *     (target ≤ 5 s after this response when `meta.propagation` is `synced`). Audited as
         *     `webhook_secret.revoked`.
         *
         *     Throttled: shares the per-user credential budget (60 per minute).
         */
        post: operations["revokeWebhookSecret"];
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
    "/sanctum/csrf-cookie": {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        /**
         * Initialise CSRF protection
         * @description Sets the `XSRF-TOKEN` cookie (readable by JS) and the session cookie.
         */
        get: operations["getCsrfCookie"];
        put?: never;
        post?: never;
        delete?: never;
        options?: never;
        head?: never;
        patch?: never;
        trace?: never;
    };
}
export type webhooks = Record<string, never>;
export interface components {
    schemas: {
        /** @description API key metadata. Never contains the secret or its digest. */
        ApiKey: {
            consumer_id: components["schemas"]["Uuid"];
            created_at: components["schemas"]["Timestamp"];
            created_by: components["schemas"]["UserRef"];
            environment_id: components["schemas"]["Uuid"];
            /** Format: date-time */
            expires_at: string | null;
            id: components["schemas"]["Uuid"];
            /**
             * @description `ask_{env_tag}_{prefix}_…` for display; the secret part is never returned.
             * @example ask_0000a003_Xk3d9QaZ_…
             */
            masked_key: string;
            name: string;
            organization_id: components["schemas"]["Uuid"];
            /** @description Non-secret lookup handle, safe to display and to search logs by. */
            prefix: string;
            /** Format: date-time */
            revoked_at: string | null;
            revoked_reason: components["schemas"]["ApiKeyRevokedReason"];
            /** Format: uuid */
            rotated_from_key_id: string | null;
            /**
             * Format: uuid
             * @description The key created by rotating this one, if any.
             */
            rotated_to_key_id: string | null;
            status: components["schemas"]["ApiKeyStatus"];
        };
        /**
         * Format: date-time
         * @description Optional expiry; must be more than 60 s in the future. `null` = never expires.
         */
        ApiKeyExpiry: string | null;
        ApiKeyMutationMeta: {
            /**
             * @description Whether the gateway's runtime store (Redis) was updated synchronously after commit.
             *     `pending`: a retrying job and the per-minute resync will apply it
             *     (docs/GATEWAY_CONTRACT.md §13.5.4).
             * @enum {string}
             */
            propagation: "synced" | "pending";
        };
        /** @enum {string|null} */
        ApiKeyRevokedReason: "user" | "rotated" | "consumer_deleted" | null;
        /**
         * @description The full API key. Returned only in the 201 responses of create and rotate, never stored,
         *     never logged. Send it as `X-API-Key` to the gateway.
         */
        ApiKeySecret: string;
        /**
         * @description Derived at read time from `revoked_at` and `expires_at`.
         * @enum {string}
         */
        ApiKeyStatus: "active" | "expired" | "revoked";
        ApiKeyWithSecret: components["schemas"]["ApiKey"] & {
            secret: components["schemas"]["ApiKeySecret"];
        };
        AuditActor: {
            /** @enum {string} */
            type: "user" | "system";
            /** @description Set iff `type = user`. Includes former members. */
            user: {
                /** Format: email */
                email: string;
                id: components["schemas"]["Uuid"];
                name: string;
            } | null;
        };
        AuditLog: components["schemas"]["AuditLogSummary"] & {
            /** @description Redacted snapshot after the change. */
            after: {
                [key: string]: unknown;
            } | null;
            /** @description Redacted snapshot before the change (allow-listed fields only; never secrets). Render as data. */
            before: {
                [key: string]: unknown;
            } | null;
        };
        AuditLogSummary: {
            /** @example route.created */
            action: string;
            actor: components["schemas"]["AuditActor"];
            /** Format: uuid */
            environment_id: string | null;
            id: components["schemas"]["Uuid"];
            /** @description Client address of the management API request (IPv4 or IPv6 text). */
            ip_address: string | null;
            occurred_at: components["schemas"]["Timestamp"];
            organization_id: components["schemas"]["Uuid"];
            request_id: string | null;
            /** Format: uuid */
            resource_id: string | null;
            resource_type: string;
            user_agent: string | null;
        };
        /** @description Histogram bucket upper bounds (inclusive). Values above the last bound fall in an overflow bucket. docs/DOMAIN_MODEL.md §7.3. */
        BoundarySet: {
            /**
             * @example [
             *       0.25,
             *       0.5,
             *       1,
             *       2,
             *       3,
             *       5,
             *       7.5,
             *       10,
             *       15,
             *       20,
             *       30,
             *       50,
             *       75,
             *       100,
             *       150,
             *       200,
             *       300,
             *       500,
             *       750,
             *       1000,
             *       2000,
             *       5000,
             *       10000,
             *       30000
             *     ]
             */
            upper_bounds_ms: number[];
            /** @enum {integer} */
            version: 1;
        };
        /**
         * @description Canonical CIDR with an explicit prefix length: IPv4 `a.b.c.d/n` (no leading zeros) or
         *     RFC 5952 IPv6 `x::/n`, no host bits set; IPv4-mapped IPv6 is rejected. Non-canonical →
         *     422 `cidr_not_canonical` with the canonical form in `details.entries`.
         * @example 10.0.0.0/8
         * @example 2001:db8::/32
         */
        Cidr: string;
        /** @description Domain-level diff keyed by resource id (from `spec`). `has_changes` covers names too; `digest_changed` only gateway-relevant changes. */
        ConfigurationDiff: {
            digest_changed: boolean;
            from: components["schemas"]["DiffSide"];
            has_changes: boolean;
            jwt_issuers: components["schemas"]["JwtIssuerDiff"];
            policies: components["schemas"]["PolicyDiff"];
            routes: components["schemas"]["RouteDiff"];
            services: components["schemas"]["ServiceDiff"];
            to: components["schemas"]["DiffSide"];
        };
        ConfigurationProblem: {
            /** @enum {string} */
            code: "validation_failed" | "destination_not_allowed" | "route_conflict" | "reference_invalid" | "limit_exceeded" | "retries_require_safe_methods" | "rate_limit_requires_auth" | "cors_requires_options" | "policy_type_conflict" | "jwks_no_usable_keys";
            /** @description Dot path within the resource, e.g. `targets.0.host`, `service_id`. */
            field: string | null;
            message: string;
            reason?: components["schemas"]["DestinationReason"];
            resource_id: components["schemas"]["Uuid"];
            /** @enum {string} */
            resource_type: "environment" | "service" | "route" | "jwt_issuer" | "policy";
        };
        /** @enum {string} */
        ConfigurationSource: "publish" | "rollback";
        /**
         * @description Domain-level snapshot. schema_version 1 (Phase 2, docs/DOMAIN_MODEL.md §5.5) or 2
         *     (Phase 3, §6.10: adds `jwt_issuers`, `policies`, service `health_check`, route `auth`,
         *     `jwt_issuer_id`, `policy_ids`, `retries`). Versions created before Phase 3 keep
         *     schema_version 1; the Phase 3 members are then absent.
         */
        ConfigurationSpec: {
            environment: {
                hostname: string;
                id: components["schemas"]["Uuid"];
            };
            /** @description schema_version 2 only. Issuers referenced by routes, sorted by `id`. */
            jwt_issuers?: components["schemas"]["JwtIssuerSnapshot"][];
            /** @description schema_version 2 only. Policies attached to routes, sorted by `id`. */
            policies?: components["schemas"]["PolicySnapshot"][];
            routes: components["schemas"]["RouteSnapshot"][];
            /** @enum {integer} */
            schema_version: 1 | 2;
            services: components["schemas"]["ServiceSnapshot"][];
        };
        ConfigurationValidation: {
            against: components["schemas"]["DiffSide"];
            /** @description Diff from `against` to the draft; present even when invalid. */
            diff: components["schemas"]["ConfigurationDiff"];
            /** @description Digest of the rendered draft fragment; `null` when invalid. */
            digest: components["schemas"]["Sha256Hex"] | null;
            fragment_size_bytes: number | null;
            /** @example dev.payments.acme.localhost */
            gateway_hostname: string;
            /** @description Empty iff `valid`. Sorted by (resource_type, resource_id, field, code). */
            problems: components["schemas"]["ConfigurationProblem"][];
            valid: boolean;
        };
        ConfigurationVersion: {
            created_at: components["schemas"]["Timestamp"];
            created_by: components["schemas"]["UserRef"];
            digest: components["schemas"]["Sha256Hex"];
            environment_id: components["schemas"]["Uuid"];
            id: components["schemas"]["Uuid"];
            /** @description True iff this is the environment's current applied version. */
            is_applied: boolean;
            note: string | null;
            /** @description Per-environment sequence (1, 2, 3, …). */
            number: number;
            organization_id: components["schemas"]["Uuid"];
            renderer_version: number;
            /**
             * Format: uuid
             * @description Set iff `source` is `rollback`; always a version of the same environment.
             */
            rolled_back_from_version_id: string | null;
            route_count: number;
            service_count: number;
            source: components["schemas"]["ConfigurationSource"];
        };
        ConfigurationVersionDetail: components["schemas"]["ConfigurationVersion"] & {
            /**
             * @description Rendered Envoy environment fragment, parsed from the canonical bytes
             *     (`{"clusters": [...], "virtual_host": {...} | null}`). Shape:
             *     docs/GATEWAY_CONTRACT.md §5.2. `digest` is SHA-256 of the canonical bytes, not of
             *     this JSON re-serialized.
             */
            fragment: {
                clusters: Record<string, never>[];
                virtual_host: Record<string, never> | null;
            };
            spec: components["schemas"]["ConfigurationSpec"];
        };
        /**
         * @description Envoy cluster `connect_timeout`.
         * @default 2000
         */
        ConnectTimeoutMs: number;
        Consumer: {
            /** @description Keys that are neither revoked nor expired. */
            active_key_count: number;
            created_at: components["schemas"]["Timestamp"];
            description: string | null;
            environment_id: components["schemas"]["Uuid"];
            id: components["schemas"]["Uuid"];
            name: string;
            organization_id: components["schemas"]["Uuid"];
            updated_at: components["schemas"]["Timestamp"];
            version: components["schemas"]["Version"];
        };
        /**
         * @description Exact origin (`scheme://host[:port]`, lower-case, no path, no default port), matched exactly.
         *     `*` must be the only entry and is not allowed with `allow_credentials: true`
         *     (422 `cors_credentials_wildcard`). No regular expressions.
         * @example https://app.example.com
         */
        CorsOrigin: string;
        CorsPolicy: components["schemas"]["PolicyBase"] & {
            config: components["schemas"]["CorsPolicyConfig"];
            /** @constant */
            type: "cors";
        } & {
            /**
             * @description discriminator enum property added by openapi-typescript
             * @enum {string}
             */
            type: "cors";
        };
        /**
         * @description Answered by the Envoy cors filter. CORS is not authentication. The route must accept
         *     `OPTIONS` (or `*`) for preflights to match (422 `cors_requires_options`). Preflights with a
         *     non-matching origin are passed on to authentication like any request.
         */
        CorsPolicyConfig: {
            allow_credentials: boolean;
            allow_headers: components["schemas"]["HeaderName"][];
            allow_methods: ("GET" | "HEAD" | "POST" | "PUT" | "PATCH" | "DELETE" | "OPTIONS")[];
            allow_origins: components["schemas"]["CorsOrigin"][];
            expose_headers: components["schemas"]["HeaderName"][];
            max_age_seconds: number | null;
        };
        CreateApiKeyRequest: {
            expires_at?: components["schemas"]["ApiKeyExpiry"];
            name: string;
        };
        CreateConsumerRequest: {
            description?: string | null;
            name: string;
        };
        CreateCorsPolicyRequest: {
            config: components["schemas"]["CorsPolicyConfig"];
            description?: string | null;
            name: string;
            /**
             * @description discriminator enum property added by openapi-typescript
             * @enum {string}
             */
            type: "cors";
        };
        CreateEnvironmentRequest: {
            description?: string | null;
            name: string;
            slug: components["schemas"]["Slug"];
        };
        CreateIpPolicyRequest: {
            config: components["schemas"]["IpPolicyConfig"];
            description?: string | null;
            name: string;
            /**
             * @description discriminator enum property added by openapi-typescript
             * @enum {string}
             */
            type: "ip";
        };
        /** @description `jwks` is required iff `jwks_source = inline`; `jwks_url` iff `jwks_source = url`. */
        CreateJwtIssuerRequest: {
            algorithms: components["schemas"]["JwtAlgorithm"][];
            audiences: string[];
            /** @default 60 */
            clock_skew_seconds: number;
            description?: string | null;
            issuer: string;
            jwks?: components["schemas"]["JwksInput"];
            jwks_source: components["schemas"]["JwksSource"];
            jwks_url?: string | null;
            name: string;
        };
        CreatePolicyRequest: components["schemas"]["CreateRateLimitPolicyRequest"] | components["schemas"]["CreateIpPolicyRequest"] | components["schemas"]["CreateCorsPolicyRequest"] | components["schemas"]["CreateWebhookSignaturePolicyRequest"];
        CreateProjectRequest: {
            description?: string | null;
            name: string;
            slug: components["schemas"]["Slug"];
        };
        CreateRateLimitPolicyRequest: {
            config: components["schemas"]["RateLimitConfig"];
            description?: string | null;
            name: string;
            /**
             * @description discriminator enum property added by openapi-typescript
             * @enum {string}
             */
            type: "rate_limit";
        };
        CreateRouteRequest: {
            auth?: components["schemas"]["RouteAuth"];
            description?: string | null;
            /**
             * Format: uuid
             * @description Required iff `auth = jwt`; a non-deleted issuer of the same environment. Must be `null` otherwise (send `null` explicitly when changing `auth` away from `jwt`).
             */
            jwt_issuer_id?: string | null;
            methods: components["schemas"]["RouteMethods"];
            name: string;
            path: components["schemas"]["RoutePath"];
            path_match: components["schemas"]["PathMatch"];
            policy_ids?: components["schemas"]["PolicyIdList"];
            prefix_rewrite?: components["schemas"]["PrefixRewrite"];
            priority?: components["schemas"]["RoutePriority"];
            retries?: components["schemas"]["RouteRetries"];
            service_id: components["schemas"]["Uuid"];
        };
        CreateServiceRequest: {
            connect_timeout_ms?: components["schemas"]["ConnectTimeoutMs"];
            description?: string | null;
            health_check?: components["schemas"]["HealthCheck"];
            name: string;
            protocol?: components["schemas"]["ServiceProtocol"];
            request_timeout_ms?: components["schemas"]["RequestTimeoutMs"];
            targets: components["schemas"]["UpstreamTargetList"];
        };
        /** @description Exactly one of `secret` and `generate`. */
        CreateWebhookSecretRequest: {
            /** @constant */
            generate?: true;
            /**
             * Format: date-time
             * @description Keep the current secret valid until then (> now + 60 s, ≤ now + 7 days). `null` or absent
             *     revokes it immediately. Ignored when the policy has no current secret.
             */
            previous_expires_at?: string | null;
            secret?: string;
        };
        CreateWebhookSignaturePolicyRequest: {
            config: components["schemas"]["WebhookSignatureConfig"];
            description?: string | null;
            name: string;
            /**
             * @description discriminator enum property added by openapi-typescript
             * @enum {string}
             */
            type: "webhook_signature";
        };
        CursorMeta: {
            limit: number;
            next_cursor: string | null;
            prev_cursor: string | null;
        };
        Deployment: {
            /** @description Gateway-wide `version_info` this deployment wrote (set once composed). */
            composition_digest: components["schemas"]["Sha256Hex"] | null;
            configuration_version_id: components["schemas"]["Uuid"];
            configuration_version_number: number;
            environment_id: components["schemas"]["Uuid"];
            /** Format: date-time */
            finished_at: string | null;
            id: components["schemas"]["Uuid"];
            kind: components["schemas"]["ConfigurationSource"];
            /** @description Safe human-readable detail. Never contains IP addresses or other tenants' data. */
            message: string | null;
            /**
             * Format: date-time
             * @description First file renamed; observing Envoy.
             */
            observing_at: string | null;
            organization_id: components["schemas"]["Uuid"];
            /** Format: uuid */
            previous_applied_version_id: string | null;
            queued_at: components["schemas"]["Timestamp"];
            /** @description Set iff `state` is `failed`. */
            reason: components["schemas"]["DeploymentReason"] | null;
            /**
             * @description Which Envoy file was rejected (only with reason `envoy_rejected`). `jwt` = the ECDS file `jwt.json` (Phase 3).
             * @enum {string|null}
             */
            rejected_resource: "cds" | "rds" | "jwt" | null;
            requested_by: components["schemas"]["UserRef"];
            state: components["schemas"]["DeploymentState"];
            /** Format: uuid */
            superseded_by_deployment_id: string | null;
            /**
             * Format: date-time
             * @description Global lock acquired, composing.
             */
            writing_at: string | null;
        };
        /** @enum {string} */
        DeploymentReason: "envoy_rejected" | "observe_timeout" | "gateway_unreachable" | "destination_not_allowed" | "digest_mismatch" | "limit_exceeded" | "environment_deleted" | "reconciler_interrupted" | "write_failed";
        /**
         * @description `queued → writing → observing → applied | failed`; `queued → superseded` (a newer
         *     deployment of the same environment was queued before this one started);
         *     `queued|writing → failed` (render-time checks). Terminal: applied, failed, superseded.
         * @enum {string}
         */
        DeploymentState: "queued" | "writing" | "observing" | "applied" | "failed" | "superseded";
        /** @enum {string} */
        DestinationReason: "port_denied" | "internal_name" | "not_on_allowlist" | "ip_denied_range" | "resolves_to_denied_range" | "unresolvable";
        DiffSide: {
            /**
             * Format: uuid
             * @description `null` for the empty configuration or the unpublished draft.
             */
            configuration_version_id: string | null;
            digest: components["schemas"]["Sha256Hex"] | null;
            number: number | null;
        };
        Environment: {
            created_at: components["schemas"]["Timestamp"];
            description: string | null;
            /**
             * @description Phase 2. Derived, read-only gateway host `{environment.slug}.{project.slug}.{organization.slug}.localhost`
             *     (send requests to `http://<gateway_hostname>:8080`). Not stored; all slugs are immutable.
             * @example dev.payments.acme.localhost
             */
            readonly gateway_hostname: string;
            id: components["schemas"]["Uuid"];
            name: string;
            organization_id: components["schemas"]["Uuid"];
            project_id: components["schemas"]["Uuid"];
            slug: components["schemas"]["Slug"];
            updated_at: components["schemas"]["Timestamp"];
            version: components["schemas"]["Version"];
        };
        EnvironmentMetrics: {
            boundary_set: components["schemas"]["BoundarySet"];
            from: components["schemas"]["Timestamp"];
            granularity: components["schemas"]["MetricGranularity"];
            /** @enum {integer} */
            granularity_seconds: 60 | 300 | 3600 | 86400;
            /** @enum {string} */
            group_by: "none" | "route" | "status_class";
            /** @description Per-route totals when `group_by=route` (routes with traffic in the window, sorted by requests desc, then route id); empty otherwise. */
            groups: components["schemas"]["MetricGroup"][];
            /** @enum {integer} */
            min_samples: 100;
            /** Format: uuid */
            route_id: string | null;
            /** @description Empty when `group_by=route`. Status-class series appear only for classes with traffic in the window. */
            series: components["schemas"]["MetricSeries"][];
            to: components["schemas"]["Timestamp"];
            totals: components["schemas"]["MetricTotals"];
        };
        Error: {
            /**
             * @description Stable machine-readable code (see docs/API.md).
             * @example not_found
             */
            code: string;
            /** @description Code-specific details, e.g. `current_version` for `stale_version`. */
            details?: {
                [key: string]: unknown;
            };
            /** @description Field path to list of messages (validation errors only). */
            fields?: {
                [key: string]: string[];
            };
            /** @description Human-readable, safe to display. */
            message: string;
            request_id: string;
        };
        ErrorResponse: {
            error: components["schemas"]["Error"];
        };
        FieldChange: {
            /** @description New value (any JSON type). */
            after: unknown;
            /** @description Previous value (any JSON type). */
            before: unknown;
            /** @description Snapshot field name, e.g. `targets`, `request_timeout_ms`, `methods`, `path`. */
            field: string;
        };
        /** @enum {string} */
        GatewayNodeHealth: "healthy" | "stale" | "unreachable" | "config_pending" | "config_rejected";
        GatewayNodeStatus: {
            /**
             * @description Phase 4. Gateway-wide access-log loss signal from Envoy's own counters
             *     (`logs_dropped`, `grpc_entries_flush_failed`); counts are not exposed.
             */
            access_log: {
                /**
                 * Format: date-time
                 * @description Last heartbeat that saw Envoy drop or fail to flush access-log entries; null if never since tracking began.
                 */
                last_loss_at: string | null;
            };
            /** @description `version_info` the node serves for both CDS and RDS; `null` if unknown or the two differ (transition). */
            applied_composition_digest: components["schemas"]["Sha256Hex"] | null;
            cluster: string;
            environment: {
                /** Format: uuid */
                desired_configuration_version_id: string | null;
                desired_digest: components["schemas"]["Sha256Hex"] | null;
                /** @description `serving_digest == desired_digest` (both null counts as in sync). */
                in_sync: boolean;
                /** Format: uuid */
                latest_deployment_id: string | null;
                latest_deployment_state: components["schemas"]["DeploymentState"] | null;
                /**
                 * Format: uuid
                 * @description Version of this environment the node actually serves (from its applied composition).
                 */
                serving_configuration_version_id: string | null;
                serving_digest: components["schemas"]["Sha256Hex"] | null;
            };
            envoy_version: string | null;
            /** Format: date-time */
            last_attempt_at: string | null;
            /**
             * Format: date-time
             * @description Last successful observation.
             */
            last_seen_at: string | null;
            /** @example apishield-gateway-1 */
            node_id: string;
            /** @description Envoy server state from `/server_info` (e.g. `LIVE`). */
            server_state: string | null;
            /** @description True when `last_seen_at` is null or older than `stale_after_seconds`. */
            stale: boolean;
            /** @example 30 */
            stale_after_seconds: number;
            status: components["schemas"]["GatewayNodeHealth"];
        };
        /** @description Stored and returned lower-case. */
        HeaderName: string;
        /**
         * @description Optional active HTTP health check for every target of the service (Envoy `health_checks`,
         *     docs/GATEWAY_CONTRACT.md §13.4.2). Only HTTP 200 counts as healthy. `timeout_ms` must be
         *     less than `interval_seconds × 1000`. `null` = no active health check.
         */
        HealthCheck: {
            healthy_threshold: number;
            interval_seconds: number;
            /** @example /healthz */
            path: string;
            timeout_ms: number;
            unhealthy_threshold: number;
        } | null;
        ImportProblem: {
            /** @enum {string} */
            code: "path_not_supported" | "template_in_first_segment" | "method_not_supported" | "unresolvable_ref" | "path_too_long" | "validation_failed";
            field?: string | null;
            message: string;
        };
        IpPolicy: components["schemas"]["PolicyBase"] & {
            config: components["schemas"]["IpPolicyConfig"];
            /** @constant */
            type: "ip";
        } & {
            /**
             * @description discriminator enum property added by openapi-typescript
             * @enum {string}
             */
            type: "ip";
        };
        /**
         * @description Precedence: a matching `deny` entry always rejects (403); if `allow` is non-empty, only
         *     matching addresses pass. At least one entry in total. Evaluated on the Envoy-derived client
         *     address.
         */
        IpPolicyConfig: {
            allow: components["schemas"]["Cidr"][];
            deny: components["schemas"]["Cidr"][];
        };
        /**
         * @description Public signing key as stored after normalisation (docs/GATEWAY_CONTRACT.md §13.4.6.1):
         *     RSA (`n`, `e`, ≥ 2048 bits) or EC (`crv` P-256/P-384, `x`, `y`). Private members and `oct`
         *     keys never appear.
         */
        Jwk: {
            alg?: components["schemas"]["JwtAlgorithm"];
            /** @enum {string} */
            crv?: "P-256" | "P-384";
            e?: string;
            kid?: string;
            /** @enum {string} */
            kty: "RSA" | "EC";
            n?: string;
            /** @constant */
            use: "sig";
            x?: string;
            y?: string;
        };
        Jwks: {
            keys: components["schemas"]["Jwk"][];
        };
        /**
         * @description Why a JWKS URL fetch failed. Never contains resolved IP addresses.
         * @enum {string}
         */
        JwksFetchReason: "not_https" | "port_not_allowed" | "internal_name" | "ip_denied_range" | "resolves_to_denied_range" | "unresolvable" | "connect_failed" | "tls_failed" | "timeout" | "redirect_not_allowed" | "http_status" | "too_large" | "invalid_json" | "invalid_jwks" | "no_usable_keys" | "too_many_keys";
        /**
         * @description A pasted JWKS (≤ 65,536 bytes, ≤ 50 keys). Normalised before storage: unsupported keys
         *     and private members are dropped, and the stored result is returned in `jwks`. Zero usable
         *     keys → 422 `jwks_invalid` (`details.reason`, `details.dropped`).
         */
        JwksInput: {
            keys: Record<string, never>[];
        };
        /** @enum {string} */
        JwksSource: "inline" | "url";
        /**
         * @description `none` and HS* are never accepted.
         * @enum {string}
         */
        JwtAlgorithm: "RS256" | "RS384" | "RS512" | "ES256" | "ES384" | "PS256";
        JwtIssuer: {
            algorithms: components["schemas"]["JwtAlgorithm"][];
            audiences: string[];
            clock_skew_seconds: number;
            created_at: components["schemas"]["Timestamp"];
            description: string | null;
            environment_id: components["schemas"]["Uuid"];
            id: components["schemas"]["Uuid"];
            /**
             * @description Exact `iss` claim value. Unique per environment.
             * @example https://idp.example.com/
             */
            issuer: string;
            jwks: components["schemas"]["Jwks"];
            jwks_digest: components["schemas"]["Sha256Hex"];
            /**
             * Format: date-time
             * @description Last successful fetch (url source only).
             */
            jwks_fetched_at: string | null;
            jwks_key_count: number;
            /** Format: date-time */
            jwks_last_attempt_at: string | null;
            /** @description Reason of the last failed fetch; `null` after a success. */
            jwks_last_error: components["schemas"]["JwksFetchReason"] | null;
            jwks_source: components["schemas"]["JwksSource"];
            jwks_url: string | null;
            name: string;
            organization_id: components["schemas"]["Uuid"];
            route_count: number;
            updated_at: components["schemas"]["Timestamp"];
            version: components["schemas"]["Version"];
        };
        /** @description Each list sorted by `id`. Only issuers referenced by routes appear. */
        JwtIssuerDiff: {
            added: components["schemas"]["JwtIssuerSnapshot"][];
            changed: components["schemas"]["ResourceChange"][];
            removed: components["schemas"]["JwtIssuerSnapshot"][];
        };
        JwtIssuerSnapshot: {
            algorithms: components["schemas"]["JwtAlgorithm"][];
            audiences: string[];
            clock_skew_seconds: number;
            id: components["schemas"]["Uuid"];
            issuer: string;
            jwks: components["schemas"]["Jwks"];
            jwks_digest: components["schemas"]["Sha256Hex"];
            name: string;
        };
        /** @enum {string} */
        LoggedMethod: "GET" | "HEAD" | "POST" | "PUT" | "DELETE" | "CONNECT" | "OPTIONS" | "TRACE" | "PATCH" | "OTHER";
        LoginRequest: {
            /** Format: email */
            email: string;
            password: string;
            /** @default false */
            remember: boolean;
        };
        Membership: {
            created_at: components["schemas"]["Timestamp"];
            id: components["schemas"]["Uuid"];
            organization_id: components["schemas"]["Uuid"];
            role: components["schemas"]["Role"];
            updated_at: components["schemas"]["Timestamp"];
            user: components["schemas"]["UserSummary"];
            version: components["schemas"]["Version"];
        };
        MeMembership: {
            id: components["schemas"]["Uuid"];
            organization: components["schemas"]["OrganizationSummary"];
            role: components["schemas"]["Role"];
        };
        MeResponse: {
            data: {
                memberships: components["schemas"]["MeMembership"][];
                user: components["schemas"]["User"];
            };
        };
        /** @enum {string} */
        MetricGranularity: "1m" | "5m" | "1h" | "1d";
        MetricGroup: {
            route: components["schemas"]["RouteRef"];
            totals: components["schemas"]["MetricTotals"];
        };
        MetricPoint: {
            client_errors: number;
            error_rate: number | null;
            errors: number;
            latency: components["schemas"]["PercentileSet"];
            requests: number;
            t: components["schemas"]["Timestamp"];
        };
        MetricSeries: {
            /** @description One point per granularity step from `from` to `to`, including empty steps (zeros). */
            points: components["schemas"]["MetricPoint"][];
            /** @description Set when `group_by=status_class`; null for the single ungrouped series. */
            status_class: components["schemas"]["StatusClass"] | null;
        };
        MetricTotals: {
            by_status_class: components["schemas"]["StatusClassCounts"];
            client_error_rate: number | null;
            /** @description 4xx responses (including gateway denials such as 401, 403, 429). */
            client_errors: number;
            /** @description `errors / requests`; null when `requests` is 0. */
            error_rate: number | null;
            /** @description 5xx responses plus requests without a response. */
            errors: number;
            latency: components["schemas"]["PercentileSet"];
            /** @description Exact mean duration (sum / count); null when `requests` is 0. */
            mean_ms: number | null;
            requests: number;
        };
        /**
         * @description `auto` treats the document as JSON if its first non-whitespace character is `{`, else YAML.
         * @default auto
         * @enum {string}
         */
        OpenApiDocumentFormat: "auto" | "json" | "yaml";
        OpenApiImportApplyRequest: {
            document: string;
            document_sha256: components["schemas"]["Sha256Hex"];
            format?: components["schemas"]["OpenApiDocumentFormat"];
            path_prefix?: components["schemas"]["RoutePath"] | null;
            /** @description Selected proposals; `key`s must be unique. */
            routes: {
                key: string;
                /** @description Overrides the proposed name. */
                name?: string;
            }[];
            service_id: components["schemas"]["Uuid"];
        };
        OpenApiImportPreview: {
            /** @description `info.version`, plain text, truncated. */
            api_version: string | null;
            counts: {
                conflict: number;
                invalid: number;
                operations: number;
                paths: number;
                proposed_routes: number;
                ready: number;
                unsupported: number;
            };
            document_sha256: components["schemas"]["Sha256Hex"];
            /** @enum {string} */
            format: "json" | "yaml";
            /** @example 3.1.0 */
            openapi_version: string;
            path_prefix: string | null;
            /** @description Sorted by `path`, then `path_match` (`exact` first). */
            routes: components["schemas"]["ProposedRoute"][];
            /** @description `info.title`, plain text, truncated. */
            title: string | null;
        };
        OpenApiImportPreviewRequest: {
            /** @description The OpenAPI document text. At most 1,048,576 UTF-8 bytes (checked before parsing). */
            document: string;
            format?: components["schemas"]["OpenApiDocumentFormat"];
            /** @description Optional prefix prepended to every proposed path (OpenAPI `servers` are ignored). Same grammar as a prefix route path. */
            path_prefix?: components["schemas"]["RoutePath"] | null;
        };
        OpenApiImportResult: {
            document_sha256: components["schemas"]["Sha256Hex"];
            /** @description Created routes in the order of the request's `routes`. */
            routes: components["schemas"]["Route"][];
        };
        Organization: {
            created_at: components["schemas"]["Timestamp"];
            current_user_role: components["schemas"]["Role"];
            id: components["schemas"]["Uuid"];
            name: string;
            slug: components["schemas"]["Slug"];
            updated_at: components["schemas"]["Timestamp"];
            version: components["schemas"]["Version"];
        };
        OrganizationSummary: {
            id: components["schemas"]["Uuid"];
            name: string;
            slug: components["schemas"]["Slug"];
        };
        /**
         * @description `prefix` matches the path and its sub-paths on `/` boundaries (`/api` matches `/api`, `/api/x`, not `/apiv2`). `exact` matches only the path.
         * @enum {string}
         */
        PathMatch: "prefix" | "exact";
        /**
         * @description Interpolated estimate. The true value lies in [`lower_ms`, `upper_ms`]; `upper_ms` is null
         *     for the overflow bucket (then `value_ms` = `lower_ms`). All null with
         *     `reason: insufficient_samples` below `min_samples` observations.
         */
        Percentile: {
            lower_ms: number | null;
            /** @enum {string|null} */
            reason: "insufficient_samples" | null;
            upper_ms: number | null;
            value_ms: number | null;
        };
        PercentileSet: {
            p50: components["schemas"]["Percentile"];
            p95: components["schemas"]["Percentile"];
            p99: components["schemas"]["Percentile"];
        };
        Policy: components["schemas"]["RateLimitPolicy"] | components["schemas"]["IpPolicy"] | components["schemas"]["CorsPolicy"] | components["schemas"]["WebhookSignaturePolicy"];
        PolicyBase: {
            created_at: components["schemas"]["Timestamp"];
            description: string | null;
            environment_id: components["schemas"]["Uuid"];
            id: components["schemas"]["Uuid"];
            name: string;
            organization_id: components["schemas"]["Uuid"];
            /** @description Non-deleted routes this policy is attached to. */
            route_count: number;
            updated_at: components["schemas"]["Timestamp"];
            version: components["schemas"]["Version"];
        };
        /** @description Each list sorted by `id`. Only policies attached to routes appear. */
        PolicyDiff: {
            added: components["schemas"]["PolicySnapshot"][];
            changed: components["schemas"]["ResourceChange"][];
            removed: components["schemas"]["PolicySnapshot"][];
        };
        /**
         * @description Policies attached to the route, at most one per type (422 `policy_type_conflict`). Each must
         *     be a non-deleted policy of the same environment (otherwise 422 `validation_failed` on
         *     `policy_ids`, identical for other tenants' IDs). On PATCH it replaces the whole set.
         *     Returned sorted.
         */
        PolicyIdList: components["schemas"]["Uuid"][];
        PolicySnapshot: {
            config: components["schemas"]["RateLimitConfig"] | components["schemas"]["IpPolicyConfig"] | components["schemas"]["CorsPolicyConfig"] | components["schemas"]["WebhookSignatureConfig"];
            id: components["schemas"]["Uuid"];
            name: string;
            type: components["schemas"]["PolicyType"];
        };
        /** @enum {string} */
        PolicyType: "rate_limit" | "ip" | "cors" | "webhook_signature";
        /**
         * @description Replaces the matched prefix in the upstream path. Only with `path_match: prefix`; same
         *     grammar as `RoutePath` and no trailing `/` (except exactly `/`, which strips the
         *     prefix: `/api/x` → `/x`). Must differ from `path`. Rendering: docs/GATEWAY_CONTRACT.md §5.2.
         */
        PrefixRewrite: string | null;
        Project: {
            created_at: components["schemas"]["Timestamp"];
            description: string | null;
            id: components["schemas"]["Uuid"];
            name: string;
            organization_id: components["schemas"]["Uuid"];
            slug: components["schemas"]["Slug"];
            updated_at: components["schemas"]["Timestamp"];
            version: components["schemas"]["Version"];
        };
        ProposedOperation: {
            /** @description Upper-case OpenAPI method (`TRACE` is reported but never routable). */
            method: string;
            operation_id: string | null;
            /** @description The OpenAPI path template as written (untrusted text). */
            path: string;
            /** @description Plain text, truncated. May contain HTML or Markdown; render as text only. */
            summary: string | null;
        };
        ProposedRoute: {
            /** @description Same items as `route_conflict` `details.conflicts`, sorted by `route_id`. */
            conflicts: {
                name: string;
                overlapping_methods: string[];
                path: string;
                path_match: components["schemas"]["PathMatch"];
                priority: number;
                route_id: components["schemas"]["Uuid"];
            }[];
            /**
             * @description Stable proposal id, `<path_match>:<path>`; use it in apply.
             * @example prefix:/v1/items
             */
            key: string;
            methods: ("GET" | "HEAD" | "POST" | "PUT" | "PATCH" | "DELETE" | "OPTIONS")[];
            /** @description Proposed route name, unique within the environment at preview time. */
            name: string;
            /** @description OpenAPI operations merged into this proposal (first 50). */
            operations: components["schemas"]["ProposedOperation"][];
            /** @description Proposed route path (meets the `RoutePath` grammar when `status` is `ready` or `conflict`). */
            path: string;
            path_match: components["schemas"]["PathMatch"];
            problems: components["schemas"]["ImportProblem"][];
            status: components["schemas"]["ProposedRouteStatus"];
        };
        /**
         * @description `ready`: can be applied. `conflict`: collides with an existing route (`conflicts`).
         *     `invalid`: fails route validation (`problems`). `unsupported`: the OpenAPI path or method
         *     cannot be expressed as a route (`problems`).
         * @enum {string}
         */
        ProposedRouteStatus: "ready" | "conflict" | "invalid" | "unsupported";
        PublishConfigurationRequest: {
            note?: string | null;
        };
        /**
         * @description Fixed windows aligned to the Unix epoch, counted in Redis per (environment, route, policy,
         *     identity). Up to 2 × `requests` can pass across a window boundary. Over the limit → 429 with
         *     `Retry-After`. `key_by: consumer` uses the API key's consumer or the JWT `iss`+`sub` and
         *     requires the route to have `auth` ≠ `none` (422 `rate_limit_requires_auth`). `key_by: ip`
         *     uses the client address Envoy derived (X-Forwarded-For is not trusted).
         */
        RateLimitConfig: {
            /** @enum {string} */
            key_by: "consumer" | "ip";
            requests: number;
            window_seconds: number;
        };
        RateLimitPolicy: components["schemas"]["PolicyBase"] & {
            config: components["schemas"]["RateLimitConfig"];
            /** @constant */
            type: "rate_limit";
        } & {
            /**
             * @description discriminator enum property added by openapi-typescript
             * @enum {string}
             */
            type: "rate_limit";
        };
        /**
         * @description One request seen by the gateway. `path`, `user_agent`, `jwt_sub`, content types and
         *     `response_code_details` are untrusted text: render them as text, never as HTML or links.
         */
        RequestLog: {
            /**
             * Format: uuid
             * @description Verified consumer of an API-key route (from the policy service), else null.
             */
            consumer_id: string | null;
            /** @description Total time in the gateway from first request byte to last response byte (µs precision). */
            duration_ms: number;
            environment_id: components["schemas"]["Uuid"];
            /** @description The request had a query string (never stored). */
            has_query: boolean;
            id: components["schemas"]["Uuid"];
            /** @description `sub` of a verified JWT (jwt routes), truncated to 256 characters, else null. */
            jwt_sub: string | null;
            method: components["schemas"]["LoggedMethod"];
            occurred_at: components["schemas"]["Timestamp"];
            organization_id: components["schemas"]["Uuid"];
            /** @description Normalized client path without the query string. */
            path: string;
            path_truncated: boolean;
            /** @description Request body bytes. */
            request_bytes: number;
            request_content_type: string | null;
            request_id: components["schemas"]["Uuid"];
            /** @description Response body bytes. */
            response_bytes: number;
            /** @description Envoy's reason for the status (e.g. `via_upstream`, `ext_authz_denied`), or `unrecognized`. */
            response_code_details: string | null;
            response_content_type: string | null;
            /** @description Envoy response flag short codes (e.g. `NR`, `UF`, `UAEX`), sorted. */
            response_flags: string[];
            route: components["schemas"]["RouteRef"];
            service: components["schemas"]["ServiceRef"];
            status: number;
            status_class: components["schemas"]["StatusClass"];
            /** @description Upstream attempts including retries; null if the request never reached an upstream. */
            upstream_attempts: number | null;
            user_agent: string | null;
        };
        RequestLogListMeta: components["schemas"]["CursorMeta"] & {
            from: components["schemas"]["Timestamp"];
            telemetry: components["schemas"]["TelemetryStatus"];
            to: components["schemas"]["Timestamp"];
        };
        /**
         * @description Envoy route `timeout` for every route targeting this service.
         * @default 15000
         */
        RequestTimeoutMs: number;
        ResourceChange: {
            /** @description Sorted by `field`. */
            changes: components["schemas"]["FieldChange"][];
            id: components["schemas"]["Uuid"];
            name: string;
        };
        /** @enum {string} */
        Role: "owner" | "admin" | "editor" | "viewer";
        RollbackConfigurationRequest: {
            configuration_version_id: components["schemas"]["Uuid"];
            note?: string | null;
        };
        RotateApiKeyRequest: {
            expires_at?: components["schemas"]["ApiKeyExpiry"];
            /** @description Name of the new key; defaults to the old key's name. */
            name?: string;
            /**
             * Format: date-time
             * @description Grace period for the old key: > now + 60 s and ≤ now + 7 days (never later than its
             *     current expiry). `null` or absent revokes the old key immediately.
             */
            old_key_expires_at?: string | null;
        };
        Route: {
            auth: components["schemas"]["RouteAuth"];
            created_at: components["schemas"]["Timestamp"];
            description: string | null;
            environment_id: components["schemas"]["Uuid"];
            id: components["schemas"]["Uuid"];
            /**
             * Format: uuid
             * @description Required iff `auth = jwt`; a non-deleted issuer of the same environment. Must be `null` otherwise (send `null` explicitly when changing `auth` away from `jwt`).
             */
            jwt_issuer_id: string | null;
            methods: components["schemas"]["RouteMethods"];
            name: string;
            organization_id: components["schemas"]["Uuid"];
            path: components["schemas"]["RoutePath"];
            path_match: components["schemas"]["PathMatch"];
            policy_ids: components["schemas"]["PolicyIdList"];
            prefix_rewrite: components["schemas"]["PrefixRewrite"];
            priority: components["schemas"]["RoutePriority"];
            retries: components["schemas"]["RouteRetries"];
            service_id: components["schemas"]["Uuid"];
            updated_at: components["schemas"]["Timestamp"];
            version: components["schemas"]["Version"];
        };
        /**
         * @description Exactly one authentication mode per route. `api_key`: header `X-API-Key`, checked by the
         *     policy service. `jwt`: `Authorization: Bearer <token>` only (never a query parameter),
         *     verified by Envoy against `jwt_issuer_id`. Omitted on create → `none`.
         * @enum {string}
         */
        RouteAuth: "none" | "api_key" | "jwt";
        /** @description Each list sorted by `id`. */
        RouteDiff: {
            added: components["schemas"]["RouteSnapshot"][];
            changed: components["schemas"]["ResourceChange"][];
            removed: components["schemas"]["RouteSnapshot"][];
        };
        /**
         * @description Non-empty set of methods, or exactly `["*"]` for any method (`*` cannot be combined).
         *     Duplicates → 422. Responses return methods sorted alphabetically.
         * @example [
         *       "GET",
         *       "POST"
         *     ]
         * @example [
         *       "*"
         *     ]
         */
        RouteMethods: ("GET" | "HEAD" | "POST" | "PUT" | "PATCH" | "DELETE" | "OPTIONS" | "*")[];
        /**
         * @description Starts with `/`; characters `A-Z a-z 0-9 . _ ~ - /` only (so no `%`-encoding, `?`, `#`,
         *     `;`, `\`, spaces); no empty segment (`//`); no `.` or `..` segment. With
         *     `path_match: prefix` it must not end in `/` unless it is exactly `/`. Case-sensitive.
         * @example /api/users
         */
        RoutePath: string;
        /**
         * @description Higher is evaluated first.
         * @default 0
         */
        RoutePriority: number;
        /** @description The route as it is now (it may have been renamed or soft-deleted since the request). */
        RouteRef: {
            deleted: boolean;
            id: components["schemas"]["Uuid"];
            name: string;
            path: components["schemas"]["RoutePath"];
            path_match: components["schemas"]["PathMatch"];
        };
        /**
         * @description Retries on `5xx,reset,connect-failure`. Allowed only when the route's methods are a subset
         *     of GET, HEAD, OPTIONS (not `*`), otherwise 422 `retries_require_safe_methods`.
         *     `per_try_timeout_ms` must not exceed the service's `request_timeout_ms`. `null` = no retries.
         */
        RouteRetries: {
            num_retries: number;
            per_try_timeout_ms: number;
        } | null;
        RouteSnapshot: {
            /** @description schema_version 2 only. */
            auth?: components["schemas"]["RouteAuth"];
            id: components["schemas"]["Uuid"];
            /**
             * Format: uuid
             * @description schema_version 2 only.
             */
            jwt_issuer_id?: string | null;
            methods: components["schemas"]["RouteMethods"];
            name: string;
            path: components["schemas"]["RoutePath"];
            path_match: components["schemas"]["PathMatch"];
            /** @description schema_version 2 only. */
            policy_ids?: components["schemas"]["Uuid"][];
            prefix_rewrite: components["schemas"]["PrefixRewrite"];
            priority: number;
            /** @description schema_version 2 only. */
            retries?: components["schemas"]["RouteRetries"];
            service_id: components["schemas"]["Uuid"];
        };
        Service: {
            connect_timeout_ms: components["schemas"]["ConnectTimeoutMs"];
            created_at: components["schemas"]["Timestamp"];
            description: string | null;
            environment_id: components["schemas"]["Uuid"];
            health_check: components["schemas"]["HealthCheck"];
            id: components["schemas"]["Uuid"];
            name: string;
            organization_id: components["schemas"]["Uuid"];
            protocol: components["schemas"]["ServiceProtocol"];
            request_timeout_ms: components["schemas"]["RequestTimeoutMs"];
            /** @description Number of non-deleted routes targeting this service. */
            route_count: number;
            targets: components["schemas"]["UpstreamTarget"][];
            updated_at: components["schemas"]["Timestamp"];
            version: components["schemas"]["Version"];
        };
        /** @description Each list sorted by `id`. */
        ServiceDiff: {
            added: components["schemas"]["ServiceSnapshot"][];
            changed: components["schemas"]["ResourceChange"][];
            removed: components["schemas"]["ServiceSnapshot"][];
        };
        /**
         * @description Upstream protocol. Phase 2 supports HTTP/1.1 only; enum is extensible (`http2`, `grpc` later).
         * @enum {string}
         */
        ServiceProtocol: "http1";
        ServiceRef: {
            deleted: boolean;
            id: components["schemas"]["Uuid"];
            name: string;
        } | null;
        ServiceSnapshot: {
            connect_timeout_ms: number;
            /** @description schema_version 2 only. */
            health_check?: components["schemas"]["HealthCheck"];
            id: components["schemas"]["Uuid"];
            name: string;
            protocol: components["schemas"]["ServiceProtocol"];
            request_timeout_ms: number;
            targets: components["schemas"]["UpstreamTarget"][];
        };
        /** @description Lower-case hex SHA-256. */
        Sha256Hex: string;
        /** @description Lower-case DNS label, 1-40 chars. Immutable after creation. */
        Slug: string;
        /**
         * @description `none` = the gateway sent no response (status 0), e.g. the client disconnected first.
         * @enum {string}
         */
        StatusClass: "1xx" | "2xx" | "3xx" | "4xx" | "5xx" | "none";
        StatusClassCounts: {
            "1xx": number;
            "2xx": number;
            "3xx": number;
            "4xx": number;
            "5xx": number;
            none: number;
        };
        /**
         * @description Health of log ingestion, derived from the receiver's gateway-wide counters (never shown as
         *     counts). `unavailable`: no receiver write in the last 90 s. `degraded`: the receiver
         *     dropped entries during the requested window. `ok`: otherwise. See docs/API.md §15.4.
         */
        TelemetryStatus: {
            /** Format: date-time */
            last_write_at: string | null;
            /** @description True if any entry was dropped by the receiver during the window; results may be incomplete. */
            loss_detected: boolean;
            /** @enum {string} */
            status: "ok" | "degraded" | "unavailable";
        };
        /**
         * Format: date-time
         * @description RFC 3339 UTC timestamp with `Z`.
         * @example 2026-12-05T14:03:07.123Z
         */
        Timestamp: string;
        UpdateConsumerRequest: {
            description?: string | null;
            name?: string;
            version: components["schemas"]["Version"];
        };
        UpdateEnvironmentRequest: {
            description?: string | null;
            name?: string;
            version: components["schemas"]["Version"];
        };
        UpdateJwtIssuerRequest: {
            algorithms?: components["schemas"]["JwtAlgorithm"][];
            audiences?: string[];
            clock_skew_seconds?: number;
            description?: string | null;
            issuer?: string;
            jwks?: components["schemas"]["JwksInput"];
            jwks_source?: components["schemas"]["JwksSource"];
            jwks_url?: string | null;
            name?: string;
            version: components["schemas"]["Version"];
        };
        UpdateMembershipRequest: {
            role: components["schemas"]["Role"];
            version: components["schemas"]["Version"];
        };
        /** @description `type` cannot change. `config` must match the existing type (otherwise 422). */
        UpdatePolicyRequest: {
            config?: components["schemas"]["RateLimitConfig"] | components["schemas"]["IpPolicyConfig"] | components["schemas"]["CorsPolicyConfig"] | components["schemas"]["WebhookSignatureConfig"];
            description?: string | null;
            name?: string;
            version: components["schemas"]["Version"];
        };
        UpdateProjectRequest: {
            description?: string | null;
            name?: string;
            version: components["schemas"]["Version"];
        };
        UpdateRouteRequest: {
            auth?: components["schemas"]["RouteAuth"];
            description?: string | null;
            /**
             * Format: uuid
             * @description Required iff `auth = jwt`; a non-deleted issuer of the same environment. Must be `null` otherwise (send `null` explicitly when changing `auth` away from `jwt`).
             */
            jwt_issuer_id?: string | null;
            methods?: components["schemas"]["RouteMethods"];
            name?: string;
            path?: components["schemas"]["RoutePath"];
            path_match?: components["schemas"]["PathMatch"];
            policy_ids?: components["schemas"]["PolicyIdList"];
            prefix_rewrite?: components["schemas"]["PrefixRewrite"];
            priority?: components["schemas"]["RoutePriority"];
            retries?: components["schemas"]["RouteRetries"];
            service_id?: components["schemas"]["Uuid"];
            version: components["schemas"]["Version"];
        };
        UpdateServiceRequest: {
            connect_timeout_ms?: components["schemas"]["ConnectTimeoutMs"];
            description?: string | null;
            health_check?: components["schemas"]["HealthCheck"];
            name?: string;
            request_timeout_ms?: components["schemas"]["RequestTimeoutMs"];
            targets?: components["schemas"]["UpstreamTargetList"];
            version: components["schemas"]["Version"];
        };
        /**
         * @description Lower-case RFC 1123 hostname or canonical dotted-quad IPv4 (a host whose last label is
         *     numeric must be four decimal octets without leading zeros). No IPv6, port, scheme,
         *     userinfo, trailing dot or IDN. Destination rules (allowlist, denied ranges, DNS,
         *     internal names, denied ports) are applied on top: docs/GATEWAY_CONTRACT.md §9.
         * @example upstream-rest
         */
        UpstreamHost: string;
        UpstreamTarget: {
            host: components["schemas"]["UpstreamHost"];
            /** @description Denied: 22, 23, 25, 2375, 2376, 3000, 5432, 6379, 8000, 9901 (422 `destination_not_allowed`, reason `port_denied`). */
            port: number;
            /**
             * @description Envoy endpoint `load_balancing_weight` (round robin).
             * @default 100
             */
            weight: number;
        };
        UpstreamTargetInput: {
            host: components["schemas"]["UpstreamHost"];
            port: number;
            /** @default 100 */
            weight: number;
        };
        /** @description Unique by (host, port). Returned sorted by (host, port). */
        UpstreamTargetList: components["schemas"]["UpstreamTargetInput"][];
        User: {
            created_at: components["schemas"]["Timestamp"];
            /** Format: email */
            email: string;
            id: components["schemas"]["Uuid"];
            name: string;
            updated_at: components["schemas"]["Timestamp"];
        };
        /** @description Actor reference; `null` for system actions or if the user is not visible. */
        UserRef: {
            id: components["schemas"]["Uuid"];
            name: string;
        } | null;
        UserSummary: {
            /** Format: email */
            email: string;
            id: components["schemas"]["Uuid"];
            name: string;
        };
        /**
         * Format: uuid
         * @description UUIDv7. Opaque to clients.
         * @example 0193a6b2-7c1e-7a3b-9f10-2b6f4b8e2d11
         */
        Uuid: string;
        ValidationErrorResponse: {
            error: components["schemas"]["Error"] & Record<string, never>;
        };
        /** @description Optimistic-concurrency version; incremented on every update. */
        Version: number;
        /**
         * @description Signature scheme (docs/GATEWAY_CONTRACT.md §16.4). `github`: `X-Hub-Signature-256` over the body,
         *     no timestamp, so no replay protection. `stripe`: `Stripe-Signature` (`t`, `v1`). `slack`:
         *     `X-Slack-Signature` + `X-Slack-Request-Timestamp`. `standard_webhooks`: `webhook-id`,
         *     `webhook-timestamp`, `webhook-signature` (`v1`).
         * @enum {string}
         */
        WebhookProvider: "github" | "stripe" | "slack" | "standard_webhooks";
        /** @description Signing secret metadata. Never contains the value or its ciphertext. */
        WebhookSecret: {
            created_at: components["schemas"]["Timestamp"];
            created_by: components["schemas"]["UserRef"];
            environment_id: components["schemas"]["Uuid"];
            /**
             * Format: date-time
             * @description Set when the secret was kept valid for a grace period after a rotation.
             */
            expires_at: string | null;
            /** @description Keyed hash prefix for telling secrets apart; cannot be used to guess the value. */
            fingerprint: string;
            id: components["schemas"]["Uuid"];
            organization_id: components["schemas"]["Uuid"];
            policy_id: components["schemas"]["Uuid"];
            /** Format: date-time */
            revoked_at: string | null;
            /** @enum {string|null} */
            revoked_reason: "user" | "rotated" | "policy_deleted" | null;
            /** @enum {string} */
            source: "generated" | "provided";
            status: components["schemas"]["WebhookSecretStatus"];
        };
        /**
         * @description Derived at read time from `revoked_at` and `expires_at`.
         * @enum {string}
         */
        WebhookSecretStatus: "active" | "expired" | "revoked";
        WebhookSecretWithValue: components["schemas"]["WebhookSecret"] & {
            /** @description Present only when the server generated the secret (`generate` = true), and only in this response. */
            secret?: string;
        };
        /**
         * @description Requests to an attached route must carry a valid HMAC-SHA256 signature over the exact body, or
         *     the gateway answers 401 and the upstream never sees them. The body is buffered up to
         *     `max_body_bytes` (larger → 413). For providers that sign a timestamp, a delivery whose
         *     timestamp is more than `tolerance_seconds` from the gateway clock is rejected, and an exact
         *     resend within 2 × `tolerance_seconds` is rejected as a replay. `provider` cannot change after
         *     create.
         */
        WebhookSignatureConfig: {
            max_body_bytes: number;
            provider: components["schemas"]["WebhookProvider"];
            /** @description Required (30–3600) for `stripe`, `slack`, `standard_webhooks`; must be `null` for `github`. */
            tolerance_seconds: number | null;
        };
        WebhookSignaturePolicy: components["schemas"]["PolicyBase"] & {
            /** @description Usable signing secrets. 0 means every delivery to attached routes is rejected. */
            active_secret_count: number;
            config: components["schemas"]["WebhookSignatureConfig"];
            /** @constant */
            type: "webhook_signature";
        } & {
            /**
             * @description discriminator enum property added by openapi-typescript
             * @enum {string}
             */
            type: "webhook_signature";
        };
    };
    responses: {
        /**
         * @description Conflicts with current state. `code` is one of `stale_version` (details.current_version),
         *     `last_owner`, `resource_not_empty`, `conflict` (e.g. unique name/slug lost a race).
         *     Phase 2 adds `resource_in_use` (service referenced by routes; details.route_ids),
         *     `environment_published`, `no_changes` (details.configuration_version_id = effective
         *     version), `idempotency_key_in_flight`. Phase 3 adds `resource_in_use` for policies and JWT
         *     issuers attached to routes (details.route_ids), `key_not_active`, `key_already_rotated`,
         *     `jwks_source_inline`.
         */
        Conflict: {
            headers: {
                "X-Request-Id": components["headers"]["X-Request-Id"];
                [name: string]: unknown;
            };
            content: {
                /**
                 * @example {
                 *       "error": {
                 *         "code": "stale_version",
                 *         "message": "This resource was changed by someone else. Reload and try again.",
                 *         "request_id": "0193a6b2-7c1e-7a3b-9f10-2b6f4b8e2d11",
                 *         "details": {
                 *           "current_version": 4
                 *         }
                 *       }
                 *     }
                 */
                "application/json": components["schemas"]["ErrorResponse"];
            };
        };
        /** @description CSRF token missing or invalid (Laravel status 419). `code` = `csrf_token_mismatch`. */
        CsrfTokenMismatch: {
            headers: {
                "X-Request-Id": components["headers"]["X-Request-Id"];
                [name: string]: unknown;
            };
            content: {
                "application/json": components["schemas"]["ErrorResponse"];
            };
        };
        /** @description Accepted. Body is the queued deployment; poll `Location`. */
        DeploymentAccepted: {
            headers: {
                /** @description `/api/v1/deployments/{id}` */
                Location?: string;
                "Retry-After": components["headers"]["Retry-After"];
                "X-Request-Id": components["headers"]["X-Request-Id"];
                [name: string]: unknown;
            };
            content: {
                "application/json": {
                    data: components["schemas"]["Deployment"];
                };
            };
        };
        /** @description Member of the owning organization, but the role does not permit this action. `code` = `forbidden`. */
        Forbidden: {
            headers: {
                "X-Request-Id": components["headers"]["X-Request-Id"];
                [name: string]: unknown;
            };
            content: {
                /**
                 * @example {
                 *       "error": {
                 *         "code": "forbidden",
                 *         "message": "You do not have permission to perform this action.",
                 *         "request_id": "0193a6b2-7c1e-7a3b-9f10-2b6f4b8e2d11"
                 *       }
                 *     }
                 */
                "application/json": components["schemas"]["ErrorResponse"];
            };
        };
        /** @description `Idempotency-Key` header missing or invalid. `code` = `idempotency_key_required` (or `bad_request` for malformed JSON). */
        IdempotencyKeyRequired: {
            headers: {
                "X-Request-Id": components["headers"]["X-Request-Id"];
                [name: string]: unknown;
            };
            content: {
                "application/json": components["schemas"]["ErrorResponse"];
            };
        };
        /** @description Success, no body. */
        NoContent: {
            headers: {
                "X-Request-Id": components["headers"]["X-Request-Id"];
                [name: string]: unknown;
            };
            content?: never;
        };
        /** @description Resource does not exist or belongs to an organization the user is not a member of. `code` = `not_found`. */
        NotFound: {
            headers: {
                "X-Request-Id": components["headers"]["X-Request-Id"];
                [name: string]: unknown;
            };
            content: {
                /**
                 * @example {
                 *       "error": {
                 *         "code": "not_found",
                 *         "message": "Resource not found.",
                 *         "request_id": "0193a6b2-7c1e-7a3b-9f10-2b6f4b8e2d11"
                 *       }
                 *     }
                 */
                "application/json": components["schemas"]["ErrorResponse"];
            };
        };
        /**
         * @description `code` = `document_too_large` (the OpenAPI document exceeds 1,048,576 UTF-8 bytes;
         *     `details.max_bytes`), or `payload_too_large` (the whole request body exceeds 3 MiB).
         */
        PayloadTooLarge: {
            headers: {
                "X-Request-Id": components["headers"]["X-Request-Id"];
                [name: string]: unknown;
            };
            content: {
                /**
                 * @example {
                 *       "error": {
                 *         "code": "document_too_large",
                 *         "message": "The document is larger than 1 MiB.",
                 *         "request_id": "0193a6b2-7c1e-7a3b-9f10-2b6f4b8e2d11",
                 *         "details": {
                 *           "max_bytes": 1048576
                 *         }
                 *       }
                 *     }
                 */
                "application/json": components["schemas"]["ErrorResponse"];
            };
        };
        /**
         * @description `code` = `route_conflict` (another route has the same priority, path_match and path
         *     with overlapping methods; `details.conflicts` sorted by `route_id`), or
         *     `stale_version` on PATCH.
         */
        RouteConflict: {
            headers: {
                "X-Request-Id": components["headers"]["X-Request-Id"];
                [name: string]: unknown;
            };
            content: {
                /**
                 * @example {
                 *       "error": {
                 *         "code": "route_conflict",
                 *         "message": "Another route in this environment matches the same requests.",
                 *         "request_id": "0193a6b2-7c1e-7a3b-9f10-2b6f4b8e2d11",
                 *         "details": {
                 *           "conflicts": [
                 *             {
                 *               "route_id": "01938f4e-1a00-7000-8000-00000000c001",
                 *               "name": "users",
                 *               "priority": 10,
                 *               "path_match": "prefix",
                 *               "path": "/api/users",
                 *               "overlapping_methods": [
                 *                 "GET"
                 *               ]
                 *             }
                 *           ]
                 *         }
                 *       }
                 *     }
                 */
                "application/json": components["schemas"]["ErrorResponse"];
            };
        };
        /** @description Throttled. `code` = `rate_limited`. */
        TooManyRequests: {
            headers: {
                "Retry-After": components["headers"]["Retry-After"];
                "X-Request-Id": components["headers"]["X-Request-Id"];
                [name: string]: unknown;
            };
            content: {
                "application/json": components["schemas"]["ErrorResponse"];
            };
        };
        /** @description Not authenticated (no or expired session). `code` = `unauthenticated`. */
        Unauthenticated: {
            headers: {
                "X-Request-Id": components["headers"]["X-Request-Id"];
                [name: string]: unknown;
            };
            content: {
                /**
                 * @example {
                 *       "error": {
                 *         "code": "unauthenticated",
                 *         "message": "Unauthenticated.",
                 *         "request_id": "0193a6b2-7c1e-7a3b-9f10-2b6f4b8e2d11"
                 *       }
                 *     }
                 */
                "application/json": components["schemas"]["ErrorResponse"];
            };
        };
        /**
         * @description Semantic or validation failure. `code` is one of `validation_failed` (field errors),
         *     `destination_not_allowed` (field errors on `targets.N.host`/`targets.N.port`,
         *     `details.targets[] = {index, reason}`), `limit_exceeded` (`details.limit`,
         *     `details.max`), `configuration_invalid` (`details.problems[]`, items
         *     `ConfigurationProblem`), `idempotency_key_reused`. Phase 3 adds `retries_require_safe_methods`,
         *     `rate_limit_requires_auth`, `cors_requires_options`, `policy_type_conflict`,
         *     `cidr_not_canonical` (`details.entries[] = {field, value, canonical}`),
         *     `cors_credentials_wildcard`, `jwks_fetch_failed` (`details.reason`, a `JwksFetchReason`),
         *     `jwks_invalid` (`details.reason` ∈ `invalid_json`, `invalid_jwks`, `no_usable_keys`,
         *     `too_many_keys`; `details.dropped`). See docs/API.md §14. Phase 4 adds
         *     `invalid_time_range`, `too_many_points`, `yaml_alias_not_allowed`, `yaml_tag_not_allowed`,
         *     `external_ref_not_allowed` (`details.pointers`), `document_too_deep` (`details.max_depth`),
         *     `too_many_operations` (`details.limit` ∈ `paths`, `operations`, `nodes`; `details.max`),
         *     `invalid_openapi` (`details.reason`, optional `details.line`/`details.column`) and
         *     `document_digest_mismatch`. See docs/API.md §15.
         */
        UnprocessableEntity: {
            headers: {
                "X-Request-Id": components["headers"]["X-Request-Id"];
                [name: string]: unknown;
            };
            content: {
                "application/json": components["schemas"]["ErrorResponse"];
            };
        };
        /** @description Validation failed. `code` = `validation_failed` (or `invalid_credentials` on login). */
        ValidationFailed: {
            headers: {
                "X-Request-Id": components["headers"]["X-Request-Id"];
                [name: string]: unknown;
            };
            content: {
                /**
                 * @example {
                 *       "error": {
                 *         "code": "validation_failed",
                 *         "message": "The given data was invalid.",
                 *         "request_id": "0193a6b2-7c1e-7a3b-9f10-2b6f4b8e2d11",
                 *         "fields": {
                 *           "slug": [
                 *             "The slug has already been taken."
                 *           ]
                 *         }
                 *       }
                 *     }
                 */
                "application/json": components["schemas"]["ValidationErrorResponse"];
            };
        };
    };
    parameters: {
        ApiKeyId: components["schemas"]["Uuid"];
        AuditLogId: components["schemas"]["Uuid"];
        ConfigurationId: components["schemas"]["Uuid"];
        ConsumerId: components["schemas"]["Uuid"];
        /** @description Opaque cursor from `meta.next_cursor` / `meta.prev_cursor`. Bound to sort and filters. */
        Cursor: string;
        DeploymentId: components["schemas"]["Uuid"];
        EnvironmentId: components["schemas"]["Uuid"];
        /** @description Inclusive start of the time window (RFC 3339). See each operation for defaults and maximum span. */
        From: string;
        /**
         * @description Client-generated key (use a UUID). Scope (user, environment, endpoint, key), retained
         *     24 h. Missing or invalid → 400 `idempotency_key_required`.
         */
        IdempotencyKey: string;
        JwtIssuerId: components["schemas"]["Uuid"];
        /** @description Page size. Values outside 1..100 return 422. */
        Limit: number;
        MembershipId: components["schemas"]["Uuid"];
        /** @description Sort field; `-` prefix for descending. `id` is always appended as a tie-breaker. */
        NameSort: "name" | "-name" | "created_at" | "-created_at";
        OrganizationId: components["schemas"]["Uuid"];
        PolicyId: components["schemas"]["Uuid"];
        ProjectId: components["schemas"]["Uuid"];
        RequestLogId: components["schemas"]["Uuid"];
        RouteId: components["schemas"]["Uuid"];
        /** @description Case-insensitive substring search on name and slug; for memberships, on user name and email. */
        Search: string;
        ServiceId: components["schemas"]["Uuid"];
        /** @description Exclusive end of the time window (RFC 3339). Must be after `from`. */
        To: string;
        WebhookSecretId: components["schemas"]["Uuid"];
        /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
        XRequestId: string;
    };
    requestBodies: never;
    headers: {
        /** @description URL of the created resource. */
        Location: string;
        /** @description Seconds until the request may be retried. Conditional: on getDeployment it is sent only while the deployment is non-terminal (queued, writing, observing). */
        "Retry-After": number;
        /** @description Request correlation ID (echoed if valid, otherwise generated UUIDv7). */
        "X-Request-Id": string;
    };
    pathItems: never;
}
export type $defs = Record<string, never>;
export interface operations {
    getAuditLog: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                audit_log: components["parameters"]["AuditLogId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description The audit log row. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["AuditLog"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
        };
    };
    login: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path?: never;
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["LoginRequest"];
            };
        };
        responses: {
            /** @description Signed in. Returns the same body as `GET /api/v1/me`. */
            200: {
                headers: {
                    /** @description Regenerated session cookie and rotated `XSRF-TOKEN`. */
                    "Set-Cookie"?: string;
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["MeResponse"];
                };
            };
            419: components["responses"]["CsrfTokenMismatch"];
            422: components["responses"]["ValidationFailed"];
            429: components["responses"]["TooManyRequests"];
        };
    };
    logout: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            204: components["responses"]["NoContent"];
            401: components["responses"]["Unauthenticated"];
            419: components["responses"]["CsrfTokenMismatch"];
        };
    };
    getConfigurationVersion: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                configuration: components["parameters"]["ConfigurationId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description The version including `spec` and the rendered `fragment`. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["ConfigurationVersionDetail"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
        };
    };
    diffConfigurationVersions: {
        parameters: {
            query?: {
                against?: components["schemas"]["Uuid"];
            };
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                configuration: components["parameters"]["ConfigurationId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description The diff. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["ConfigurationDiff"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
            422: components["responses"]["ValidationFailed"];
        };
    };
    getConsumer: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                consumer: components["parameters"]["ConsumerId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description The consumer. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Consumer"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
        };
    };
    deleteConsumer: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                consumer: components["parameters"]["ConsumerId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            204: components["responses"]["NoContent"];
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            419: components["responses"]["CsrfTokenMismatch"];
        };
    };
    updateConsumer: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                consumer: components["parameters"]["ConsumerId"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["UpdateConsumerRequest"];
            };
        };
        responses: {
            /** @description Updated consumer. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Consumer"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            409: components["responses"]["Conflict"];
            419: components["responses"]["CsrfTokenMismatch"];
            422: components["responses"]["UnprocessableEntity"];
        };
    };
    listApiKeys: {
        parameters: {
            query?: {
                /** @description Opaque cursor from `meta.next_cursor` / `meta.prev_cursor`. Bound to sort and filters. */
                cursor?: components["parameters"]["Cursor"];
                /** @description Page size. Values outside 1..100 return 422. */
                limit?: components["parameters"]["Limit"];
                sort?: "-created_at" | "created_at";
                /** @description Only keys with this derived status. */
                status?: components["schemas"]["ApiKeyStatus"];
            };
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                consumer: components["parameters"]["ConsumerId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description A page of API keys. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["ApiKey"][];
                        meta: components["schemas"]["CursorMeta"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
            422: components["responses"]["ValidationFailed"];
        };
    };
    createApiKey: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                consumer: components["parameters"]["ConsumerId"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["CreateApiKeyRequest"];
            };
        };
        responses: {
            /** @description API key created. The only response that contains the secret (with rotate). */
            201: {
                headers: {
                    /** @description Always `no-store` (the body contains a secret). */
                    "Cache-Control"?: "no-store";
                    Location: components["headers"]["Location"];
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["ApiKeyWithSecret"];
                        meta: components["schemas"]["ApiKeyMutationMeta"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            419: components["responses"]["CsrfTokenMismatch"];
            422: components["responses"]["UnprocessableEntity"];
            429: components["responses"]["TooManyRequests"];
        };
    };
    getDeployment: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                deployment: components["parameters"]["DeploymentId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description The deployment. */
            200: {
                headers: {
                    "Retry-After": components["headers"]["Retry-After"];
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Deployment"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
        };
    };
    getEnvironment: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description The environment. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Environment"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
        };
    };
    deleteEnvironment: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            204: components["responses"]["NoContent"];
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            409: components["responses"]["Conflict"];
            419: components["responses"]["CsrfTokenMismatch"];
        };
    };
    updateEnvironment: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["UpdateEnvironmentRequest"];
            };
        };
        responses: {
            /** @description Updated environment. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Environment"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            409: components["responses"]["Conflict"];
            419: components["responses"]["CsrfTokenMismatch"];
            422: components["responses"]["ValidationFailed"];
        };
    };
    listConfigurationVersions: {
        parameters: {
            query?: {
                /** @description Opaque cursor from `meta.next_cursor` / `meta.prev_cursor`. Bound to sort and filters. */
                cursor?: components["parameters"]["Cursor"];
                /** @description Page size. Values outside 1..100 return 422. */
                limit?: components["parameters"]["Limit"];
                sort?: "-number" | "number";
            };
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description A page of configuration versions. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["ConfigurationVersion"][];
                        meta: components["schemas"]["CursorMeta"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
            422: components["responses"]["ValidationFailed"];
        };
    };
    publishConfiguration: {
        parameters: {
            query?: never;
            header: {
                /**
                 * @description Client-generated key (use a UUID). Scope (user, environment, endpoint, key), retained
                 *     24 h. Missing or invalid → 400 `idempotency_key_required`.
                 */
                "Idempotency-Key": components["parameters"]["IdempotencyKey"];
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        requestBody?: {
            content: {
                "application/json": components["schemas"]["PublishConfigurationRequest"];
            };
        };
        responses: {
            202: components["responses"]["DeploymentAccepted"];
            400: components["responses"]["IdempotencyKeyRequired"];
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            409: components["responses"]["Conflict"];
            419: components["responses"]["CsrfTokenMismatch"];
            422: components["responses"]["UnprocessableEntity"];
            429: components["responses"]["TooManyRequests"];
        };
    };
    rollbackConfiguration: {
        parameters: {
            query?: never;
            header: {
                /**
                 * @description Client-generated key (use a UUID). Scope (user, environment, endpoint, key), retained
                 *     24 h. Missing or invalid → 400 `idempotency_key_required`.
                 */
                "Idempotency-Key": components["parameters"]["IdempotencyKey"];
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["RollbackConfigurationRequest"];
            };
        };
        responses: {
            202: components["responses"]["DeploymentAccepted"];
            400: components["responses"]["IdempotencyKeyRequired"];
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            409: components["responses"]["Conflict"];
            419: components["responses"]["CsrfTokenMismatch"];
            422: components["responses"]["UnprocessableEntity"];
            429: components["responses"]["TooManyRequests"];
        };
    };
    validateConfiguration: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Validation result. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["ConfigurationValidation"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
            419: components["responses"]["CsrfTokenMismatch"];
            429: components["responses"]["TooManyRequests"];
        };
    };
    listConsumers: {
        parameters: {
            query?: {
                /** @description Opaque cursor from `meta.next_cursor` / `meta.prev_cursor`. Bound to sort and filters. */
                cursor?: components["parameters"]["Cursor"];
                /** @description Page size. Values outside 1..100 return 422. */
                limit?: components["parameters"]["Limit"];
                /** @description Case-insensitive substring search on name and slug; for memberships, on user name and email. */
                q?: components["parameters"]["Search"];
                /** @description Sort field; `-` prefix for descending. `id` is always appended as a tie-breaker. */
                sort?: components["parameters"]["NameSort"];
            };
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description A page of consumers. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Consumer"][];
                        meta: components["schemas"]["CursorMeta"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
            422: components["responses"]["ValidationFailed"];
        };
    };
    createConsumer: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["CreateConsumerRequest"];
            };
        };
        responses: {
            /** @description Consumer created. */
            201: {
                headers: {
                    Location: components["headers"]["Location"];
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Consumer"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            409: components["responses"]["Conflict"];
            419: components["responses"]["CsrfTokenMismatch"];
            422: components["responses"]["UnprocessableEntity"];
        };
    };
    listDeployments: {
        parameters: {
            query?: {
                /** @description Opaque cursor from `meta.next_cursor` / `meta.prev_cursor`. Bound to sort and filters. */
                cursor?: components["parameters"]["Cursor"];
                /** @description Page size. Values outside 1..100 return 422. */
                limit?: components["parameters"]["Limit"];
                sort?: "-queued_at" | "queued_at";
                state?: components["schemas"]["DeploymentState"];
            };
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description A page of deployments. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Deployment"][];
                        meta: components["schemas"]["CursorMeta"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
            422: components["responses"]["ValidationFailed"];
        };
    };
    listGatewayNodes: {
        parameters: {
            query?: {
                /** @description Opaque cursor from `meta.next_cursor` / `meta.prev_cursor`. Bound to sort and filters. */
                cursor?: components["parameters"]["Cursor"];
                /** @description Page size. Values outside 1..100 return 422. */
                limit?: components["parameters"]["Limit"];
            };
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Gateway node status for this environment. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["GatewayNodeStatus"][];
                        meta: components["schemas"]["CursorMeta"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
            422: components["responses"]["ValidationFailed"];
        };
    };
    listJwtIssuers: {
        parameters: {
            query?: {
                /** @description Opaque cursor from `meta.next_cursor` / `meta.prev_cursor`. Bound to sort and filters. */
                cursor?: components["parameters"]["Cursor"];
                /** @description Page size. Values outside 1..100 return 422. */
                limit?: components["parameters"]["Limit"];
                /** @description Case-insensitive substring search on name and slug; for memberships, on user name and email. */
                q?: components["parameters"]["Search"];
                /** @description Sort field; `-` prefix for descending. `id` is always appended as a tie-breaker. */
                sort?: components["parameters"]["NameSort"];
            };
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description A page of JWT issuers. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["JwtIssuer"][];
                        meta: components["schemas"]["CursorMeta"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
            422: components["responses"]["ValidationFailed"];
        };
    };
    createJwtIssuer: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["CreateJwtIssuerRequest"];
            };
        };
        responses: {
            /** @description Issuer created. */
            201: {
                headers: {
                    Location: components["headers"]["Location"];
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["JwtIssuer"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            409: components["responses"]["Conflict"];
            419: components["responses"]["CsrfTokenMismatch"];
            422: components["responses"]["UnprocessableEntity"];
            429: components["responses"]["TooManyRequests"];
        };
    };
    getEnvironmentMetrics: {
        parameters: {
            query?: {
                /** @description Inclusive start of the time window (RFC 3339). See each operation for defaults and maximum span. */
                from?: components["parameters"]["From"];
                granularity?: components["schemas"]["MetricGranularity"];
                group_by?: "none" | "route" | "status_class";
                /** @description Preset window ending now. Ignored when `from` and `to` are given. */
                range?: "15m" | "1h" | "6h" | "24h" | "7d" | "30d";
                /** @description Restrict everything to one route of this environment (unknown → empty result). */
                route_id?: components["schemas"]["Uuid"];
                /** @description Exclusive end of the time window (RFC 3339). Must be after `from`. */
                to?: components["parameters"]["To"];
            };
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description Metrics for the window. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["EnvironmentMetrics"];
                        meta: {
                            telemetry: components["schemas"]["TelemetryStatus"];
                        };
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
            422: components["responses"]["UnprocessableEntity"];
        };
    };
    applyOpenApiImport: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["OpenApiImportApplyRequest"];
            };
        };
        responses: {
            /** @description Routes created in the draft. */
            201: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["OpenApiImportResult"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            409: components["responses"]["RouteConflict"];
            413: components["responses"]["PayloadTooLarge"];
            419: components["responses"]["CsrfTokenMismatch"];
            422: components["responses"]["UnprocessableEntity"];
            429: components["responses"]["TooManyRequests"];
        };
    };
    previewOpenApiImport: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["OpenApiImportPreviewRequest"];
            };
        };
        responses: {
            /** @description Proposed routes. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["OpenApiImportPreview"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            413: components["responses"]["PayloadTooLarge"];
            419: components["responses"]["CsrfTokenMismatch"];
            422: components["responses"]["UnprocessableEntity"];
            429: components["responses"]["TooManyRequests"];
        };
    };
    listPolicies: {
        parameters: {
            query?: {
                /** @description Opaque cursor from `meta.next_cursor` / `meta.prev_cursor`. Bound to sort and filters. */
                cursor?: components["parameters"]["Cursor"];
                /** @description Page size. Values outside 1..100 return 422. */
                limit?: components["parameters"]["Limit"];
                /** @description Case-insensitive substring search on name and slug; for memberships, on user name and email. */
                q?: components["parameters"]["Search"];
                /** @description Sort field; `-` prefix for descending. `id` is always appended as a tie-breaker. */
                sort?: components["parameters"]["NameSort"];
                type?: components["schemas"]["PolicyType"];
            };
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description A page of policies. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Policy"][];
                        meta: components["schemas"]["CursorMeta"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
            422: components["responses"]["ValidationFailed"];
        };
    };
    createPolicy: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["CreatePolicyRequest"];
            };
        };
        responses: {
            /** @description Policy created. */
            201: {
                headers: {
                    Location: components["headers"]["Location"];
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Policy"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            409: components["responses"]["Conflict"];
            419: components["responses"]["CsrfTokenMismatch"];
            422: components["responses"]["UnprocessableEntity"];
        };
    };
    listRequestLogs: {
        parameters: {
            query?: {
                consumer_id?: components["schemas"]["Uuid"];
                /** @description Opaque cursor from `meta.next_cursor` / `meta.prev_cursor`. Bound to sort and filters. */
                cursor?: components["parameters"]["Cursor"];
                /** @description Inclusive start of the time window (RFC 3339). See each operation for defaults and maximum span. */
                from?: components["parameters"]["From"];
                /** @description Page size. Values outside 1..100 return 422. */
                limit?: components["parameters"]["Limit"];
                method?: components["schemas"]["LoggedMethod"];
                /** @description Only requests that took at least this long. */
                min_duration_ms?: number;
                /** @description Exact gateway request id (the `x-request-id` response header). */
                request_id?: components["schemas"]["Uuid"];
                route_id?: components["schemas"]["Uuid"];
                service_id?: components["schemas"]["Uuid"];
                sort?: "-occurred_at" | "occurred_at";
                /** @description Exact HTTP status; `0` means no response was sent. */
                status?: number;
                status_class?: components["schemas"]["StatusClass"];
                /** @description Exclusive end of the time window (RFC 3339). Must be after `from`. */
                to?: components["parameters"]["To"];
            };
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description A page of request logs. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["RequestLog"][];
                        meta: components["schemas"]["RequestLogListMeta"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
            422: components["responses"]["UnprocessableEntity"];
        };
    };
    listRoutes: {
        parameters: {
            query?: {
                /** @description Opaque cursor from `meta.next_cursor` / `meta.prev_cursor`. Bound to sort and filters. */
                cursor?: components["parameters"]["Cursor"];
                /** @description Page size. Values outside 1..100 return 422. */
                limit?: components["parameters"]["Limit"];
                /** @description Case-insensitive substring search on name and slug; for memberships, on user name and email. */
                q?: components["parameters"]["Search"];
                /** @description Only routes targeting this service. */
                service_id?: components["schemas"]["Uuid"];
                sort?: "-priority" | "priority" | "name" | "-name" | "created_at" | "-created_at";
            };
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description A page of routes. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Route"][];
                        meta: components["schemas"]["CursorMeta"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
            422: components["responses"]["ValidationFailed"];
        };
    };
    createRoute: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["CreateRouteRequest"];
            };
        };
        responses: {
            /** @description Route created. */
            201: {
                headers: {
                    Location: components["headers"]["Location"];
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Route"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            409: components["responses"]["RouteConflict"];
            419: components["responses"]["CsrfTokenMismatch"];
            422: components["responses"]["UnprocessableEntity"];
        };
    };
    listServices: {
        parameters: {
            query?: {
                /** @description Opaque cursor from `meta.next_cursor` / `meta.prev_cursor`. Bound to sort and filters. */
                cursor?: components["parameters"]["Cursor"];
                /** @description Page size. Values outside 1..100 return 422. */
                limit?: components["parameters"]["Limit"];
                /** @description Case-insensitive substring search on name and slug; for memberships, on user name and email. */
                q?: components["parameters"]["Search"];
                /** @description Sort field; `-` prefix for descending. `id` is always appended as a tie-breaker. */
                sort?: components["parameters"]["NameSort"];
            };
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description A page of services. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Service"][];
                        meta: components["schemas"]["CursorMeta"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
            422: components["responses"]["ValidationFailed"];
        };
    };
    createService: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                environment: components["parameters"]["EnvironmentId"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["CreateServiceRequest"];
            };
        };
        responses: {
            /** @description Service created. */
            201: {
                headers: {
                    Location: components["headers"]["Location"];
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Service"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            409: components["responses"]["Conflict"];
            419: components["responses"]["CsrfTokenMismatch"];
            422: components["responses"]["UnprocessableEntity"];
        };
    };
    getJwtIssuer: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                issuer: components["parameters"]["JwtIssuerId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description The issuer. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["JwtIssuer"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
        };
    };
    deleteJwtIssuer: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                issuer: components["parameters"]["JwtIssuerId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            204: components["responses"]["NoContent"];
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            409: components["responses"]["Conflict"];
            419: components["responses"]["CsrfTokenMismatch"];
        };
    };
    updateJwtIssuer: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                issuer: components["parameters"]["JwtIssuerId"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["UpdateJwtIssuerRequest"];
            };
        };
        responses: {
            /** @description Updated issuer. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["JwtIssuer"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            409: components["responses"]["Conflict"];
            419: components["responses"]["CsrfTokenMismatch"];
            422: components["responses"]["UnprocessableEntity"];
            429: components["responses"]["TooManyRequests"];
        };
    };
    refreshJwtIssuerKeys: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                issuer: components["parameters"]["JwtIssuerId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description The issuer after the refresh. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["JwtIssuer"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            409: components["responses"]["Conflict"];
            419: components["responses"]["CsrfTokenMismatch"];
            422: components["responses"]["UnprocessableEntity"];
            429: components["responses"]["TooManyRequests"];
        };
    };
    getApiKey: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                key: components["parameters"]["ApiKeyId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description The API key. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["ApiKey"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
        };
    };
    revokeApiKey: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                key: components["parameters"]["ApiKeyId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description The revoked key. */
            200: {
                headers: {
                    /** @description Always `no-store` (the body contains a secret). */
                    "Cache-Control"?: "no-store";
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["ApiKey"];
                        meta: components["schemas"]["ApiKeyMutationMeta"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            419: components["responses"]["CsrfTokenMismatch"];
        };
    };
    rotateApiKey: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                key: components["parameters"]["ApiKeyId"];
            };
            cookie?: never;
        };
        requestBody?: {
            content: {
                "application/json": components["schemas"]["RotateApiKeyRequest"];
            };
        };
        responses: {
            /** @description Rotated. `data.key` is the new key (with secret); `data.previous_key` is the old key after the change. */
            201: {
                headers: {
                    /** @description Always `no-store` (the body contains a secret). */
                    "Cache-Control"?: "no-store";
                    Location: components["headers"]["Location"];
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: {
                            key: components["schemas"]["ApiKeyWithSecret"];
                            previous_key: components["schemas"]["ApiKey"];
                        };
                        meta: components["schemas"]["ApiKeyMutationMeta"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            409: components["responses"]["Conflict"];
            419: components["responses"]["CsrfTokenMismatch"];
            422: components["responses"]["UnprocessableEntity"];
            429: components["responses"]["TooManyRequests"];
        };
    };
    getMe: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description The authenticated user with all memberships. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": components["schemas"]["MeResponse"];
                };
            };
            401: components["responses"]["Unauthenticated"];
        };
    };
    removeMembership: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                membership: components["parameters"]["MembershipId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            204: components["responses"]["NoContent"];
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            409: components["responses"]["Conflict"];
            419: components["responses"]["CsrfTokenMismatch"];
        };
    };
    updateMembershipRole: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                membership: components["parameters"]["MembershipId"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["UpdateMembershipRequest"];
            };
        };
        responses: {
            /** @description Updated membership. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Membership"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            409: components["responses"]["Conflict"];
            419: components["responses"]["CsrfTokenMismatch"];
            422: components["responses"]["ValidationFailed"];
        };
    };
    listOrganizations: {
        parameters: {
            query?: {
                /** @description Opaque cursor from `meta.next_cursor` / `meta.prev_cursor`. Bound to sort and filters. */
                cursor?: components["parameters"]["Cursor"];
                /** @description Page size. Values outside 1..100 return 422. */
                limit?: components["parameters"]["Limit"];
                /** @description Case-insensitive substring search on name and slug; for memberships, on user name and email. */
                q?: components["parameters"]["Search"];
                sort?: "name" | "-name" | "created_at" | "-created_at";
            };
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description A page of organizations. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Organization"][];
                        meta: components["schemas"]["CursorMeta"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            422: components["responses"]["ValidationFailed"];
        };
    };
    getOrganization: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                organization: components["parameters"]["OrganizationId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description The organization. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Organization"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
        };
    };
    listAuditLogs: {
        parameters: {
            query?: {
                /** @description Comma-separated exact action names (at most 10), e.g. `route.created,route.deleted`. */
                action?: string;
                actor_type?: "user" | "system";
                actor_user_id?: components["schemas"]["Uuid"];
                /** @description Opaque cursor from `meta.next_cursor` / `meta.prev_cursor`. Bound to sort and filters. */
                cursor?: components["parameters"]["Cursor"];
                /** @description Rows recorded against this environment (unknown or foreign IDs match nothing). */
                environment_id?: components["schemas"]["Uuid"];
                /** @description Inclusive start of the time window (RFC 3339). See each operation for defaults and maximum span. */
                from?: components["parameters"]["From"];
                /** @description Page size. Values outside 1..100 return 422. */
                limit?: components["parameters"]["Limit"];
                resource_id?: components["schemas"]["Uuid"];
                resource_type?: string;
                sort?: "-occurred_at" | "occurred_at";
                /** @description Exclusive end of the time window (RFC 3339). Must be after `from`. */
                to?: components["parameters"]["To"];
            };
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                organization: components["parameters"]["OrganizationId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description A page of audit log rows. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["AuditLogSummary"][];
                        meta: components["schemas"]["CursorMeta"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            422: components["responses"]["UnprocessableEntity"];
        };
    };
    listMemberships: {
        parameters: {
            query?: {
                /** @description Opaque cursor from `meta.next_cursor` / `meta.prev_cursor`. Bound to sort and filters. */
                cursor?: components["parameters"]["Cursor"];
                /** @description Page size. Values outside 1..100 return 422. */
                limit?: components["parameters"]["Limit"];
                /** @description Case-insensitive substring search on name and slug; for memberships, on user name and email. */
                q?: components["parameters"]["Search"];
                role?: components["schemas"]["Role"];
                sort?: "created_at" | "-created_at" | "role" | "-role";
            };
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                organization: components["parameters"]["OrganizationId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description A page of memberships. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Membership"][];
                        meta: components["schemas"]["CursorMeta"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
            422: components["responses"]["ValidationFailed"];
        };
    };
    listProjects: {
        parameters: {
            query?: {
                /** @description Opaque cursor from `meta.next_cursor` / `meta.prev_cursor`. Bound to sort and filters. */
                cursor?: components["parameters"]["Cursor"];
                /** @description Page size. Values outside 1..100 return 422. */
                limit?: components["parameters"]["Limit"];
                /** @description Case-insensitive substring search on name and slug; for memberships, on user name and email. */
                q?: components["parameters"]["Search"];
                /** @description Sort field; `-` prefix for descending. `id` is always appended as a tie-breaker. */
                sort?: components["parameters"]["NameSort"];
            };
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                organization: components["parameters"]["OrganizationId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description A page of projects. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Project"][];
                        meta: components["schemas"]["CursorMeta"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
            422: components["responses"]["ValidationFailed"];
        };
    };
    createProject: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                organization: components["parameters"]["OrganizationId"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["CreateProjectRequest"];
            };
        };
        responses: {
            /** @description Project created. */
            201: {
                headers: {
                    Location: components["headers"]["Location"];
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Project"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            409: components["responses"]["Conflict"];
            419: components["responses"]["CsrfTokenMismatch"];
            422: components["responses"]["ValidationFailed"];
        };
    };
    getPolicy: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                policy: components["parameters"]["PolicyId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description The policy. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Policy"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
        };
    };
    deletePolicy: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                policy: components["parameters"]["PolicyId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            204: components["responses"]["NoContent"];
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            409: components["responses"]["Conflict"];
            419: components["responses"]["CsrfTokenMismatch"];
        };
    };
    updatePolicy: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                policy: components["parameters"]["PolicyId"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["UpdatePolicyRequest"];
            };
        };
        responses: {
            /** @description Updated policy. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Policy"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            409: components["responses"]["Conflict"];
            419: components["responses"]["CsrfTokenMismatch"];
            422: components["responses"]["UnprocessableEntity"];
        };
    };
    listWebhookSecrets: {
        parameters: {
            query?: {
                /** @description Opaque cursor from `meta.next_cursor` / `meta.prev_cursor`. Bound to sort and filters. */
                cursor?: components["parameters"]["Cursor"];
                /** @description Page size. Values outside 1..100 return 422. */
                limit?: components["parameters"]["Limit"];
                status?: components["schemas"]["WebhookSecretStatus"];
            };
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                policy: components["parameters"]["PolicyId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description A page of signing secrets. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["WebhookSecret"][];
                        meta: components["schemas"]["CursorMeta"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
            422: components["responses"]["ValidationFailed"];
        };
    };
    createWebhookSecret: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                policy: components["parameters"]["PolicyId"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["CreateWebhookSecretRequest"];
            };
        };
        responses: {
            /** @description Secret added. */
            201: {
                headers: {
                    /** @description Always `no-store` (the body may contain a secret). */
                    "Cache-Control"?: "no-store";
                    /** @description The policy's secret list, `/api/v1/policies/{policy}/webhook-secrets` (there is no single-secret GET). */
                    Location?: string;
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["WebhookSecretWithValue"];
                        meta: components["schemas"]["ApiKeyMutationMeta"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            419: components["responses"]["CsrfTokenMismatch"];
            422: components["responses"]["UnprocessableEntity"];
            429: components["responses"]["TooManyRequests"];
        };
    };
    getProject: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                project: components["parameters"]["ProjectId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description The project. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Project"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
        };
    };
    deleteProject: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                project: components["parameters"]["ProjectId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            204: components["responses"]["NoContent"];
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            409: components["responses"]["Conflict"];
            419: components["responses"]["CsrfTokenMismatch"];
        };
    };
    updateProject: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                project: components["parameters"]["ProjectId"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["UpdateProjectRequest"];
            };
        };
        responses: {
            /** @description Updated project. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Project"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            409: components["responses"]["Conflict"];
            419: components["responses"]["CsrfTokenMismatch"];
            422: components["responses"]["ValidationFailed"];
        };
    };
    listEnvironments: {
        parameters: {
            query?: {
                /** @description Opaque cursor from `meta.next_cursor` / `meta.prev_cursor`. Bound to sort and filters. */
                cursor?: components["parameters"]["Cursor"];
                /** @description Page size. Values outside 1..100 return 422. */
                limit?: components["parameters"]["Limit"];
                /** @description Case-insensitive substring search on name and slug; for memberships, on user name and email. */
                q?: components["parameters"]["Search"];
                /** @description Sort field; `-` prefix for descending. `id` is always appended as a tie-breaker. */
                sort?: components["parameters"]["NameSort"];
            };
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                project: components["parameters"]["ProjectId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description A page of environments. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Environment"][];
                        meta: components["schemas"]["CursorMeta"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
            422: components["responses"]["ValidationFailed"];
        };
    };
    createEnvironment: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                project: components["parameters"]["ProjectId"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["CreateEnvironmentRequest"];
            };
        };
        responses: {
            /** @description Environment created. */
            201: {
                headers: {
                    Location: components["headers"]["Location"];
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Environment"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            409: components["responses"]["Conflict"];
            419: components["responses"]["CsrfTokenMismatch"];
            422: components["responses"]["ValidationFailed"];
        };
    };
    getRequestLog: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                request_log: components["parameters"]["RequestLogId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description The request log. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["RequestLog"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
        };
    };
    getRoute: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                route: components["parameters"]["RouteId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description The route. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Route"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
        };
    };
    deleteRoute: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                route: components["parameters"]["RouteId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            204: components["responses"]["NoContent"];
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            419: components["responses"]["CsrfTokenMismatch"];
        };
    };
    updateRoute: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                route: components["parameters"]["RouteId"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["UpdateRouteRequest"];
            };
        };
        responses: {
            /** @description Updated route. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Route"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            409: components["responses"]["RouteConflict"];
            419: components["responses"]["CsrfTokenMismatch"];
            422: components["responses"]["UnprocessableEntity"];
        };
    };
    getService: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                service: components["parameters"]["ServiceId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description The service. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Service"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            404: components["responses"]["NotFound"];
        };
    };
    deleteService: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                service: components["parameters"]["ServiceId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            204: components["responses"]["NoContent"];
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            409: components["responses"]["Conflict"];
            419: components["responses"]["CsrfTokenMismatch"];
        };
    };
    updateService: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                service: components["parameters"]["ServiceId"];
            };
            cookie?: never;
        };
        requestBody: {
            content: {
                "application/json": components["schemas"]["UpdateServiceRequest"];
            };
        };
        responses: {
            /** @description Updated service. */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["Service"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            409: components["responses"]["Conflict"];
            419: components["responses"]["CsrfTokenMismatch"];
            422: components["responses"]["UnprocessableEntity"];
        };
    };
    revokeWebhookSecret: {
        parameters: {
            query?: never;
            header?: {
                /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
                "X-Request-Id"?: components["parameters"]["XRequestId"];
            };
            path: {
                secret: components["parameters"]["WebhookSecretId"];
            };
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description The revoked secret (metadata only). */
            200: {
                headers: {
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content: {
                    "application/json": {
                        data: components["schemas"]["WebhookSecret"];
                        meta: components["schemas"]["ApiKeyMutationMeta"];
                    };
                };
            };
            401: components["responses"]["Unauthenticated"];
            403: components["responses"]["Forbidden"];
            404: components["responses"]["NotFound"];
            419: components["responses"]["CsrfTokenMismatch"];
            429: components["responses"]["TooManyRequests"];
        };
    };
    getCsrfCookie: {
        parameters: {
            query?: never;
            header?: never;
            path?: never;
            cookie?: never;
        };
        requestBody?: never;
        responses: {
            /** @description CSRF cookie set. */
            204: {
                headers: {
                    /** @description `XSRF-TOKEN` and the session cookie. */
                    "Set-Cookie"?: string;
                    "X-Request-Id": components["headers"]["X-Request-Id"];
                    [name: string]: unknown;
                };
                content?: never;
            };
            429: components["responses"]["TooManyRequests"];
        };
    };
}
