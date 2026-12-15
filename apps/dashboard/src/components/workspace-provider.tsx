"use client";

import { createContext, use, useMemo, useSyncExternalStore, type ReactNode } from "react";

import type { Environment, Me, MeMembership, Project, Role } from "@/lib/api/types";
import { useSwitcherEnvironments, useSwitcherProjects } from "@/lib/queries";
import {
  EMPTY_SELECTION,
  getSelection,
  resolveSelected,
  selectEnvironment,
  selectOrganization,
  selectProject,
  subscribeSelection,
} from "@/lib/workspace-selection";

export interface WorkspaceContextValue {
  me: Me;
  membership: MeMembership | null;
  organization: MeMembership["organization"] | null;
  role: Role | null;
  projects: Project[];
  projectsHasMore: boolean;
  projectsStatus: "pending" | "error" | "success" | "idle";
  projectsError: unknown;
  project: Project | null;
  environments: Environment[];
  environmentsHasMore: boolean;
  environmentsStatus: "pending" | "error" | "success" | "idle";
  environmentsError: unknown;
  environment: Environment | null;
  setOrganization: (id: string) => void;
  setProject: (id: string) => void;
  setEnvironment: (id: string) => void;
}

/** Exported for tests, which provide a fixed workspace without the switcher queries. */
export const WorkspaceContext = createContext<WorkspaceContextValue | null>(null);

export function WorkspaceProvider({ me, children }: { me: Me; children: ReactNode }) {
  const selection = useSyncExternalStore(subscribeSelection, getSelection, () => EMPTY_SELECTION);

  const membership = useMemo(
    () =>
      resolveSelected(
        me.memberships.map((m) => ({ ...m, id: m.organization.id, membershipId: m.id })),
        selection.organization,
      ),
    [me.memberships, selection.organization],
  );
  const orgId = membership?.organization.id ?? null;

  const projectsQuery = useSwitcherProjects(orgId);
  const projects = useMemo(() => projectsQuery.data?.data ?? [], [projectsQuery.data]);
  const project = useMemo(() => resolveSelected(projects, selection.project), [projects, selection.project]);

  const environmentsQuery = useSwitcherEnvironments(project?.id ?? null);
  const environments = useMemo(() => environmentsQuery.data?.data ?? [], [environmentsQuery.data]);
  const environment = useMemo(
    () => resolveSelected(environments, selection.environment),
    [environments, selection.environment],
  );

  const value = useMemo<WorkspaceContextValue>(() => {
    const realMembership: MeMembership | null = membership
      ? { id: membership.membershipId, role: membership.role, organization: membership.organization }
      : null;
    return {
      me,
      membership: realMembership,
      organization: realMembership?.organization ?? null,
      role: realMembership?.role ?? null,
      projects,
      projectsHasMore: Boolean(projectsQuery.data?.meta.next_cursor),
      projectsStatus: orgId ? projectsQuery.status : "idle",
      projectsError: projectsQuery.error,
      project,
      environments,
      environmentsHasMore: Boolean(environmentsQuery.data?.meta.next_cursor),
      environmentsStatus: project ? environmentsQuery.status : "idle",
      environmentsError: environmentsQuery.error,
      environment,
      setOrganization: selectOrganization,
      setProject: selectProject,
      setEnvironment: selectEnvironment,
    };
  }, [
    me,
    membership,
    orgId,
    projects,
    projectsQuery.data,
    projectsQuery.status,
    projectsQuery.error,
    project,
    environments,
    environmentsQuery.data,
    environmentsQuery.status,
    environmentsQuery.error,
    environment,
  ]);

  return <WorkspaceContext value={value}>{children}</WorkspaceContext>;
}

export function useWorkspace(): WorkspaceContextValue {
  const context = use(WorkspaceContext);
  if (!context) throw new Error("useWorkspace must be used within WorkspaceProvider");
  return context;
}
