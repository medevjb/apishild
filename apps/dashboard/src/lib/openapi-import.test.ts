import { describe, expect, it } from "vitest";

import { ApiError } from "./api/errors";
import { MAX_DOCUMENT_BYTES, describeImportError, documentBytes, formatDocumentSize } from "./openapi-import";

const err = (status: number, code: string, details: Record<string, unknown> = {}, extra: Partial<ConstructorParameters<typeof ApiError>[0]> = {}) =>
  new ApiError({ status, code, message: `server says ${code}`, details, ...extra });

describe("document size (docs/API.md §15.1)", () => {
  it("counts UTF-8 bytes, matching the server cap", () => {
    expect(MAX_DOCUMENT_BYTES).toBe(1_048_576);
    expect(documentBytes("abc")).toBe(3);
    expect(documentBytes("é")).toBe(2);
    expect(formatDocumentSize(2048)).toBe("2.0 KiB");
    expect(formatDocumentSize(MAX_DOCUMENT_BYTES)).toBe("1.00 MiB");
  });
});

describe("describeImportError maps every §15.1 code", () => {
  const cases: [ApiError, RegExp][] = [
    [err(413, "document_too_large", { max_bytes: 1048576 }), /at most 1\.00 MiB \(1,048,576 bytes\)/],
    [err(413, "payload_too_large"), /exceeds 3 MiB/],
    [err(422, "yaml_alias_not_allowed", { line: 12 }), /alias \(\*name\) \(line 12\)/],
    [err(422, "yaml_tag_not_allowed", { line: 3 }), /custom tag \(!tag\) \(line 3\)/],
    [err(422, "document_too_deep", { max_depth: 64 }), /at most 64 levels/],
    [err(422, "too_many_operations", { limit: "operations", max: 1000 }), /more operations than allowed \(at most 1,000\)/],
    [err(422, "too_many_operations", { limit: "nodes", max: 100000 }), /more nodes \(values\) than allowed/],
    [err(422, "external_ref_not_allowed", { pointers: ["/paths/~1a/get/$ref"] }), /Nothing was fetched or opened/],
    [err(422, "invalid_openapi", { reason: "unsupported_version" }), /Only OpenAPI 3\.0\.x and 3\.1\.x/],
    [err(422, "invalid_openapi", { reason: "parse_error", line: 4, column: 7 }), /could not be parsed as JSON or YAML \(line 4, column 7\)/],
    [err(422, "invalid_openapi", { reason: "missing_paths" }), /no paths object/],
    [err(422, "document_digest_mismatch"), /Preview it again/],
    [err(409, "route_conflict", { conflicts: [] }), /Nothing was created/],
    [err(422, "limit_exceeded", { limit: "routes", max: 200 }), /at most 200 routes/],
    [err(429, "rate_limited", {}, { retryAfter: 12 }), /10 requests per minute\. Try again in 12 s/],
    [err(403, "forbidden"), /Owners, admins and editors/],
  ];
  it.each(cases)("%s", (error, pattern) => {
    const text = describeImportError(error, "preview");
    expect(`${text.title} ${text.description}`).toMatch(pattern);
  });

  it("lists external ref pointers and conflict details", () => {
    expect(describeImportError(err(422, "external_ref_not_allowed", { pointers: ["/a/$ref", 5] }), "preview").items).toEqual(["$ref at /a/$ref"]);
    const conflict = err(409, "route_conflict", {
      conflicts: [{ route_id: "r1", name: "orders", priority: 0, path_match: "prefix", path: "/v1", overlapping_methods: ["GET"] }],
    });
    const text = describeImportError(conflict, "apply");
    expect(text.conflicts).toHaveLength(1);
    expect(text.previewAgain).toBe(true);
  });

  it("asks for a new preview when a selected key is no longer ready", () => {
    const text = describeImportError(
      new ApiError({ status: 422, code: "validation_failed", message: "Invalid.", fields: { "routes.0.key": ["Not ready."] } }),
      "apply",
    );
    expect(text.previewAgain).toBe(true);
    expect(text.items).toEqual(["routes.0.key: Not ready."]);
  });
});
