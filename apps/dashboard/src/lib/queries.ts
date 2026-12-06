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
};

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
