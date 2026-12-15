import { apiRequest, apiRequestWithResponse, refreshCsrfCookie } from "./client";
import { parseRetryAfter } from "./errors";
import type { QueryOf, ResponseBody } from "./types";
import type {
  OpenApiImportApplyRequest,
  OpenApiImportPreviewRequest,
  CreateApiKeyRequest,
  CreateConsumerRequest,
  CreateJwtIssuerRequest,
  CreatePolicyRequest,
  CreateWebhookSecretRequest,
  RotateApiKeyRequest,
  UpdateConsumerRequest,
  UpdateJwtIssuerRequest,
  UpdatePolicyRequest,
  CreateEnvironmentRequest,
  CreateRouteRequest,
  CreateServiceRequest,
  Deployment,
  PublishConfigurationRequest,
  RollbackConfigurationRequest,
  UpdateRouteRequest,
  UpdateServiceRequest,
  CreateProjectRequest,
  LoginRequest,
  UpdateEnvironmentRequest,
  UpdateMembershipRequest,
  UpdateProjectRequest,
} from "./types";

/**
 * Typed wrappers for every Phase 1 operation in docs/openapi.yaml. Response types come from the
 * generated schema, so a contract change that breaks the dashboard fails `npm run typecheck`.
 */

const enc = encodeURIComponent;

/** A 202 publish/rollback response: the deployment plus where and when to poll (docs/API.md §10). */
export interface AcceptedDeployment {
  deployment: Deployment;
  location: string | null;
  retryAfterSeconds: number | null;
}

/** One poll of a deployment; `retryAfterSeconds` is set while the state is non-terminal. */
export interface DeploymentPoll {
  deployment: Deployment;
  retryAfterSeconds: number | null;
}

export const api = {
  csrfCookie: (signal?: AbortSignal) => refreshCsrfCookie(signal),

  login: (body: LoginRequest) =>
    apiRequest<ResponseBody<"login", 200>>("/api/v1/auth/login", {
      method: "POST",
      body,
      skipUnauthorizedHandler: true,
    }),

  logout: () =>
    apiRequest<void>("/api/v1/auth/logout", { method: "POST", skipUnauthorizedHandler: true }),

  me: (signal?: AbortSignal) => apiRequest<ResponseBody<"getMe", 200>>("/api/v1/me", { signal }),

  listOrganizations: (query?: QueryOf<"listOrganizations">, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"listOrganizations", 200>>("/api/v1/organizations", { query, signal }),

  getOrganization: (organizationId: string, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"getOrganization", 200>>(`/api/v1/organizations/${enc(organizationId)}`, {
      signal,
    }),

  listMemberships: (organizationId: string, query?: QueryOf<"listMemberships">, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"listMemberships", 200>>(
      `/api/v1/organizations/${enc(organizationId)}/memberships`,
      { query, signal },
    ),

  updateMembershipRole: (membershipId: string, body: UpdateMembershipRequest) =>
    apiRequest<ResponseBody<"updateMembershipRole", 200>>(`/api/v1/memberships/${enc(membershipId)}`, {
      method: "PATCH",
      body,
    }),

  removeMembership: (membershipId: string) =>
    apiRequest<void>(`/api/v1/memberships/${enc(membershipId)}`, { method: "DELETE" }),

  listProjects: (organizationId: string, query?: QueryOf<"listProjects">, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"listProjects", 200>>(`/api/v1/organizations/${enc(organizationId)}/projects`, {
      query,
      signal,
    }),

  createProject: (organizationId: string, body: CreateProjectRequest) =>
    apiRequest<ResponseBody<"createProject", 201>>(`/api/v1/organizations/${enc(organizationId)}/projects`, {
      method: "POST",
      body,
    }),

  getProject: (projectId: string, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"getProject", 200>>(`/api/v1/projects/${enc(projectId)}`, { signal }),

  updateProject: (projectId: string, body: UpdateProjectRequest) =>
    apiRequest<ResponseBody<"updateProject", 200>>(`/api/v1/projects/${enc(projectId)}`, {
      method: "PATCH",
      body,
    }),

  deleteProject: (projectId: string) =>
    apiRequest<void>(`/api/v1/projects/${enc(projectId)}`, { method: "DELETE" }),

  listEnvironments: (projectId: string, query?: QueryOf<"listEnvironments">, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"listEnvironments", 200>>(`/api/v1/projects/${enc(projectId)}/environments`, {
      query,
      signal,
    }),

  createEnvironment: (projectId: string, body: CreateEnvironmentRequest) =>
    apiRequest<ResponseBody<"createEnvironment", 201>>(`/api/v1/projects/${enc(projectId)}/environments`, {
      method: "POST",
      body,
    }),

  getEnvironment: (environmentId: string, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"getEnvironment", 200>>(`/api/v1/environments/${enc(environmentId)}`, {
      signal,
    }),

  updateEnvironment: (environmentId: string, body: UpdateEnvironmentRequest) =>
    apiRequest<ResponseBody<"updateEnvironment", 200>>(`/api/v1/environments/${enc(environmentId)}`, {
      method: "PATCH",
      body,
    }),

  deleteEnvironment: (environmentId: string) =>
    apiRequest<void>(`/api/v1/environments/${enc(environmentId)}`, { method: "DELETE" }),

  // ------------------------------------------------------------- Phase 2: services
  listServices: (environmentId: string, query?: QueryOf<"listServices">, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"listServices", 200>>(`/api/v1/environments/${enc(environmentId)}/services`, {
      query,
      signal,
    }),

  createService: (environmentId: string, body: CreateServiceRequest) =>
    apiRequest<ResponseBody<"createService", 201>>(`/api/v1/environments/${enc(environmentId)}/services`, {
      method: "POST",
      body,
    }),

  getService: (serviceId: string, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"getService", 200>>(`/api/v1/services/${enc(serviceId)}`, { signal }),

  updateService: (serviceId: string, body: UpdateServiceRequest) =>
    apiRequest<ResponseBody<"updateService", 200>>(`/api/v1/services/${enc(serviceId)}`, {
      method: "PATCH",
      body,
    }),

  deleteService: (serviceId: string) =>
    apiRequest<void>(`/api/v1/services/${enc(serviceId)}`, { method: "DELETE" }),

  // ------------------------------------------------------------- Phase 2: routes
  listRoutes: (environmentId: string, query?: QueryOf<"listRoutes">, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"listRoutes", 200>>(`/api/v1/environments/${enc(environmentId)}/routes`, {
      query,
      signal,
    }),

  createRoute: (environmentId: string, body: CreateRouteRequest) =>
    apiRequest<ResponseBody<"createRoute", 201>>(`/api/v1/environments/${enc(environmentId)}/routes`, {
      method: "POST",
      body,
    }),

  getRoute: (routeId: string, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"getRoute", 200>>(`/api/v1/routes/${enc(routeId)}`, { signal }),

  updateRoute: (routeId: string, body: UpdateRouteRequest) =>
    apiRequest<ResponseBody<"updateRoute", 200>>(`/api/v1/routes/${enc(routeId)}`, {
      method: "PATCH",
      body,
    }),

  deleteRoute: (routeId: string) => apiRequest<void>(`/api/v1/routes/${enc(routeId)}`, { method: "DELETE" }),

  // ------------------------------------------------------------- Phase 2: configurations
  listConfigurations: (environmentId: string, query?: QueryOf<"listConfigurationVersions">, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"listConfigurationVersions", 200>>(
      `/api/v1/environments/${enc(environmentId)}/configurations`,
      { query, signal },
    ),

  validateConfiguration: (environmentId: string, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"validateConfiguration", 200>>(
      `/api/v1/environments/${enc(environmentId)}/configurations/validate`,
      { method: "POST", body: {}, signal },
    ),

  publishConfiguration: (environmentId: string, body: PublishConfigurationRequest, idempotencyKey: string) =>
    acceptDeployment(`/api/v1/environments/${enc(environmentId)}/configurations/publish`, body, idempotencyKey),

  rollbackConfiguration: (environmentId: string, body: RollbackConfigurationRequest, idempotencyKey: string) =>
    acceptDeployment(`/api/v1/environments/${enc(environmentId)}/configurations/rollback`, body, idempotencyKey),

  getConfiguration: (configurationId: string, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"getConfigurationVersion", 200>>(`/api/v1/configurations/${enc(configurationId)}`, {
      signal,
    }),

  diffConfigurations: (configurationId: string, against: string | null, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"diffConfigurationVersions", 200>>(
      `/api/v1/configurations/${enc(configurationId)}/diff`,
      { query: { against }, signal },
    ),

  // ------------------------------------------------------------- Phase 2: deployments, nodes
  listDeployments: (environmentId: string, query?: QueryOf<"listDeployments">, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"listDeployments", 200>>(`/api/v1/environments/${enc(environmentId)}/deployments`, {
      query,
      signal,
    }),

  /** Polls a deployment by its same-origin path (from `deploymentPath`). */
  pollDeployment: async (path: string, signal?: AbortSignal): Promise<DeploymentPoll> => {
    const response = await apiRequestWithResponse<ResponseBody<"getDeployment", 200>>(path, { signal });
    return {
      deployment: response.body.data,
      retryAfterSeconds: parseRetryAfter(response.headers.get("retry-after")),
    };
  },

  listGatewayNodes: (environmentId: string, query?: QueryOf<"listGatewayNodes">, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"listGatewayNodes", 200>>(`/api/v1/environments/${enc(environmentId)}/gateway-nodes`, {
      query,
      signal,
    }),

  // ------------------------------------------------------------- Phase 3: consumers and API keys
  listConsumers: (environmentId: string, query?: QueryOf<"listConsumers">, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"listConsumers", 200>>(`/api/v1/environments/${enc(environmentId)}/consumers`, {
      query,
      signal,
    }),

  createConsumer: (environmentId: string, body: CreateConsumerRequest) =>
    apiRequest<ResponseBody<"createConsumer", 201>>(`/api/v1/environments/${enc(environmentId)}/consumers`, {
      method: "POST",
      body,
    }),

  getConsumer: (consumerId: string, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"getConsumer", 200>>(`/api/v1/consumers/${enc(consumerId)}`, { signal }),

  updateConsumer: (consumerId: string, body: UpdateConsumerRequest) =>
    apiRequest<ResponseBody<"updateConsumer", 200>>(`/api/v1/consumers/${enc(consumerId)}`, {
      method: "PATCH",
      body,
    }),

  deleteConsumer: (consumerId: string) =>
    apiRequest<void>(`/api/v1/consumers/${enc(consumerId)}`, { method: "DELETE" }),

  listApiKeys: (consumerId: string, query?: QueryOf<"listApiKeys">, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"listApiKeys", 200>>(`/api/v1/consumers/${enc(consumerId)}/keys`, { query, signal }),

  /**
   * The 201 body carries the full key once (`data.secret`). Callers keep it in component state
   * only: never in the query cache, storage or logs (docs/API.md §14).
   */
  createApiKey: (consumerId: string, body: CreateApiKeyRequest) =>
    apiRequest<ResponseBody<"createApiKey", 201>>(`/api/v1/consumers/${enc(consumerId)}/keys`, {
      method: "POST",
      body,
    }),

  getApiKey: (keyId: string, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"getApiKey", 200>>(`/api/v1/keys/${enc(keyId)}`, { signal }),

  /** Like `createApiKey`, the new key's secret is in `data.key.secret` exactly once. */
  rotateApiKey: (keyId: string, body: RotateApiKeyRequest) =>
    apiRequest<ResponseBody<"rotateApiKey", 201>>(`/api/v1/keys/${enc(keyId)}/rotate`, {
      method: "POST",
      body,
    }),

  revokeApiKey: (keyId: string) =>
    apiRequest<ResponseBody<"revokeApiKey", 200>>(`/api/v1/keys/${enc(keyId)}/revoke`, { method: "POST" }),

  // ------------------------------------------------------------- Phase 3: policies
  listPolicies: (environmentId: string, query?: QueryOf<"listPolicies">, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"listPolicies", 200>>(`/api/v1/environments/${enc(environmentId)}/policies`, {
      query,
      signal,
    }),

  createPolicy: (environmentId: string, body: CreatePolicyRequest) =>
    apiRequest<ResponseBody<"createPolicy", 201>>(`/api/v1/environments/${enc(environmentId)}/policies`, {
      method: "POST",
      body,
    }),

  getPolicy: (policyId: string, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"getPolicy", 200>>(`/api/v1/policies/${enc(policyId)}`, { signal }),

  updatePolicy: (policyId: string, body: UpdatePolicyRequest) =>
    apiRequest<ResponseBody<"updatePolicy", 200>>(`/api/v1/policies/${enc(policyId)}`, {
      method: "PATCH",
      body,
    }),

  deletePolicy: (policyId: string) => apiRequest<void>(`/api/v1/policies/${enc(policyId)}`, { method: "DELETE" }),

  // ------------------------------------------------------------- Phase 6: webhook signing secrets
  listWebhookSecrets: (policyId: string, query?: QueryOf<"listWebhookSecrets">, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"listWebhookSecrets", 200>>(`/api/v1/policies/${enc(policyId)}/webhook-secrets`, {
      query,
      signal,
    }),

  /**
   * Adds or rotates a signing secret. A server-generated value is in `data.secret` exactly once;
   * a pasted value is never echoed. Callers keep both in component state only: never in the query
   * cache (so no `useMutation` with the value as a variable), storage, URLs or logs.
   */
  createWebhookSecret: (policyId: string, body: CreateWebhookSecretRequest) =>
    apiRequest<ResponseBody<"createWebhookSecret", 201>>(`/api/v1/policies/${enc(policyId)}/webhook-secrets`, {
      method: "POST",
      body,
    }),

  revokeWebhookSecret: (secretId: string) =>
    apiRequest<ResponseBody<"revokeWebhookSecret", 200>>(`/api/v1/webhook-secrets/${enc(secretId)}/revoke`, {
      method: "POST",
    }),

  // ------------------------------------------------------------- Phase 3: JWT issuers
  listJwtIssuers: (environmentId: string, query?: QueryOf<"listJwtIssuers">, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"listJwtIssuers", 200>>(`/api/v1/environments/${enc(environmentId)}/jwt-issuers`, {
      query,
      signal,
    }),

  createJwtIssuer: (environmentId: string, body: CreateJwtIssuerRequest) =>
    apiRequest<ResponseBody<"createJwtIssuer", 201>>(`/api/v1/environments/${enc(environmentId)}/jwt-issuers`, {
      method: "POST",
      body,
    }),

  getJwtIssuer: (issuerId: string, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"getJwtIssuer", 200>>(`/api/v1/jwt-issuers/${enc(issuerId)}`, { signal }),

  updateJwtIssuer: (issuerId: string, body: UpdateJwtIssuerRequest) =>
    apiRequest<ResponseBody<"updateJwtIssuer", 200>>(`/api/v1/jwt-issuers/${enc(issuerId)}`, {
      method: "PATCH",
      body,
    }),

  deleteJwtIssuer: (issuerId: string) =>
    apiRequest<void>(`/api/v1/jwt-issuers/${enc(issuerId)}`, { method: "DELETE" }),

  refreshJwtIssuerKeys: (issuerId: string) =>
    apiRequest<ResponseBody<"refreshJwtIssuerKeys", 200>>(`/api/v1/jwt-issuers/${enc(issuerId)}/refresh-keys`, {
      method: "POST",
    }),

  // ------------------------------------------------------------- Phase 4: request logs, metrics
  listRequestLogs: (environmentId: string, query?: QueryOf<"listRequestLogs">, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"listRequestLogs", 200>>(`/api/v1/environments/${enc(environmentId)}/request-logs`, {
      query,
      signal,
    }),

  getRequestLog: (requestLogId: string, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"getRequestLog", 200>>(`/api/v1/request-logs/${enc(requestLogId)}`, { signal }),

  getEnvironmentMetrics: (environmentId: string, query?: QueryOf<"getEnvironmentMetrics">, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"getEnvironmentMetrics", 200>>(`/api/v1/environments/${enc(environmentId)}/metrics`, {
      query,
      signal,
    }),

  // ------------------------------------------------------------- Phase 4: audit logs
  listAuditLogs: (organizationId: string, query?: QueryOf<"listAuditLogs">, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"listAuditLogs", 200>>(`/api/v1/organizations/${enc(organizationId)}/audit-logs`, {
      query,
      signal,
    }),

  getAuditLog: (auditLogId: string, signal?: AbortSignal) =>
    apiRequest<ResponseBody<"getAuditLog", 200>>(`/api/v1/audit-logs/${enc(auditLogId)}`, { signal }),

  // ------------------------------------------------------------- Phase 4: OpenAPI import
  previewOpenApiImport: (environmentId: string, body: OpenApiImportPreviewRequest) =>
    apiRequest<ResponseBody<"previewOpenApiImport", 200>>(
      `/api/v1/environments/${enc(environmentId)}/openapi-imports/preview`,
      { method: "POST", body },
    ),

  applyOpenApiImport: (environmentId: string, body: OpenApiImportApplyRequest) =>
    apiRequest<ResponseBody<"applyOpenApiImport", 201>>(
      `/api/v1/environments/${enc(environmentId)}/openapi-imports/apply`,
      { method: "POST", body },
    ),
};

async function acceptDeployment(path: string, body: unknown, idempotencyKey: string): Promise<AcceptedDeployment> {
  const response = await apiRequestWithResponse<ResponseBody<"publishConfiguration", 202>>(path, {
    method: "POST",
    body,
    headers: { "Idempotency-Key": idempotencyKey },
  });
  return {
    deployment: response.body.data,
    location: response.headers.get("location"),
    retryAfterSeconds: parseRetryAfter(response.headers.get("retry-after")),
  };
}

const DEPLOYMENT_PATH = /^\/api\/v1\/deployments\/[A-Za-z0-9-]+$/;

/**
 * Same-origin poll path for a deployment. The `Location` header may be absolute (Laravel's own
 * host); only its path is used, and only if it is a deployment path, so the client never follows
 * an arbitrary URL. Falls back to the deployment id.
 */
export function deploymentPath(location: string | null | undefined, deploymentId: string): string {
  if (location) {
    try {
      const { pathname } = new URL(location, "http://same-origin.invalid");
      if (DEPLOYMENT_PATH.test(pathname)) return pathname;
    } catch {
      // fall through
    }
  }
  return `/api/v1/deployments/${enc(deploymentId)}`;
}
