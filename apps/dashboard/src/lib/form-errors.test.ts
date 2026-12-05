import { describe, expect, it } from "vitest";

import { ApiError, inUseRouteIds, routeConflicts } from "@/lib/api/errors";

import {
  describeGatewayError,
  destinationReasonText,
  mapFieldErrors,
  resolveRouteField,
  resolveServiceField,
} from "./form-errors";

describe("resolveServiceField", () => {
  it.each([
    ["name", "name"],
    ["connect_timeout_ms", "connect_timeout_ms"],
    ["targets", "targets"],
    ["targets.0.host", "targets.0.host"],
    ["targets.3.port", "targets.3.port"],
    ["targets.2.weight", "targets.2.weight"],
    ["targets.1", "targets.1.host"],
    ["protocol", null],
    ["version", null],
  ])("%s → %s", (path, field) => {
    expect(resolveServiceField(path)).toBe(field);
  });
});

describe("resolveRouteField", () => {
  it("maps methods.N onto methods and keeps known fields", () => {
    expect(resolveRouteField("methods.1")).toBe("methods");
    expect(resolveRouteField("prefix_rewrite")).toBe("prefix_rewrite");
    expect(resolveRouteField("service_id")).toBe("service_id");
    expect(resolveRouteField("unknown")).toBeNull();
  });
});

describe("mapFieldErrors", () => {
  it("maps destination_not_allowed onto the target row with the reason", () => {
    const error = new ApiError({
      status: 422,
      code: "destination_not_allowed",
      message: "One or more upstream targets are not allowed destinations.",
      fields: { "targets.1.host": ["This destination is not allowed."] },
      details: { targets: [{ index: 1, reason: "resolves_to_denied_range" }] },
    });
    const { mapped, unmapped } = mapFieldErrors(error, resolveServiceField);
    expect(unmapped).toEqual([]);
    expect(mapped).toEqual([
      {
        field: "targets.1.host",
        message: `This destination is not allowed. ${destinationReasonText("resolves_to_denied_range")}`,
      },
    ]);
  });

  it("maps destination details without field entries by index", () => {
    const error = new ApiError({
      status: 422,
      code: "destination_not_allowed",
      message: "x",
      details: { targets: [{ index: 0, reason: "port_denied" }] },
    });
    expect(mapFieldErrors(error, resolveServiceField).mapped).toEqual([
      { field: "targets.0.host", message: destinationReasonText("port_denied") },
    ]);
  });

  it("collects unknown paths as unmapped and keeps the first message per field", () => {
    const error = new ApiError({
      status: 422,
      code: "validation_failed",
      message: "invalid",
      fields: { name: ["Taken.", "Second."], protocol: ["Unsupported."], "methods.0": ["Bad."], "methods.1": ["Bad 2."] },
    });
    const service = mapFieldErrors(error, resolveServiceField);
    expect(service.mapped).toContainEqual({ field: "name", message: "Taken." });
    expect(service.unmapped).toContain("Unsupported.");
    const route = mapFieldErrors(error, resolveRouteField);
    expect(route.mapped.filter((m) => m.field === "methods")).toEqual([{ field: "methods", message: "Bad." }]);
  });

  it("falls back to a generic reason text", () => {
    expect(destinationReasonText("something_new")).toBe("This destination is not allowed.");
  });
});

describe("Phase 2 error details", () => {
  it("reads route_conflict conflicts", () => {
    const error = new ApiError({
      status: 409,
      code: "route_conflict",
      message: "conflict",
      details: {
        conflicts: [
          { route_id: "r1", name: "users", priority: 10, path_match: "prefix", path: "/api/users", overlapping_methods: ["GET"] },
          { bogus: true },
        ],
      },
    });
    expect(routeConflicts(error)).toHaveLength(1);
    expect(routeConflicts(error)[0].route_id).toBe("r1");
  });

  it("reads resource_in_use route ids", () => {
    const error = new ApiError({ status: 409, code: "resource_in_use", message: "x", details: { route_ids: ["a", 3, "b"] } });
    expect(inUseRouteIds(error)).toEqual(["a", "b"]);
  });

  it("describes limit_exceeded with the limit", () => {
    const error = new ApiError({
      status: 422,
      code: "limit_exceeded",
      message: "Limit",
      details: { limit: "routes", max: 200 },
    });
    expect(describeGatewayError(error)).toBe("Limit reached: at most 200 routes per environment.");
  });
});
