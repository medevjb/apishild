import { MinusIcon, PencilIcon, PlusIcon } from "lucide-react";
import type { ReactNode } from "react";

import { MethodList } from "@/components/gateway/method-badge";
import type {
  ConfigurationDiff,
  JwtIssuerSnapshot,
  PolicySnapshot,
  ResourceChange,
  RouteSnapshot,
  ServiceSnapshot,
} from "@/lib/api/types";
import { POLICY_TYPE_LABELS } from "@/lib/security";
import { versionLabel } from "@/lib/format";

function formatValue(value: unknown): string {
  if (value === null || value === undefined) return "none";
  if (typeof value === "string") return value;
  return JSON.stringify(value, null, 1).replace(/\n\s*/g, " ");
}

/** Resource groups of a diff. `policies`/`jwt_issuers` are absent in pre-Phase 3 responses. */
function groups(diff: ConfigurationDiff) {
  const empty = { added: [], removed: [], changed: [] };
  return [diff.services, diff.routes, diff.policies ?? empty, diff.jwt_issuers ?? empty];
}

export function diffCounts(diff: ConfigurationDiff) {
  return {
    added: groups(diff).reduce((n, g) => n + g.added.length, 0),
    removed: groups(diff).reduce((n, g) => n + g.removed.length, 0),
    changed: groups(diff).reduce((n, g) => n + g.changed.length, 0),
  };
}

export function diffSummary(diff: ConfigurationDiff): string {
  if (!diff.has_changes) return "No changes";
  const { added, removed, changed } = diffCounts(diff);
  return [`${added} added`, `${changed} changed`, `${removed} removed`].join(", ");
}

/** Structured diff grouped by resource type (LAYOUT Configurations, DESIGN_SYSTEM `DiffView`). */
export function DiffView({ diff, headingLevel = 3 }: { diff: ConfigurationDiff; headingLevel?: 2 | 3 }) {
  const H = headingLevel === 2 ? "h2" : "h3";
  const fromLabel = diff.from.number ? versionLabel(diff.from.number) : diff.from.configuration_version_id ? "version" : "empty configuration";
  const toLabel = diff.to.number ? versionLabel(diff.to.number) : "draft";
  return (
    <div className="space-y-4">
      <p className="text-sm text-text-muted">
        Changes from <strong className="text-foreground">{fromLabel}</strong> to <strong className="text-foreground">{toLabel}</strong>:{" "}
        {diffSummary(diff)}.
        {diff.has_changes && !diff.digest_changed ? " Only names or descriptions changed; the gateway configuration is identical." : null}
      </p>
      {diff.has_changes ? (
        <>
          <DiffGroup
            title="Services"
            H={H}
            added={diff.services.added.map((s) => ({ id: s.id, node: <ServiceLine service={s} /> }))}
            removed={diff.services.removed.map((s) => ({ id: s.id, node: <ServiceLine service={s} /> }))}
            changed={diff.services.changed}
          />
          <DiffGroup
            title="Routes"
            H={H}
            added={diff.routes.added.map((r) => ({ id: r.id, node: <RouteLine route={r} /> }))}
            removed={diff.routes.removed.map((r) => ({ id: r.id, node: <RouteLine route={r} /> }))}
            changed={diff.routes.changed}
          />
          {diff.policies ? (
            <DiffGroup
              title="Policies"
              H={H}
              added={diff.policies.added.map((p) => ({ id: p.id, node: <PolicyLine policy={p} /> }))}
              removed={diff.policies.removed.map((p) => ({ id: p.id, node: <PolicyLine policy={p} /> }))}
              changed={diff.policies.changed}
            />
          ) : null}
          {diff.jwt_issuers ? (
            <DiffGroup
              title="JWT issuers"
              H={H}
              added={diff.jwt_issuers.added.map((i) => ({ id: i.id, node: <IssuerLine issuer={i} /> }))}
              removed={diff.jwt_issuers.removed.map((i) => ({ id: i.id, node: <IssuerLine issuer={i} /> }))}
              changed={diff.jwt_issuers.changed}
            />
          ) : null}
        </>
      ) : null}
    </div>
  );
}

function DiffGroup({
  title,
  H,
  added,
  removed,
  changed,
}: {
  title: string;
  H: "h2" | "h3";
  added: { id: string; node: ReactNode }[];
  removed: { id: string; node: ReactNode }[];
  changed: ResourceChange[];
}) {
  if (added.length + removed.length + changed.length === 0) return null;
  return (
    <section className="space-y-2">
      <H className="text-sm font-medium">{title}</H>
      <ul className="space-y-1.5 text-sm">
        {added.map((item) => (
          <li key={`a-${item.id}`} className="flex items-start gap-2 rounded-md border border-success/30 bg-success-subtle/50 p-2">
            <PlusIcon className="mt-0.5 size-4 shrink-0 text-success" aria-hidden />
            <span className="sr-only">Added: </span>
            <span className="min-w-0">{item.node}</span>
          </li>
        ))}
        {removed.map((item) => (
          <li key={`r-${item.id}`} className="flex items-start gap-2 rounded-md border border-danger/30 bg-danger-subtle/50 p-2">
            <MinusIcon className="mt-0.5 size-4 shrink-0 text-danger" aria-hidden />
            <span className="sr-only">Removed: </span>
            <span className="min-w-0">{item.node}</span>
          </li>
        ))}
        {changed.map((change) => (
          <li key={`c-${change.id}`} className="space-y-1 rounded-md border border-warning/30 bg-warning-subtle/40 p-2">
            <p className="flex items-center gap-2">
              <PencilIcon className="size-4 shrink-0 text-warning" aria-hidden />
              <span className="sr-only">Changed: </span>
              <span className="font-medium">{change.name}</span>
            </p>
            <dl className="grid gap-1 pl-6 text-xs">
              {change.changes.map((fc) => (
                <div key={fc.field} className="grid gap-1 sm:grid-cols-[10rem_1fr]">
                  <dt className="font-mono text-text-muted">{fc.field}</dt>
                  <dd className="min-w-0 font-mono break-all">
                    <span className="text-danger line-through decoration-danger/60">{formatValue(fc.before)}</span>
                    <span className="px-1 text-text-muted" aria-label="changed to">→</span>
                    <span className="text-success">{formatValue(fc.after)}</span>
                  </dd>
                </div>
              ))}
            </dl>
          </li>
        ))}
      </ul>
    </section>
  );
}

function ServiceLine({ service }: { service: ServiceSnapshot }) {
  return (
    <span className="flex flex-wrap items-center gap-x-2">
      <span className="font-medium">{service.name}</span>
      <code className="font-mono text-xs text-text-muted">
        {service.targets.map((t) => `${t.host}:${t.port} w${t.weight}`).join(", ")}
      </code>
    </span>
  );
}

function RouteLine({ route }: { route: RouteSnapshot }) {
  return (
    <span className="flex flex-wrap items-center gap-x-2 gap-y-1">
      <MethodList methods={route.methods} />
      <code className="font-mono text-xs break-all">{route.path}</code>
      <span className="text-xs text-text-muted">
        {route.name} · {route.path_match} · priority {route.priority}
      </span>
    </span>
  );
}

function PolicyLine({ policy }: { policy: PolicySnapshot }) {
  return (
    <span className="flex flex-wrap items-center gap-x-2">
      <span className="font-medium">{policy.name}</span>
      <span className="text-xs text-text-muted">{POLICY_TYPE_LABELS[policy.type]}</span>
    </span>
  );
}

function IssuerLine({ issuer }: { issuer: JwtIssuerSnapshot }) {
  return (
    <span className="flex flex-wrap items-center gap-x-2">
      <span className="font-medium">{issuer.name}</span>
      <code className="font-mono text-xs break-all text-text-muted">{issuer.issuer}</code>
      <span className="text-xs text-text-muted">
        {issuer.jwks.keys.length} key{issuer.jwks.keys.length === 1 ? "" : "s"}
      </span>
    </span>
  );
}
