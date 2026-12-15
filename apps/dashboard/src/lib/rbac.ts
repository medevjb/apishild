import type { Role } from "@/lib/api/types";

/**
 * Role rules from docs/API.md §11, mirrored for UX only: they decide which controls are shown
 * or enabled. The API enforces the same rules server-side and is the only real control.
 */

export const ROLES: readonly Role[] = ["owner", "admin", "editor", "viewer"] as const;

export const ROLE_LABELS: Record<Role, string> = {
  owner: "Owner",
  admin: "Admin",
  editor: "Editor",
  viewer: "Viewer",
};

export function isRole(value: unknown): value is Role {
  return typeof value === "string" && (ROLES as readonly string[]).includes(value);
}

/** Create, update and delete projects and environments: owner or admin. */
export function canManageWorkspace(role: Role | null | undefined): boolean {
  return role === "owner" || role === "admin";
}

export interface MemberTarget {
  role: Role;
  isSelf: boolean;
}

/**
 * Roles the actor may assign to the target. Empty when the actor cannot change the target's
 * role at all. Owners may set any role; admins may move non-owners among admin/editor/viewer.
 */
export function assignableRoles(actor: Role | null | undefined, target: MemberTarget): Role[] {
  if (actor === "owner") return [...ROLES];
  if (actor === "admin" && target.role !== "owner") return ["admin", "editor", "viewer"];
  return [];
}

export function canChangeRole(actor: Role | null | undefined, target: MemberTarget): boolean {
  return assignableRoles(actor, target).length > 0;
}

/** Owners remove anyone, admins remove non-owners, anyone may remove (leave) their own membership. */
export function canRemoveMember(actor: Role | null | undefined, target: MemberTarget): boolean {
  if (target.isSelf) return actor !== null && actor !== undefined;
  if (actor === "owner") return true;
  if (actor === "admin") return target.role !== "owner";
  return false;
}

/**
 * Why the role/remove controls for an owner are locked when they are the last owner.
 * `ownerCount` must come from a complete count (the UI queries `?role=owner`).
 */
export function lastOwnerReason(target: MemberTarget, ownerCount: number | null): string | null {
  if (target.role === "owner" && ownerCount === 1) {
    return "An organization must keep at least one owner.";
  }
  return null;
}

/** Plain-language explanation shown next to disabled controls. */
export function manageWorkspaceHint(role: Role | null | undefined): string {
  return `Only owners and admins can change this${role ? ` (your role: ${ROLE_LABELS[role]})` : ""}.`;
}

/** Phase 2: create/update/delete services and routes, publish and roll back (docs/API.md §11). */
export function canEditGateway(role: Role | null | undefined): boolean {
  return role === "owner" || role === "admin" || role === "editor";
}

export function editGatewayHint(role: Role | null | undefined): string {
  return `Only owners, admins and editors can change gateway configuration${role ? ` (your role: ${ROLE_LABELS[role]})` : ""}.`;
}

/**
 * Phase 3: manage consumers, create/rotate/revoke API keys, policies and JWT issuers
 * (docs/API.md §11, ADR-0016 item 21). Viewers read metadata only.
 */
export function canManageSecurity(role: Role | null | undefined): boolean {
  return canEditGateway(role);
}

export function manageSecurityHint(role: Role | null | undefined, what: string): string {
  return `Only owners, admins and editors can ${what}${role ? ` (your role: ${ROLE_LABELS[role]})` : ""}.`;
}

/**
 * Phase 4: the organization audit log is readable by owners and admins only (docs/API.md §15.7,
 * ADR-0017 item 29): rows include other members' IP addresses and user agents.
 */
export function canReadAudit(role: Role | null | undefined): boolean {
  return role === "owner" || role === "admin";
}

/** Phase 4: OpenAPI import preview and apply (owner, admin, editor; docs/API.md §15.7). */
export function canImportOpenApi(role: Role | null | undefined): boolean {
  return canEditGateway(role);
}
