"use client";

import { useQuery } from "@tanstack/react-query";
import Link from "next/link";

import { CopyButton } from "@/components/feedback/copy-button";
import { ErrorState } from "@/components/feedback/states";
import { MethodBadge } from "@/components/gateway/method-badge";
import { DetailList, DetailRow } from "@/components/telemetry/detail-list";
import { LiteralText } from "@/components/telemetry/literal-text";
import { HttpStatus } from "@/components/telemetry/telemetry-parts";
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from "@/components/ui/sheet";
import { api } from "@/lib/api/endpoints";
import type { RequestLog } from "@/lib/api/types";
import { formatUtc } from "@/lib/format";
import { queryKeys } from "@/lib/queries";
import { formatBytes, formatDurationMs, STATUS_CLASS_LABELS } from "@/lib/telemetry";

/**
 * Request detail drawer (PRD §8 Request inspector). Shows only the fields the gateway stores
 * (ADR-0017 items 4, 17, 18): no bodies, no query strings, no header values other than the user
 * agent and content types. Every string from the request is rendered as literal text.
 */
export function RequestDetailSheet({
  log,
  consumerName,
  onOpenChange,
}: {
  log: RequestLog | null;
  consumerName?: (id: string) => string | undefined;
  onOpenChange: (open: boolean) => void;
}) {
  return (
    <Sheet open={log !== null} onOpenChange={onOpenChange}>
      <SheetContent className="w-full gap-0 overflow-y-auto data-[side=right]:sm:max-w-[600px]">
        {log ? <RequestDetail key={log.id} log={log} consumerName={consumerName} /> : null}
      </SheetContent>
    </Sheet>
  );
}

function RequestDetail({ log: initial, consumerName }: { log: RequestLog; consumerName?: (id: string) => string | undefined }) {
  const detail = useQuery({
    queryKey: queryKeys.requestLog(initial.id),
    queryFn: ({ signal }) => api.getRequestLog(initial.id, signal).then((response) => response.data),
    placeholderData: initial,
  });
  const log = detail.data ?? initial;

  return (
    <>
      <SheetHeader className="border-b pr-12">
        <SheetTitle className="flex flex-wrap items-center gap-2">
          <MethodBadge method={log.method} />
          <HttpStatus status={log.status} statusClass={log.status_class} />
          <span>Request details</span>
        </SheetTitle>
        <SheetDescription>
          <time dateTime={log.occurred_at}>{formatUtc(log.occurred_at)}</time> · {formatDurationMs(log.duration_ms)}
        </SheetDescription>
      </SheetHeader>
      <div className="space-y-6 p-4">
        {detail.isError ? <ErrorState error={detail.error} onRetry={() => void detail.refetch()} what="This request log" /> : null}

        <section aria-labelledby="request-correlation" className="space-y-2">
          <h3 id="request-correlation" className="text-sm font-medium">
            Correlation
          </h3>
          <div className="flex items-center gap-1 rounded-md border bg-surface-2 px-2 py-1.5">
            <span className="text-xs text-text-muted">Request ID</span>
            <code className="min-w-0 flex-1 font-mono text-dense break-all">{log.request_id}</code>
            <CopyButton value={log.request_id} label="Copy request ID" />
          </div>
          <p className="text-xs text-text-muted">
            The gateway returns this value in the <code className="font-mono">x-request-id</code> response header and forwards
            it to the upstream.
          </p>
        </section>

        <section aria-labelledby="request-summary" className="space-y-3">
          <h3 id="request-summary" className="text-sm font-medium">
            Request
          </h3>
          <DetailList>
            <DetailRow label="Path">
              <LiteralText value={log.path} />
              {log.path_truncated ? <span className="ml-2 text-xs text-text-muted">(truncated)</span> : null}
            </DetailRow>
            <DetailRow label="Query string">
              {log.has_query ? "Present (never stored)" : <span className="text-text-muted">None</span>}
            </DetailRow>
            <DetailRow label="Request body">{formatBytes(log.request_bytes)}</DetailRow>
            <DetailRow label="Content type">
              <LiteralText value={log.request_content_type} empty="None" />
            </DetailRow>
            <DetailRow label="User agent">
              <LiteralText value={log.user_agent} empty="None" />
            </DetailRow>
          </DetailList>
        </section>

        <section aria-labelledby="request-response" className="space-y-3">
          <h3 id="request-response" className="text-sm font-medium">
            Response
          </h3>
          <DetailList>
            <DetailRow label="Status">
              <span className="inline-flex flex-wrap items-center gap-2">
                <HttpStatus status={log.status} statusClass={log.status_class} />
                <span className="text-xs text-text-muted">{STATUS_CLASS_LABELS[log.status_class]}</span>
              </span>
            </DetailRow>
            <DetailRow label="Duration">
              <span className="tabular-nums">{formatDurationMs(log.duration_ms)}</span>
              <span className="block text-xs text-text-muted">First request byte to last response byte, in the gateway.</span>
            </DetailRow>
            <DetailRow label="Response body">{formatBytes(log.response_bytes)}</DetailRow>
            <DetailRow label="Content type">
              <LiteralText value={log.response_content_type} empty="None" />
            </DetailRow>
            <DetailRow label="Gateway reason">
              <LiteralText value={log.response_code_details} empty="None" />
            </DetailRow>
            <DetailRow label="Response flags">
              {log.response_flags.length ? (
                <span className="inline-flex flex-wrap gap-1">
                  {log.response_flags.map((flag) => (
                    <code key={flag} className="rounded-sm border bg-surface-2 px-1 font-mono text-xs">
                      {flag}
                    </code>
                  ))}
                </span>
              ) : (
                <span className="text-text-muted">None</span>
              )}
            </DetailRow>
            <DetailRow label="Upstream attempts">
              {log.upstream_attempts === null ? (
                <span className="text-text-muted">Did not reach an upstream</span>
              ) : (
                <span className="tabular-nums">{log.upstream_attempts}</span>
              )}
            </DetailRow>
          </DetailList>
        </section>

        <section aria-labelledby="request-attribution" className="space-y-3">
          <h3 id="request-attribution" className="text-sm font-medium">
            Route and identity
          </h3>
          <DetailList>
            <DetailRow label="Route">
              {log.route.deleted ? (
                <span>
                  {log.route.name} <span className="text-xs text-text-muted">(deleted)</span>
                </span>
              ) : (
                <Link href={`/routes/${encodeURIComponent(log.route.id)}`} className="underline-offset-4 hover:underline">
                  {log.route.name}
                </Link>
              )}
              <span className="block text-xs text-text-muted">
                {log.route.path_match === "prefix" ? "Prefix" : "Exact"} <LiteralText value={log.route.path} />
              </span>
            </DetailRow>
            <DetailRow label="Service">
              {log.service ? (
                <span>
                  {log.service.name}
                  {log.service.deleted ? <span className="text-xs text-text-muted"> (deleted)</span> : null}
                </span>
              ) : (
                <span className="text-text-muted">None</span>
              )}
            </DetailRow>
            <DetailRow label="Consumer">
              {log.consumer_id ? (
                <span className="flex flex-col">
                  <span>{consumerName?.(log.consumer_id) ?? "Unknown consumer"}</span>
                  <code className="font-mono text-xs text-text-muted">{log.consumer_id}</code>
                </span>
              ) : (
                <span className="text-text-muted">None (not an API key route)</span>
              )}
            </DetailRow>
            <DetailRow label="JWT subject">
              <LiteralText value={log.jwt_sub} empty="None (not a JWT route)" />
            </DetailRow>
          </DetailList>
          <p className="text-xs text-text-muted">
            Identity comes from verified credentials only (API key consumer or JWT <code className="font-mono">sub</code>),
            never from client headers. Route and service names are shown as they are now.
          </p>
        </section>

        <p className="rounded-md border bg-surface-2 p-3 text-xs text-text-muted">
          Request and response bodies, query strings, client IP addresses and header values other than the user agent and
          content types are never stored.
        </p>
      </div>
    </>
  );
}
