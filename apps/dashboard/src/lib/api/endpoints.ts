import { apiRequest, refreshCsrfCookie } from "./client";
import type { QueryOf, ResponseBody } from "./types";
import type {
  CreateEnvironmentRequest,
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
};
