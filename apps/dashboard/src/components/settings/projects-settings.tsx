"use client";

import { keepPreviousData, useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { PlusIcon } from "lucide-react";
import { useState } from "react";
import { toast } from "sonner";

import { CursorPager, DataTable, useCursor, type Column } from "@/components/data-table/data-table";
import { ConfirmDialog } from "@/components/feedback/confirm-dialog";
import { PageHeader } from "@/components/feedback/page-header";
import { EmptyState, ErrorState } from "@/components/feedback/states";
import { toastMutationError } from "@/components/feedback/toast-error";
import { useWorkspace } from "@/components/workspace-provider";
import { Button } from "@/components/ui/button";
import { api } from "@/lib/api/endpoints";
import { isApiError } from "@/lib/api/errors";
import type { Project } from "@/lib/api/types";
import { queryKeys } from "@/lib/queries";
import { canManageWorkspace, manageWorkspaceHint } from "@/lib/rbac";
import { toNullableDescription } from "@/lib/validation";

import { ResourceSheet } from "./resource-sheet";
import { EditDeleteActions } from "./row-actions";

const PAGE_SIZE = 25;

export function ProjectsSettings() {
  const { organization, role } = useWorkspace();
  const orgId = organization?.id ?? null;
  const canManage = canManageWorkspace(role);
  const queryClient = useQueryClient();
  const { cursor, setCursor } = useCursor();
  const [creating, setCreating] = useState(false);
  const [editing, setEditing] = useState<Project | null>(null);
  const [deleting, setDeleting] = useState<Project | null>(null);

  const projects = useQuery({
    queryKey: queryKeys.projectsPage(orgId ?? "", cursor),
    queryFn: ({ signal }) => api.listProjects(orgId!, { limit: PAGE_SIZE, cursor: cursor ?? undefined }, signal),
    enabled: Boolean(orgId),
    placeholderData: keepPreviousData,
  });

  const invalidate = () => queryClient.invalidateQueries({ queryKey: queryKeys.projects(orgId ?? "") });

  const remove = useMutation({
    mutationFn: (project: Project) => api.deleteProject(project.id),
    onSuccess: (_data, project) => {
      setDeleting(null);
      toast.success(`Project ${project.name} was deleted.`);
      setCursor(null);
      void invalidate();
    },
    onError: (error, project) => {
      setDeleting(null);
      if (isApiError(error) && error.code === "resource_not_empty") {
        toast.error(`${project.name} still has environments. Delete them first, then delete the project.`, {
          duration: Infinity,
        });
        return;
      }
      toastMutationError(error, `delete ${project.name}`);
      void invalidate();
    },
  });

  const columns: Column<Project>[] = [
    { id: "name", header: "Name", cell: (p) => <span className="font-medium">{p.name}</span> },
    { id: "slug", header: "Slug", cell: (p) => <code className="font-mono text-xs">{p.slug}</code> },
    {
      id: "description",
      header: "Description",
      className: "max-w-80",
      cell: (p) =>
        p.description ? (
          <span className="line-clamp-2 text-text-muted">{p.description}</span>
        ) : (
          <span className="text-text-subtle">No description</span>
        ),
    },
    {
      id: "updated",
      header: "Updated",
      cell: (p) => (
        <time dateTime={p.updated_at} className="text-text-muted">
          {new Date(p.updated_at).toLocaleDateString(undefined, { dateStyle: "medium", timeZone: "UTC" })}
        </time>
      ),
    },
  ];
  if (canManage) {
    columns.push({
      id: "actions",
      header: "Actions",
      align: "right",
      className: "w-20",
      cell: (p) => <EditDeleteActions name={p.name} onEdit={() => setEditing(p)} onDelete={() => setDeleting(p)} />,
    });
  }

  const context = `In ${organization?.name ?? "this organization"}`;

  return (
    <>
      <PageHeader
        title="Projects"
        description="Projects group environments, such as dev and staging, for one API product."
        actions={
          canManage ? (
            <Button type="button" onClick={() => setCreating(true)}>
              <PlusIcon aria-hidden /> Create project
            </Button>
          ) : null
        }
      />
      {!canManage ? <p className="text-sm text-text-muted">{manageWorkspaceHint(role)}</p> : null}

      {projects.isError ? (
        <ErrorState error={projects.error} onRetry={() => void projects.refetch()} role={role} />
      ) : projects.data && projects.data.data.length === 0 && !cursor ? (
        <EmptyState
          title="No projects yet."
          description="Create a project to start adding environments."
          action={
            canManage ? (
              <Button type="button" size="sm" onClick={() => setCreating(true)}>
                <PlusIcon aria-hidden /> Create project
              </Button>
            ) : undefined
          }
        />
      ) : (
        <DataTable
          caption="Projects"
          columns={columns}
          rows={projects.data?.data ?? []}
          rowKey={(p) => p.id}
          loading={projects.isPending}
        />
      )}
      <CursorPager meta={projects.data?.meta} onCursor={setCursor} label="Projects" />

      <ResourceSheet
        open={creating}
        onOpenChange={setCreating}
        mode="create"
        noun="project"
        context={context}
        onSubmit={async (values) => {
          const response = await api.createProject(orgId!, {
            name: values.name,
            slug: values.slug,
            description: toNullableDescription(values.description),
          });
          toast.success(`Project ${response.data.name} was created.`);
          setCreating(false);
          await invalidate();
        }}
      />
      <ResourceSheet
        open={editing !== null}
        onOpenChange={(open) => !open && setEditing(null)}
        mode="edit"
        noun="project"
        context={context}
        initial={editing ?? undefined}
        onSubmit={async (values, version) => {
          const response = await api.updateProject(editing!.id, {
            name: values.name,
            description: toNullableDescription(values.description),
            version: version!,
          });
          toast.success(`Project ${response.data.name} was saved.`);
          setEditing(null);
          await invalidate();
        }}
        onReload={async () => {
          const response = await api.getProject(editing!.id);
          void invalidate();
          return response.data;
        }}
      />
      <ConfirmDialog
        open={deleting !== null}
        onOpenChange={(open) => !open && setDeleting(null)}
        title={`Delete project ${deleting?.name ?? ""}?`}
        description={
          <p>
            The project is removed for everyone in {organization?.name}. A project that still has environments
            cannot be deleted.
          </p>
        }
        typedConfirmation={deleting?.slug}
        confirmLabel="Delete project"
        pendingLabel="Deleting…"
        pending={remove.isPending}
        onConfirm={() => deleting && remove.mutate(deleting)}
      />
    </>
  );
}
