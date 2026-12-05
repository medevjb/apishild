"use client";

import { keepPreviousData, useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { LogOutIcon, MoreHorizontalIcon, UserMinusIcon } from "lucide-react";
import { useRouter } from "next/navigation";
import { useState } from "react";
import { toast } from "sonner";

import { CursorPager, DataTable, useCursor, type Column } from "@/components/data-table/data-table";
import { ConfirmDialog } from "@/components/feedback/confirm-dialog";
import { PageHeader } from "@/components/feedback/page-header";
import { EmptyState, ErrorState } from "@/components/feedback/states";
import { toastMutationError } from "@/components/feedback/toast-error";
import { useWorkspace } from "@/components/workspace-provider";
import { Button } from "@/components/ui/button";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { api } from "@/lib/api/endpoints";
import { isApiError } from "@/lib/api/errors";
import type { Membership, Role } from "@/lib/api/types";
import { queryKeys, useOwnerCount } from "@/lib/queries";
import { ROLE_LABELS, assignableRoles, canRemoveMember, isRole, lastOwnerReason } from "@/lib/rbac";

const PAGE_SIZE = 25;

export function MembersSettings() {
  const { organization, role, me } = useWorkspace();
  const orgId = organization?.id ?? null;
  const queryClient = useQueryClient();
  const router = useRouter();
  const { cursor, setCursor } = useCursor();
  const [removing, setRemoving] = useState<Membership | null>(null);

  const members = useQuery({
    queryKey: queryKeys.membershipsPage(orgId ?? "", cursor),
    queryFn: ({ signal }) => api.listMemberships(orgId!, { limit: PAGE_SIZE, cursor: cursor ?? undefined }, signal),
    enabled: Boolean(orgId),
    placeholderData: keepPreviousData,
  });
  const ownerCount = useOwnerCount(orgId);

  const refreshMembers = () => queryClient.invalidateQueries({ queryKey: queryKeys.memberships(orgId ?? "") });

  const changeRole = useMutation({
    mutationFn: ({ membership, role: next }: { membership: Membership; role: Role }) =>
      api.updateMembershipRole(membership.id, { role: next, version: membership.version }),
    onSuccess: (response, { membership }) => {
      toast.success(`${membership.user.name} is now ${ROLE_LABELS[response.data.role]}.`);
      if (membership.user.id === me.user.id) {
        void queryClient.invalidateQueries({ queryKey: queryKeys.me });
      }
    },
    onError: (error, { membership }) => {
      if (isApiError(error) && error.code === "stale_version") {
        toast.warning(`${membership.user.name}'s membership changed since you loaded it.`, {
          description: "The list has been reloaded. Review it and try again.",
          duration: Infinity,
        });
        return;
      }
      toastMutationError(error, `change ${membership.user.name}'s role`);
    },
    onSettled: () => refreshMembers(),
  });

  const remove = useMutation({
    mutationFn: (membership: Membership) => api.removeMembership(membership.id),
    onSuccess: async (_data, membership) => {
      setRemoving(null);
      if (membership.user.id === me.user.id) {
        toast.success(`You left ${organization?.name ?? "the organization"}.`);
        await queryClient.invalidateQueries({ queryKey: queryKeys.me });
        router.push("/");
        return;
      }
      toast.success(`${membership.user.name} was removed from ${organization?.name ?? "the organization"}.`);
      setCursor(null);
      void refreshMembers();
    },
    onError: (error, membership) => {
      setRemoving(null);
      toastMutationError(error, membership.user.id === me.user.id ? "leave the organization" : `remove ${membership.user.name}`);
      void refreshMembers();
    },
  });

  const columns: Column<Membership>[] = [
    {
      id: "member",
      header: "Member",
      cell: (m) => (
        <div className="min-w-0 text-left">
          <p className="truncate font-medium">
            {m.user.name}
            {m.user.id === me.user.id ? <span className="ml-1.5 text-xs font-normal text-text-muted">(you)</span> : null}
          </p>
          <p className="truncate text-xs text-text-muted">{m.user.email}</p>
        </div>
      ),
    },
    {
      id: "role",
      header: "Role",
      className: "w-44",
      cell: (m) => {
        const target = { role: m.role, isSelf: m.user.id === me.user.id };
        const options = assignableRoles(role, target);
        const locked = lastOwnerReason(target, ownerCount.data ?? null);
        const pending = changeRole.isPending && changeRole.variables?.membership.id === m.id;
        if (options.length === 0) {
          return <span>{ROLE_LABELS[m.role]}</span>;
        }
        const select = (
          <Select
            value={m.role}
            disabled={pending || Boolean(locked)}
            onValueChange={(value) => {
              if (isRole(value) && value !== m.role) changeRole.mutate({ membership: m, role: value });
            }}
          >
            <SelectTrigger
              size="sm"
              className="w-36"
              aria-label={`Role for ${m.user.name}`}
              aria-describedby={locked ? `locked-${m.id}` : undefined}
            >
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              {options.map((r) => (
                <SelectItem key={r} value={r}>
                  {ROLE_LABELS[r]}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        );
        return (
          <div className="flex flex-col items-end gap-0.5 md:items-start">
            {select}
            {pending ? <span className="text-xs text-text-muted">Saving…</span> : null}
            {locked ? (
              <span id={`locked-${m.id}`} className="text-xs text-text-muted">
                Last owner
              </span>
            ) : null}
          </div>
        );
      },
    },
    {
      id: "joined",
      header: "Member since",
      cell: (m) => (
        <time dateTime={m.created_at} className="text-text-muted">
          {new Date(m.created_at).toLocaleDateString(undefined, { dateStyle: "medium", timeZone: "UTC" })}
        </time>
      ),
    },
    {
      id: "actions",
      header: "Actions",
      align: "right",
      className: "w-20",
      cell: (m) => {
        const target = { role: m.role, isSelf: m.user.id === me.user.id };
        if (!canRemoveMember(role, target)) return <span className="sr-only">No actions available</span>;
        const locked = lastOwnerReason(target, ownerCount.data ?? null);
        const label = target.isSelf ? "Leave organization" : "Remove from organization";
        return (
          <DropdownMenu>
            <DropdownMenuTrigger asChild>
              <Button type="button" variant="ghost" size="icon-sm" aria-label={`Actions for ${m.user.name}`}>
                <MoreHorizontalIcon aria-hidden />
              </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
              {locked ? (
                <>
                  <DropdownMenuItem disabled>
                    {target.isSelf ? <LogOutIcon aria-hidden /> : <UserMinusIcon aria-hidden />}
                    {label}
                  </DropdownMenuItem>
                  <p className="max-w-56 px-2 pb-1 text-xs text-text-muted">{locked}</p>
                </>
              ) : (
                <DropdownMenuItem variant="destructive" onSelect={() => setRemoving(m)}>
                  {target.isSelf ? <LogOutIcon aria-hidden /> : <UserMinusIcon aria-hidden />}
                  {label}
                </DropdownMenuItem>
              )}
            </DropdownMenuContent>
          </DropdownMenu>
        );
      },
    },
  ];

  const self = removing?.user.id === me.user.id;

  return (
    <>
      <PageHeader
        title="Members"
        description={
          <>
            People in {organization?.name ?? "this organization"} and their roles. Owners can grant any role; admins
            manage admins, editors and viewers.
          </>
        }
      />
      {role !== "owner" && role !== "admin" ? (
        <p className="text-sm text-text-muted">
          You can view members. Only owners and admins can change roles or remove members
          {role ? ` (your role: ${ROLE_LABELS[role]})` : ""}.
        </p>
      ) : null}
      <p className="text-xs text-text-muted">Invitations are not part of Phase 1; members come from the seeders.</p>

      {members.isError ? (
        <ErrorState error={members.error} onRetry={() => void members.refetch()} role={role} what="This organization" />
      ) : members.data && members.data.data.length === 0 ? (
        <EmptyState title="No members found." />
      ) : (
        <DataTable
          caption="Organization members"
          columns={columns}
          rows={members.data?.data ?? []}
          rowKey={(m) => m.id}
          loading={members.isPending}
        />
      )}
      <CursorPager meta={members.data?.meta} onCursor={setCursor} label="Members" />

      <ConfirmDialog
        open={removing !== null}
        onOpenChange={(open) => !open && setRemoving(null)}
        title={self ? `Leave ${organization?.name ?? "organization"}?` : `Remove ${removing?.user.name ?? "member"}?`}
        description={
          self ? (
            <p>You will lose access to every project and environment in this organization immediately.</p>
          ) : (
            <p>
              {removing?.user.name} ({removing?.user.email}) will lose access to {organization?.name} immediately. Their
              account is not deleted.
            </p>
          )
        }
        confirmLabel={self ? "Leave organization" : "Remove member"}
        pendingLabel={self ? "Leaving…" : "Removing…"}
        pending={remove.isPending}
        onConfirm={() => removing && remove.mutate(removing)}
      />
    </>
  );
}
