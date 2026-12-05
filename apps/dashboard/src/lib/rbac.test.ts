import { describe, expect, it } from "vitest";

import { assignableRoles, canChangeRole, canManageWorkspace, canRemoveMember, lastOwnerReason } from "./rbac";

describe("canManageWorkspace", () => {
  it("allows owners and admins only", () => {
    expect(canManageWorkspace("owner")).toBe(true);
    expect(canManageWorkspace("admin")).toBe(true);
    expect(canManageWorkspace("editor")).toBe(false);
    expect(canManageWorkspace("viewer")).toBe(false);
    expect(canManageWorkspace(null)).toBe(false);
  });
});

describe("assignableRoles", () => {
  it("lets owners assign every role, including owner", () => {
    expect(assignableRoles("owner", { role: "viewer", isSelf: false })).toEqual(["owner", "admin", "editor", "viewer"]);
    expect(assignableRoles("owner", { role: "owner", isSelf: false })).toHaveLength(4);
  });

  it("lets admins move non-owners among admin/editor/viewer but never grant owner", () => {
    expect(assignableRoles("admin", { role: "editor", isSelf: false })).toEqual(["admin", "editor", "viewer"]);
    expect(assignableRoles("admin", { role: "editor", isSelf: false })).not.toContain("owner");
  });

  it("does not let admins touch owners", () => {
    expect(assignableRoles("admin", { role: "owner", isSelf: false })).toEqual([]);
    expect(canChangeRole("admin", { role: "owner", isSelf: false })).toBe(false);
  });

  it("gives editors and viewers no role controls", () => {
    expect(canChangeRole("editor", { role: "viewer", isSelf: false })).toBe(false);
    expect(canChangeRole("viewer", { role: "viewer", isSelf: true })).toBe(false);
  });
});

describe("canRemoveMember", () => {
  it("follows docs/API.md §11", () => {
    expect(canRemoveMember("owner", { role: "owner", isSelf: false })).toBe(true);
    expect(canRemoveMember("admin", { role: "editor", isSelf: false })).toBe(true);
    expect(canRemoveMember("admin", { role: "owner", isSelf: false })).toBe(false);
    expect(canRemoveMember("editor", { role: "viewer", isSelf: false })).toBe(false);
  });

  it("lets any member leave", () => {
    expect(canRemoveMember("viewer", { role: "viewer", isSelf: true })).toBe(true);
    expect(canRemoveMember("editor", { role: "editor", isSelf: true })).toBe(true);
  });
});

describe("lastOwnerReason", () => {
  it("locks the only owner", () => {
    expect(lastOwnerReason({ role: "owner", isSelf: true }, 1)).toMatch(/at least one owner/);
  });
  it("does not lock when there are other owners, unknown counts or non-owners", () => {
    expect(lastOwnerReason({ role: "owner", isSelf: true }, 2)).toBeNull();
    expect(lastOwnerReason({ role: "owner", isSelf: true }, null)).toBeNull();
    expect(lastOwnerReason({ role: "admin", isSelf: false }, 1)).toBeNull();
  });
});
