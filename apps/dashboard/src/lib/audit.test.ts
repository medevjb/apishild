import { describe, expect, it } from "vitest";

import { DEFAULT_AUDIT_FILTERS, actorLabel, buildAuditQuery, diffSnapshots, flatten, validateAuditFilters } from "./audit";

const NOW = Date.parse("2026-12-06T10:00:00.400Z");
const UUID = "0193a6b2-0000-7000-8000-0000000a0001";

describe("buildAuditQuery", () => {
  it("has no time window by default (newest first)", () => {
    expect(buildAuditQuery(DEFAULT_AUDIT_FILTERS, { limit: 50, now: NOW })).toEqual({ limit: 50 });
  });

  it("maps actor, actions, resource and environment filters", () => {
    expect(
      buildAuditQuery(
        {
          range: "7d",
          actor: UUID,
          action: " route.created , route.deleted ",
          resourceType: "route",
          resourceId: UUID.toUpperCase(),
          environmentId: UUID,
        },
        { limit: 50, cursor: "c1", now: NOW },
      ),
    ).toEqual({
      limit: 50,
      cursor: "c1",
      from: "2026-11-29T10:00:00.000Z",
      to: "2026-12-06T10:00:00.000Z",
      actor_user_id: UUID,
      action: "route.created,route.deleted",
      resource_type: "route",
      resource_id: UUID,
      environment_id: UUID,
    });
    expect(buildAuditQuery({ ...DEFAULT_AUDIT_FILTERS, actor: "system" }, { limit: 50, now: NOW })).toEqual({
      limit: 50,
      actor_type: "system",
    });
  });

  it("reports and drops malformed values", () => {
    const filters = { ...DEFAULT_AUDIT_FILTERS, action: "Route.Created", resourceType: "Route!", resourceId: "x" };
    expect(Object.keys(validateAuditFilters(filters)).sort()).toEqual(["action", "resourceId", "resourceType"]);
    expect(buildAuditQuery(filters, { limit: 50, now: NOW })).toEqual({ limit: 50 });
    const eleven = Array.from({ length: 11 }, (_, i) => `a.b${"c".repeat(i)}`).join(",");
    expect(validateAuditFilters({ ...DEFAULT_AUDIT_FILTERS, action: eleven }).action).toBeDefined();
  });

  it("labels actors", () => {
    expect(actorLabel({ type: "system", user: null })).toBe("System");
    expect(actorLabel({ type: "user", user: { id: "u", name: "Ada", email: "a@x.io" } })).toBe("Ada");
  });
});

describe("diffSnapshots", () => {
  it("flattens nested objects and keeps scalar arrays whole", () => {
    expect([...flatten({ a: { b: 1 }, list: ["x", "y"], objs: [{ k: 1 }] }).entries()]).toEqual([
      ["a.b", 1],
      ["list", ["x", "y"]],
      ["objs.0.k", 1],
    ]);
  });

  it("classifies added, removed, changed and unchanged fields", () => {
    const diff = diffSnapshots({ name: "a", methods: ["GET"], retries: null, priority: 0 }, { name: "b", methods: ["GET"], priority: 0, auth: "none" });
    expect(diff.map((d) => [d.path, d.kind])).toEqual([
      ["auth", "added"],
      ["methods", "unchanged"],
      ["name", "changed"],
      ["priority", "unchanged"],
      ["retries", "removed"],
    ]);
  });

  it("treats a create (no before) as all added and a delete as all removed", () => {
    expect(diffSnapshots(null, { name: "a" })).toEqual([{ path: "name", kind: "added", before: undefined, after: "a" }]);
    expect(diffSnapshots({ name: "a" }, null)[0].kind).toBe("removed");
    expect(diffSnapshots(null, null)).toEqual([]);
  });
});
