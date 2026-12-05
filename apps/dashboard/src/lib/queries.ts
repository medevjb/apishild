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
};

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
