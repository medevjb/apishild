import { isApiError, routeConflicts, type RouteConflictDetail } from "@/lib/api/errors";
import type { ImportProblem, ProposedRouteStatus } from "@/lib/api/types";

/** OpenAPI import rules mirrored for UX (docs/API.md §15.1, §15.6). The server enforces them. */

/** Server cap on the document, checked before parsing (413 `document_too_large`). */
export const MAX_DOCUMENT_BYTES = 1_048_576;

export function documentBytes(text: string): number {
  return new TextEncoder().encode(text).length;
}

export function formatDocumentSize(bytes: number): string {
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < MAX_DOCUMENT_BYTES) return `${(bytes / 1024).toFixed(1)} KiB`;
  return `${(bytes / MAX_DOCUMENT_BYTES).toFixed(2)} MiB`;
}

export const PROPOSAL_STATUS_TEXT: Record<ProposedRouteStatus, string> = {
  ready: "Ready",
  conflict: "Conflict",
  invalid: "Invalid",
  unsupported: "Unsupported",
};

export const PROBLEM_CODE_TEXT: Record<ImportProblem["code"], string> = {
  path_not_supported: "Path cannot be expressed as a route",
  template_in_first_segment: "Template in the first path segment",
  method_not_supported: "Method not supported",
  unresolvable_ref: "Unresolvable $ref",
  path_too_long: "Path longer than 512 characters",
  validation_failed: "Route validation failed",
};

export interface ImportErrorText {
  title: string;
  description: string;
  /** Extra lines (JSON pointers of external refs, field messages). Untrusted: render as text. */
  items?: string[];
  conflicts?: RouteConflictDetail[];
  /** The preview must be repeated before an apply can succeed. */
  previewAgain?: boolean;
}

const num = (value: unknown): number | null => (typeof value === "number" && Number.isFinite(value) ? value : null);
const at = (details: Record<string, unknown>) => {
  const line = num(details.line);
  const column = num(details.column);
  if (line === null) return "";
  return column === null ? ` (line ${line})` : ` (line ${line}, column ${column})`;
};

const OPENAPI_REASON: Record<string, string> = {
  parse_error: "The document could not be parsed as JSON or YAML",
  not_an_object: "The document is not a JSON or YAML object",
  unsupported_version: "Only OpenAPI 3.0.x and 3.1.x documents are supported (Swagger 2.0 is not)",
  missing_paths: "The document has no paths object",
  invalid_utf8: "The document contains invalid UTF-8",
};

/** Plain-language message for every preview/apply error code in docs/API.md §15.1. */
export function describeImportError(error: unknown, action: "preview" | "apply"): ImportErrorText {
  const verb = action === "preview" ? "preview this document" : "create these routes";
  if (!isApiError(error)) return { title: `Could not ${verb}.`, description: "Something went wrong. Try again." };
  const d = error.details;
  switch (error.code) {
    case "document_too_large":
      return {
        title: "The document is too large.",
        description: `OpenAPI documents may be at most ${formatDocumentSize(num(d.max_bytes) ?? MAX_DOCUMENT_BYTES)} (${(num(d.max_bytes) ?? MAX_DOCUMENT_BYTES).toLocaleString("en")} bytes). Remove unused parts or split it.`,
      };
    case "payload_too_large":
      return {
        title: "The request is too large.",
        description: "The encoded request exceeds 3 MiB. Use a smaller document.",
      };
    case "yaml_alias_not_allowed":
      return {
        title: "YAML aliases are not allowed.",
        description: `The document uses an alias (*name)${at(d)}. Write the referenced content out in full, or use a local $ref.`,
      };
    case "yaml_tag_not_allowed":
      return {
        title: "Custom YAML tags are not allowed.",
        description: `The document uses a custom tag (!tag)${at(d)}. Remove it.`,
      };
    case "document_too_deep":
      return {
        title: "The document is nested too deeply.",
        description: `Nesting may be at most ${num(d.max_depth) ?? 64} levels.`,
      };
    case "too_many_operations": {
      const limit = typeof d.limit === "string" ? d.limit : "items";
      const noun = limit === "nodes" ? "nodes (values)" : limit;
      return {
        title: "The document is too big to import.",
        description: `It has more ${noun} than allowed${num(d.max) !== null ? ` (at most ${num(d.max)!.toLocaleString("en")})` : ""}.`,
      };
    }
    case "external_ref_not_allowed": {
      const pointers = Array.isArray(d.pointers) ? d.pointers.filter((p): p is string => typeof p === "string") : [];
      return {
        title: "External references are not allowed.",
        description:
          "Every $ref must point inside the document (starting with #/). Nothing was fetched or opened. Inline the referenced content and try again.",
        items: pointers.length ? pointers.map((p) => `$ref at ${p}`) : undefined,
      };
    }
    case "invalid_openapi": {
      const reason = typeof d.reason === "string" ? d.reason : "";
      return {
        title: "This is not a supported OpenAPI document.",
        description: `${OPENAPI_REASON[reason] ?? "The document is not valid OpenAPI 3.0 or 3.1"}${at(d)}.`,
      };
    }
    case "document_digest_mismatch":
      return {
        title: "The document changed since the preview.",
        description: "Preview it again, then select the routes to create.",
        previewAgain: true,
      };
    case "route_conflict":
      return {
        title: "A route collides with one created since the preview.",
        description: "Nothing was created. Preview again to see the current conflicts.",
        conflicts: routeConflicts(error),
        previewAgain: true,
      };
    case "limit_exceeded":
      return {
        title: "Too many routes.",
        description: `An environment may have at most ${num(d.max) ?? 200} routes. Select fewer routes or delete unused ones. Nothing was created.`,
      };
    case "rate_limited":
      return {
        title: "Too many import requests.",
        description: `Imports are limited to 10 requests per minute.${error.retryAfter ? ` Try again in ${error.retryAfter} s.` : " Wait a moment and try again."}`,
      };
    case "forbidden":
      return { title: "You don't have permission to import routes.", description: "Owners, admins and editors can import." };
    case "validation_failed": {
      const items = Object.entries(error.fields).flatMap(([field, messages]) => messages.map((m) => `${field}: ${m}`));
      const stale = Object.keys(error.fields).some((field) => /^routes\.\d+\.key$/.test(field));
      return {
        title: `Could not ${verb}.`,
        description: stale ? "Some selected routes are no longer ready. Preview again." : error.message,
        items: items.length ? items : undefined,
        previewAgain: stale,
      };
    }
    case "network_error":
      return { title: `Could not ${verb}.`, description: error.message };
    default:
      return { title: `Could not ${verb}.`, description: error.message };
  }
}
