import { readdirSync, readFileSync, statSync } from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { describe, expect, it } from "vitest";

import { NAV_GROUPS, buildBreadcrumbs } from "@/navigation/nav-items";

const SRC = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..");

function sourceFiles(dir: string): string[] {
  return readdirSync(dir).flatMap((name) => {
    const full = path.join(dir, name);
    if (statSync(full).isDirectory()) return sourceFiles(full);
    return /\.(tsx?|css)$/.test(name) && !name.endsWith(".d.ts") && !full.includes(`${path.sep}test${path.sep}`) ? [full] : [];
  });
}

describe("DOC-01: GraphQL passthrough is never described as GraphQL security", () => {
  it("no UI copy claims GraphQL or webhook security", () => {
    const offenders = sourceFiles(SRC).filter((file) =>
      /graphql\s+(security|protection|firewall)|secure\s+graphql|webhook\s+(verification|signature)/i.test(readFileSync(file, "utf8")),
    );
    expect(offenders).toEqual([]);
  });
});

describe("Phase 4 navigation", () => {
  it("links the request inspector, analytics and audit pages", () => {
    const items = new Map(NAV_GROUPS.flatMap((g) => g.items).map((i) => [i.id, i]));
    expect(items.get("requests")?.url).toBe("/requests");
    expect(items.get("analytics")?.url).toBe("/analytics");
    expect(items.get("audit")?.url).toBe("/audit");
    expect(NAV_GROUPS.flatMap((g) => g.items).filter((i) => !i.url)).toEqual([]);
  });

  it("builds breadcrumbs for the new pages", () => {
    expect(buildBreadcrumbs("/routes/import", { organization: "Acme", project: "Shop" }).map((c) => c.label)).toEqual([
      "Acme",
      "Shop",
      "Routes",
      "Import OpenAPI",
    ]);
    expect(buildBreadcrumbs("/requests", { organization: "Acme", project: "Shop" }).at(-1)?.label).toBe("Request inspector");
    // The audit log is organization-scoped: no project crumb.
    expect(buildBreadcrumbs("/audit", { organization: "Acme", project: "Shop" }).map((c) => c.label)).toEqual(["Acme", "Audit"]);
  });
});
