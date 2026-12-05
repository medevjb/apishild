/**
 * GENERATED FILE - do not edit by hand.
 * Source: docs/openapi.yaml. Regenerate with `npm run api:types`;
 * CI runs `npm run api:check` to make sure this file matches the contract.
 */

export interface paths {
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
         * @description Owner or admin. Soft delete. (From Phase 2, deleting an environment with applied
         *     gateway configuration will return 409 until it is unpublished.) Audited as
         *     `environment.deleted`.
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
        CreateEnvironmentRequest: {
            description?: string | null;
            name: string;
            slug: components["schemas"]["Slug"];
        };
        CreateProjectRequest: {
            description?: string | null;
            name: string;
            slug: components["schemas"]["Slug"];
        };
        CursorMeta: {
            limit: number;
            next_cursor: string | null;
            prev_cursor: string | null;
        };
        Environment: {
            created_at: components["schemas"]["Timestamp"];
            description: string | null;
            id: components["schemas"]["Uuid"];
            name: string;
            organization_id: components["schemas"]["Uuid"];
            project_id: components["schemas"]["Uuid"];
            slug: components["schemas"]["Slug"];
            updated_at: components["schemas"]["Timestamp"];
            version: components["schemas"]["Version"];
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
        /** @enum {string} */
        Role: "owner" | "admin" | "editor" | "viewer";
        /** @description Lower-case DNS label, 1-40 chars. Immutable after creation. */
        Slug: string;
        /**
         * Format: date-time
         * @description RFC 3339 UTC timestamp with `Z`.
         * @example 2026-12-05T14:03:07.123Z
         */
        Timestamp: string;
        UpdateEnvironmentRequest: {
            description?: string | null;
            name?: string;
            version: components["schemas"]["Version"];
        };
        UpdateMembershipRequest: {
            role: components["schemas"]["Role"];
            version: components["schemas"]["Version"];
        };
        UpdateProjectRequest: {
            description?: string | null;
            name?: string;
            version: components["schemas"]["Version"];
        };
        User: {
            created_at: components["schemas"]["Timestamp"];
            /** Format: email */
            email: string;
            id: components["schemas"]["Uuid"];
            name: string;
            updated_at: components["schemas"]["Timestamp"];
        };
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
    };
    responses: {
        /**
         * @description Conflicts with current state. `code` is one of `stale_version` (details.current_version),
         *     `last_owner`, `resource_not_empty`, `conflict` (e.g. unique slug lost a race).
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
        /** @description Opaque cursor from `meta.next_cursor` / `meta.prev_cursor`. Bound to sort and filters. */
        Cursor: string;
        EnvironmentId: components["schemas"]["Uuid"];
        /** @description Page size. Values outside 1..100 return 422. */
        Limit: number;
        MembershipId: components["schemas"]["Uuid"];
        /** @description Sort field; `-` prefix for descending. `id` is always appended as a tie-breaker. */
        NameSort: "name" | "-name" | "created_at" | "-created_at";
        OrganizationId: components["schemas"]["Uuid"];
        ProjectId: components["schemas"]["Uuid"];
        /** @description Case-insensitive substring search on name and slug; for memberships, on user name and email. */
        Search: string;
        /** @description Optional client correlation ID. Ignored and replaced if it does not match the pattern. */
        XRequestId: string;
    };
    requestBodies: never;
    headers: {
        /** @description URL of the created resource. */
        Location: string;
        /** @description Seconds until the request may be retried. */
        "Retry-After": number;
        /** @description Request correlation ID (echoed if valid, otherwise generated UUIDv7). */
        "X-Request-Id": string;
    };
    pathItems: never;
}
export type $defs = Record<string, never>;
export interface operations {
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
