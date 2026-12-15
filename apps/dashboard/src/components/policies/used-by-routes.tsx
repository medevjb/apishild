"use client";

import Link from "next/link";

import { MethodList } from "@/components/gateway/method-badge";
import type { Route } from "@/lib/api/types";
import { useAllRoutes } from "@/lib/queries";

/**
 * Routes that reference a policy or issuer. The contract exposes only `route_count`, so the list
 * is derived from the environment's routes (`policy_ids` / `jwt_issuer_id`).
 */
export function UsedByRoutes({
  environmentId,
  match,
  count,
  what,
}: {
  environmentId: string;
  match: (route: Route) => boolean;
  count: number;
  what: string;
}) {
  const routes = useAllRoutes(environmentId);
  if (count === 0) return <p className="text-sm text-text-muted">No route uses this {what} yet.</p>;
  if (routes.isPending) return <p className="text-sm text-text-muted">Loading routes…</p>;
  if (routes.isError) {
    return (
      <p className="text-sm text-text-muted">
        Used by {count} route{count === 1 ? "" : "s"}. The route list could not be loaded.
      </p>
    );
  }
  const list = routes.data.data.filter(match);
  return (
    <div className="space-y-1">
      <p className="text-sm">
        Used by {count} route{count === 1 ? "" : "s"}:
      </p>
      <ul className="space-y-1">
        {list.map((route) => (
          <li key={route.id} className="flex flex-wrap items-center gap-2 text-sm">
            <MethodList methods={route.methods} />
            <Link href={`/routes/${encodeURIComponent(route.id)}`} className="font-mono text-xs underline underline-offset-4">
              {route.path}
            </Link>
            <span className="text-xs text-text-muted">{route.name}</span>
          </li>
        ))}
      </ul>
    </div>
  );
}

/** Route names for ids from an error's `details.route_ids`, linked; unknown ids are counted. */
export function RouteIdList({ environmentId, routeIds }: { environmentId: string; routeIds: string[] }) {
  const routes = useAllRoutes(environmentId);
  const byId = new Map((routes.data?.data ?? []).map((r) => [r.id, r]));
  return (
    <ul className="list-disc space-y-0.5 pl-4">
      {routeIds.map((id) => {
        const route = byId.get(id);
        return (
          <li key={id}>
            <Link href={`/routes/${encodeURIComponent(id)}`} className="underline underline-offset-4">
              {route ? `${route.name} (${route.path})` : `Route ${id.slice(0, 8)}…`}
            </Link>
          </li>
        );
      })}
    </ul>
  );
}
