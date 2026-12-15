"use client";

import { useQuery } from "@tanstack/react-query";

import { api } from "@/lib/api/endpoints";

/** Page size for switcher lists. The API caps `limit` at 100 (docs/API.md §7). */
export const SWITCHER_PAGE_SIZE = 100;

export const queryKeys = {
  me: ["me"] as const,
  organization: (id: string) => ["organizations", id] as const,
  memberships: (orgId: string) => ["organizations", orgId, "memberships"] as const,
  membershipsPage: (orgId: string, cursor: string | null) =>
    ["organizations", orgId, "memberships", "page", cursor] as const,
  ownerCount: (orgId: string) => ["organizations", orgId, "memberships", "owners"] as const,
  projects: (orgId: string) => ["organizations", orgId, "projects"] as const,
  projectsSwitcher: (orgId: string) => ["organizations", orgId, "projects", "switcher"] as const,
  projectsPage: (orgId: string, cursor: string | null) =>
    ["organizations", orgId, "projects", "page", cursor] as const,
  environments: (projectId: string) => ["projects", projectId, "environments"] as const,
  environmentsSwitcher: (projectId: string) => ["projects", projectId, "environments", "switcher"] as const,
  environmentsPage: (projectId: string, cursor: string | null) =>
    ["projects", projectId, "environments", "page", cursor] as const,
  // Phase 2 (all scoped by environment so switching environments never shows stale data)
  services: (envId: string) => ["environments", envId, "services"] as const,
  servicesPage: (envId: string, q: string, cursor: string | null) =>
    ["environments", envId, "services", "page", q, cursor] as const,
  servicesAll: (envId: string) => ["environments", envId, "services", "all"] as const,
  service: (id: string) => ["services", id] as const,
  routes: (envId: string) => ["environments", envId, "routes"] as const,
  routesPage: (envId: string, q: string, serviceId: string, cursor: string | null) =>
    ["environments", envId, "routes", "page", q, serviceId, cursor] as const,
  route: (id: string) => ["routes", id] as const,
  configurations: (envId: string) => ["environments", envId, "configurations"] as const,
  configurationsPage: (envId: string, cursor: string | null) =>
    ["environments", envId, "configurations", "page", cursor] as const,
  configurationsAll: (envId: string) => ["environments", envId, "configurations", "all"] as const,
  configuration: (id: string) => ["configurations", id] as const,
  configurationDiff: (id: string, against: string | null) => ["configurations", id, "diff", against] as const,
  validation: (envId: string) => ["environments", envId, "validation"] as const,
  deployments: (envId: string) => ["environments", envId, "deployments"] as const,
  latestDeployment: (envId: string) => ["environments", envId, "deployments", "latest"] as const,
  gatewayNodes: (envId: string) => ["environments", envId, "gateway-nodes"] as const,
  routesAll: (envId: string) => ["environments", envId, "routes", "all"] as const,
  // Phase 3. API keys are cached as metadata only (`ApiKey`); a secret is never put in the cache.
  consumers: (envId: string) => ["environments", envId, "consumers"] as const,
  consumersPage: (envId: string, q: string, cursor: string | null) =>
    ["environments", envId, "consumers", "page", q, cursor] as const,
  consumer: (id: string) => ["consumers", id] as const,
  apiKeys: (consumerId: string) => ["consumers", consumerId, "keys"] as const,
  apiKeysPage: (consumerId: string, cursor: string | null) => ["consumers", consumerId, "keys", "page", cursor] as const,
  policies: (envId: string) => ["environments", envId, "policies"] as const,
  policiesPage: (envId: string, q: string, type: string, cursor: string | null) =>
    ["environments", envId, "policies", "page", q, type, cursor] as const,
  policiesAll: (envId: string) => ["environments", envId, "policies", "all"] as const,
  policy: (id: string) => ["policies", id] as const,
  // Phase 6. Signing secrets are cached as metadata only (`WebhookSecret`); a value never is.
  webhookSecrets: (policyId: string) => ["policies", policyId, "webhook-secrets"] as const,
  webhookSecretsPage: (policyId: string, status: string, cursor: string | null) =>
    ["policies", policyId, "webhook-secrets", "page", status, cursor] as const,
  jwtIssuers: (envId: string) => ["environments", envId, "jwt-issuers"] as const,
  jwtIssuersPage: (envId: string, q: string, cursor: string | null) =>
    ["environments", envId, "jwt-issuers", "page", q, cursor] as const,
  jwtIssuersAll: (envId: string) => ["environments", envId, "jwt-issuers", "all"] as const,
  jwtIssuer: (id: string) => ["jwt-issuers", id] as const,
  consumersAll: (envId: string) => ["environments", envId, "consumers", "all"] as const,
  // Phase 4. Keys carry the resolved query, so a filter change never shows another filter's rows.
  requestLogs: (envId: string) => ["environments", envId, "request-logs"] as const,
  requestLogsPage: (envId: string, query: object) => ["environments", envId, "request-logs", "page", query] as const,
  requestLog: (id: string) => ["request-logs", id] as const,
  metrics: (envId: string, query: object) => ["environments", envId, "metrics", query] as const,
  auditLogs: (orgId: string) => ["organizations", orgId, "audit-logs"] as const,
  auditLogsPage: (orgId: string, query: object) => ["organizations", orgId, "audit-logs", "page", query] as const,
  auditLog: (id: string) => ["audit-logs", id] as const,
};

/** Follows `next_cursor` up to `maxPages` pages of 100 (the API caps `limit` at 100). */
async function collectPages<T>(
  fetchPage: (cursor: string | undefined) => Promise<{ data: T[]; meta: { next_cursor: string | null } }>,
  maxPages: number,
): Promise<{ data: T[]; complete: boolean }> {
  const data: T[] = [];
  let cursor: string | undefined;
  for (let page = 0; page < maxPages; page += 1) {
    const result = await fetchPage(cursor);
    data.push(...result.data);
    if (!result.meta.next_cursor) return { data, complete: true };
    cursor = result.meta.next_cursor;
  }
  return { data, complete: false };
}

/**
 * Every route of the environment (at most 200 by DOMAIN_MODEL limits, so two pages), for "used
 * by" lists. `complete` is false only if the environment somehow has more than 500 routes.
 */
export function useAllRoutes(envId: string | null) {
  return useQuery({
    queryKey: queryKeys.routesAll(envId ?? ""),
    queryFn: ({ signal }) => collectPages((cursor) => api.listRoutes(envId!, { limit: 100, cursor }, signal), 5),
    enabled: Boolean(envId),
  });
}

/** Every policy of the environment (at most 100), for route editor selects and badges. */
export function useAllPolicies(envId: string | null) {
  return useQuery({
    queryKey: queryKeys.policiesAll(envId ?? ""),
    queryFn: ({ signal }) => collectPages((cursor) => api.listPolicies(envId!, { limit: 100, cursor }, signal), 2),
    enabled: Boolean(envId),
  });
}

/** Every JWT issuer of the environment (at most 20). */
export function useAllJwtIssuers(envId: string | null) {
  return useQuery({
    queryKey: queryKeys.jwtIssuersAll(envId ?? ""),
    queryFn: ({ signal }) => collectPages((cursor) => api.listJwtIssuers(envId!, { limit: 100, cursor }, signal), 1),
    enabled: Boolean(envId),
  });
}

/** Up to 100 consumers of the environment (for filter selects and name lookups). */
export function useAllConsumers(envId: string | null) {
  return useQuery({
    queryKey: queryKeys.consumersAll(envId ?? ""),
    queryFn: ({ signal }) => collectPages((cursor) => api.listConsumers(envId!, { limit: 100, cursor }, signal), 1),
    enabled: Boolean(envId),
  });
}

/** The gateway nodes page refreshes every 15 s (heartbeat interval, GATEWAY_CONTRACT §11). */
export const GATEWAY_NODES_REFRESH_MS = 15_000;

export function useGatewayNodes(envId: string | null, refetchInterval: number = GATEWAY_NODES_REFRESH_MS) {
  return useQuery({
    queryKey: queryKeys.gatewayNodes(envId ?? ""),
    queryFn: ({ signal }) => api.listGatewayNodes(envId!, { limit: 100 }, signal),
    enabled: Boolean(envId),
    refetchInterval,
  });
}

export function useLatestDeployment(envId: string | null, refetchInterval: number | false = false) {
  return useQuery({
    queryKey: queryKeys.latestDeployment(envId ?? ""),
    queryFn: ({ signal }) => api.listDeployments(envId!, { limit: 1 }, signal).then((page) => page.data[0] ?? null),
    enabled: Boolean(envId),
    refetchInterval,
  });
}

/** Up to 100 services of the environment (for selects and name lookups; the API caps at 50). */
export function useAllServices(envId: string | null) {
  return useQuery({
    queryKey: queryKeys.servicesAll(envId ?? ""),
    queryFn: ({ signal }) => api.listServices(envId!, { limit: 100 }, signal),
    enabled: Boolean(envId),
  });
}

export function useMe() {
  return useQuery({
    queryKey: queryKeys.me,
    queryFn: ({ signal }) => api.me(signal).then((response) => response.data),
    staleTime: 60_000,
  });
}

export function useOrganization(orgId: string | null) {
  return useQuery({
    queryKey: queryKeys.organization(orgId ?? ""),
    queryFn: ({ signal }) => api.getOrganization(orgId!, signal).then((response) => response.data),
    enabled: Boolean(orgId),
  });
}

export function useSwitcherProjects(orgId: string | null) {
  return useQuery({
    queryKey: queryKeys.projectsSwitcher(orgId ?? ""),
    queryFn: ({ signal }) => api.listProjects(orgId!, { limit: SWITCHER_PAGE_SIZE }, signal),
    enabled: Boolean(orgId),
  });
}

export function useSwitcherEnvironments(projectId: string | null) {
  return useQuery({
    queryKey: queryKeys.environmentsSwitcher(projectId ?? ""),
    queryFn: ({ signal }) => api.listEnvironments(projectId!, { limit: SWITCHER_PAGE_SIZE }, signal),
    enabled: Boolean(projectId),
  });
}

/** 0, 1 or 2 ("two or more"): enough to know whether a member is the last owner. */
export function useOwnerCount(orgId: string | null) {
  return useQuery({
    queryKey: queryKeys.ownerCount(orgId ?? ""),
    queryFn: ({ signal }) =>
      api.listMemberships(orgId!, { role: "owner", limit: 2 }, signal).then((page) => page.data.length),
    enabled: Boolean(orgId),
  });
}
