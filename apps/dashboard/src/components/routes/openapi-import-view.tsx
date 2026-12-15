"use client";

import { useMutation, useQueryClient } from "@tanstack/react-query";
import { ArrowLeftIcon, CheckCircle2Icon, FileUpIcon, Loader2Icon } from "lucide-react";
import Link from "next/link";
import { useId, useMemo, useState } from "react";
import { toast } from "sonner";

import { ResourceTable, resourceColumnHelper, type ResourceColumn } from "@/components/data-table/resource-table";
import { RequestId } from "@/components/feedback/copy-button";
import { PageHeader } from "@/components/feedback/page-header";
import { PermissionState } from "@/components/feedback/states";
import { Field, FormAlert, fieldA11y } from "@/components/forms/field";
import { NativeSelect } from "@/components/forms/native-select";
import { EnvironmentGate, EnvironmentName } from "@/components/gateway/environment-gate";
import { MethodList } from "@/components/gateway/method-badge";
import { StatusBadge } from "@/components/gateway/status-badge";
import { LiteralText } from "@/components/telemetry/literal-text";
import { useWorkspace } from "@/components/workspace-provider";
import { Button } from "@/components/ui/button";
import { Checkbox } from "@/components/ui/checkbox";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Textarea } from "@/components/ui/textarea";
import { isApiError } from "@/lib/api/errors";
import { api } from "@/lib/api/endpoints";
import type {
  Environment,
  OpenApiDocumentFormat,
  OpenApiImportPreview,
  OpenApiImportPreviewRequest,
  OpenApiImportResult,
  ProposedRoute,
  ProposedRouteStatus,
} from "@/lib/api/types";
import type { StatusPresentation } from "@/lib/gateway-status";
import {
  MAX_DOCUMENT_BYTES,
  PROBLEM_CODE_TEXT,
  PROPOSAL_STATUS_TEXT,
  describeImportError,
  documentBytes,
  formatDocumentSize,
  type ImportErrorText,
} from "@/lib/openapi-import";
import { queryKeys, useAllServices } from "@/lib/queries";
import { canImportOpenApi } from "@/lib/rbac";

/**
 * OpenAPI import (FR-15, docs/API.md §15.6): paste or upload a local document, preview the proposed
 * routes with conflicts and problems, select ready ones and create them in the draft. Nothing is
 * published here. Every string from the document is rendered as plain text (OAS-07).
 */
export function OpenApiImportView() {
  return (
    <div className="mx-auto w-full max-w-[1200px] space-y-4">
      <EnvironmentGate>{(environment) => <ImportGate key={environment.id} environment={environment} />}</EnvironmentGate>
    </div>
  );
}

function ImportGate({ environment }: { environment: Environment }) {
  const { role } = useWorkspace();
  return (
    <>
      <div>
        <Button asChild variant="ghost" size="sm" className="-ml-2">
          <Link href="/routes">
            <ArrowLeftIcon aria-hidden /> Routes
          </Link>
        </Button>
      </div>
      <PageHeader
        title="Import OpenAPI"
        description={
          <>
            Propose routes for <EnvironmentName environment={environment} /> from a local OpenAPI 3.0 or 3.1 document. Selected
            routes are added to the draft; nothing reaches the gateway until you publish.
          </>
        }
      />
      {canImportOpenApi(role) ? (
        <ImportFlow environment={environment} />
      ) : (
        <PermissionState role={role} message="Only owners, admins and editors can import routes." />
      )}
    </>
  );
}

const STATUS_PRESENTATION: Record<ProposedRouteStatus, StatusPresentation> = {
  ready: { label: PROPOSAL_STATUS_TEXT.ready, tone: "success", icon: "check", description: "Can be created." },
  conflict: { label: PROPOSAL_STATUS_TEXT.conflict, tone: "warning", icon: "alert", description: "Collides with an existing route." },
  invalid: { label: PROPOSAL_STATUS_TEXT.invalid, tone: "danger", icon: "x", description: "Fails route validation." },
  unsupported: {
    label: PROPOSAL_STATUS_TEXT.unsupported,
    tone: "neutral",
    icon: "minus",
    description: "Cannot be expressed as a route.",
  },
};

interface Previewed {
  request: OpenApiImportPreviewRequest;
  preview: OpenApiImportPreview;
}

const helper = resourceColumnHelper<ProposedRoute>();

function ImportFlow({ environment }: { environment: Environment }) {
  const queryClient = useQueryClient();
  const ids = useId();
  const [documentText, setDocumentText] = useState("");
  const [fileName, setFileName] = useState<string | null>(null);
  const [fileError, setFileError] = useState<string | null>(null);
  const [format, setFormat] = useState<OpenApiDocumentFormat>("auto");
  const [pathPrefix, setPathPrefix] = useState("");
  const [previewed, setPreviewed] = useState<Previewed | null>(null);
  const [selected, setSelected] = useState<Set<string>>(new Set());
  const [serviceId, setServiceId] = useState("");
  const [result, setResult] = useState<OpenApiImportResult | null>(null);

  const services = useAllServices(environment.id);
  const bytes = useMemo(() => documentBytes(documentText), [documentText]);
  const tooLarge = bytes > MAX_DOCUMENT_BYTES;
  const prefix = pathPrefix.trim();
  const prefixError = prefix && !prefix.startsWith("/") ? "A path prefix starts with /, for example /shop." : undefined;

  const currentRequest: OpenApiImportPreviewRequest = {
    document: documentText,
    format,
    path_prefix: prefix || null,
  };
  const stale =
    previewed !== null &&
    (previewed.request.document !== currentRequest.document ||
      previewed.request.format !== currentRequest.format ||
      previewed.request.path_prefix !== currentRequest.path_prefix);

  const preview = useMutation({
    mutationFn: (request: OpenApiImportPreviewRequest) => api.previewOpenApiImport(environment.id, request).then((r) => r.data),
    onSuccess: (data, request) => {
      setPreviewed({ request, preview: data });
      setSelected(new Set(data.routes.filter((r) => r.status === "ready").map((r) => r.key)));
      setResult(null);
      apply.reset();
    },
  });

  const apply = useMutation({
    mutationFn: () => {
      if (!previewed) throw new Error("Preview the document first.");
      return api
        .applyOpenApiImport(environment.id, {
          ...previewed.request,
          document_sha256: previewed.preview.document_sha256,
          service_id: serviceId,
          routes: previewed.preview.routes.filter((r) => selected.has(r.key)).map((r) => ({ key: r.key })),
        })
        .then((r) => r.data);
    },
    onSuccess: (data) => {
      setResult(data);
      setPreviewed(null);
      setSelected(new Set());
      toast.success(`${data.routes.length} draft route${data.routes.length === 1 ? " was" : "s were"} created. Publish to apply them.`);
      void queryClient.invalidateQueries({ queryKey: queryKeys.routes(environment.id) });
      void queryClient.invalidateQueries({ queryKey: queryKeys.services(environment.id) });
      void queryClient.invalidateQueries({ queryKey: queryKeys.validation(environment.id) });
    },
  });

  const readFile = async (file: File | undefined) => {
    setFileError(null);
    if (!file) return;
    if (file.size > MAX_DOCUMENT_BYTES) {
      setFileName(null);
      setFileError(`${file.name} is ${formatDocumentSize(file.size)}; documents may be at most 1 MiB.`);
      return;
    }
    try {
      setDocumentText(await file.text());
      setFileName(file.name);
    } catch {
      setFileError(`Could not read ${file.name}.`);
    }
  };

  const readyRoutes = previewed?.preview.routes.filter((r) => r.status === "ready") ?? [];
  const selectedCount = readyRoutes.filter((r) => selected.has(r.key)).length;
  const allSelected = readyRoutes.length > 0 && selectedCount === readyRoutes.length;
  const toggle = (key: string, on: boolean) =>
    setSelected((current) => {
      const next = new Set(current);
      if (on) next.add(key);
      else next.delete(key);
      return next;
    });

  const columns: ResourceColumn<ProposedRoute>[] = [
      helper.display({
        id: "select",
        header: "Create",
        meta: { className: "w-16" },
        cell: (info) => {
          const route = info.row.original;
          if (route.status !== "ready") return <span className="text-xs text-text-subtle">—</span>;
          return (
            <Checkbox
              checked={selected.has(route.key)}
              onCheckedChange={(v) => toggle(route.key, v === true)}
              aria-label={`Create route ${route.name}`}
            />
          );
        },
      }),
      helper.accessor("status", {
        header: "Status",
        meta: { className: "w-28" },
        cell: (info) => <StatusBadge status={STATUS_PRESENTATION[info.row.original.status]} />,
      }),
      helper.accessor("path", {
        header: "Route",
        cell: (info) => {
          const route = info.row.original;
          return (
            <span className="flex min-w-0 flex-col items-end gap-1 md:items-start">
              <MethodList methods={route.methods} />
              <span className="text-dense">
                <span className="text-xs text-text-muted">{route.path_match === "prefix" ? "Prefix " : "Exact "}</span>
                <LiteralText value={route.path} />
              </span>
              <LiteralText value={route.name} mono={false} className="text-xs text-text-muted" />
            </span>
          );
        },
      }),
      helper.accessor("operations", {
        header: "Operations",
        cell: (info) => (
          <ul className="space-y-1 text-xs">
            {info.row.original.operations.map((op, i) => (
              <li key={`${op.method}-${op.path}-${i}`} className="flex flex-col">
                <span>
                  <code className="font-mono font-semibold">{op.method}</code> <LiteralText value={op.path} />
                </span>
                {op.summary ? <LiteralText value={op.summary} mono={false} className="text-text-muted" /> : null}
                {op.operation_id ? (
                  <span className="text-text-subtle">
                    operationId <LiteralText value={op.operation_id} />
                  </span>
                ) : null}
              </li>
            ))}
          </ul>
        ),
      }),
      helper.display({
        id: "problems",
        header: "Problems",
        cell: (info) => {
          const route = info.row.original;
          if (!route.problems.length && !route.conflicts.length) return <span className="text-xs text-text-subtle">None</span>;
          return (
            <ul className="space-y-1 text-xs">
              {route.problems.map((p, i) => (
                <li key={`p${i}`}>
                  <span className="font-medium">{PROBLEM_CODE_TEXT[p.code] ?? p.code}</span>
                  {p.field ? <span className="text-text-muted"> ({p.field})</span> : null}:{" "}
                  <LiteralText value={p.message} mono={false} className="text-text-muted" />
                </li>
              ))}
              {route.conflicts.map((c) => (
                <li key={c.route_id}>
                  <span className="font-medium">Collides with </span>
                  <Link href={`/routes/${encodeURIComponent(c.route_id)}`} className="underline-offset-4 hover:underline">
                    {c.name}
                  </Link>
                  <span className="text-text-muted">
                    {" "}
                    ({c.path_match} <LiteralText value={c.path} />, priority {c.priority}, {c.overlapping_methods.join(", ")})
                  </span>
                </li>
              ))}
            </ul>
          );
        },
      }),
  ];

  const previewErrorText = preview.isError ? describeImportError(preview.error, "preview") : null;
  const applyErrorText = apply.isError ? describeImportError(apply.error, "apply") : null;
  const serviceOptions = services.data?.data ?? [];
  const canPreview = documentText.trim().length > 0 && !tooLarge && !prefixError && !preview.isPending;
  const canApply = previewed !== null && !stale && selectedCount > 0 && serviceId !== "" && !apply.isPending;

  return (
    <div className="space-y-6">
      {result ? <ImportResult result={result} /> : null}

      <section aria-labelledby={`${ids}-doc`} className="space-y-4 rounded-lg border bg-surface-1 p-4">
        <h2 id={`${ids}-doc`} className="text-base font-medium">
          1. Document
        </h2>
        <form
          className="space-y-4"
          onSubmit={(event) => {
            event.preventDefault();
            if (canPreview) preview.mutate(currentRequest);
          }}
        >
          <div className="space-y-1.5">
            <Label htmlFor={`${ids}-file`}>Upload a file</Label>
            <div className="flex flex-wrap items-center gap-2">
              <Input
                id={`${ids}-file`}
                type="file"
                accept=".json,.yaml,.yml,application/json,application/yaml,text/yaml"
                className="max-w-sm"
                aria-describedby={`${ids}-file-hint`}
                onChange={(event) => void readFile(event.target.files?.[0])}
              />
              {fileName ? (
                <span className="inline-flex items-center gap-1 text-xs text-text-muted">
                  <FileUpIcon className="size-3.5" aria-hidden /> Loaded <LiteralText value={fileName} mono={false} />
                </span>
              ) : null}
            </div>
            <p id={`${ids}-file-hint`} className="text-xs text-text-muted">
              Read in your browser and sent as text. Remote URLs and external $ref files are never fetched.
            </p>
            {fileError ? (
              <p role="alert" className="text-xs text-danger">
                {fileError}
              </p>
            ) : null}
          </div>

          <Field
            id={`${ids}-document`}
            label="OpenAPI document (JSON or YAML)"
            hint={`${formatDocumentSize(bytes)} of 1 MiB maximum.`}
            error={tooLarge ? "The document is larger than 1 MiB (1,048,576 bytes); the server will not parse it." : undefined}
          >
            <Textarea
              {...fieldA11y(`${ids}-document`, tooLarge ? "too large" : undefined, "hint")}
              value={documentText}
              onChange={(event) => {
                setDocumentText(event.target.value);
                setFileName(null);
              }}
              rows={12}
              spellCheck={false}
              placeholder={"openapi: 3.1.0\ninfo:\n  title: Shop API\n  version: 1.0.0\npaths:\n  /v1/items:\n    get: {}"}
              className="font-mono text-xs"
            />
          </Field>

          <div className="grid gap-4 sm:grid-cols-2">
            <Field id={`${ids}-format`} label="Format" hint="Auto treats a document starting with { as JSON, anything else as YAML.">
              <NativeSelect
                {...fieldA11y(`${ids}-format`, undefined, "hint")}
                value={format}
                onChange={(event) => setFormat(event.target.value as OpenApiDocumentFormat)}
              >
                <option value="auto">Auto-detect</option>
                <option value="json">JSON</option>
                <option value="yaml">YAML</option>
              </NativeSelect>
            </Field>
            <Field
              id={`${ids}-prefix`}
              label="Path prefix"
              optional
              hint="Prepended to every path. OpenAPI servers entries are ignored."
              error={prefixError}
            >
              <Input
                {...fieldA11y(`${ids}-prefix`, prefixError, "hint")}
                value={pathPrefix}
                onChange={(event) => setPathPrefix(event.target.value)}
                placeholder="/shop"
                maxLength={512}
                spellCheck={false}
                className="font-mono"
              />
            </Field>
          </div>

          {previewErrorText ? <ImportError text={previewErrorText} error={preview.error} /> : null}

          <Button type="submit" disabled={!canPreview}>
            {preview.isPending ? <Loader2Icon className="animate-spin motion-reduce:animate-none" aria-hidden /> : null}
            {preview.isPending ? "Previewing…" : "Preview routes"}
          </Button>
        </form>
      </section>

      {previewed ? (
        <section aria-labelledby={`${ids}-preview`} className="space-y-4 rounded-lg border bg-surface-1 p-4">
          <div className="space-y-1">
            <h2 id={`${ids}-preview`} className="text-base font-medium">
              2. Proposed routes
            </h2>
            <p className="text-sm">
              <LiteralText value={previewed.preview.title} mono={false} empty="Untitled API" className="font-medium" />
              {previewed.preview.api_version ? (
                <span className="text-text-muted">
                  {" "}
                  version <LiteralText value={previewed.preview.api_version} />
                </span>
              ) : null}
            </p>
            <p className="text-xs text-text-muted">
              OpenAPI {previewed.preview.openapi_version} · {previewed.preview.format.toUpperCase()} ·{" "}
              {previewed.preview.counts.paths} paths, {previewed.preview.counts.operations} operations →{" "}
              {previewed.preview.counts.proposed_routes} proposed routes: {previewed.preview.counts.ready} ready,{" "}
              {previewed.preview.counts.conflict} conflict, {previewed.preview.counts.invalid} invalid,{" "}
              {previewed.preview.counts.unsupported} unsupported
              {previewed.preview.path_prefix ? (
                <>
                  {" "}
                  · prefix <code className="font-mono">{previewed.preview.path_prefix}</code>
                </>
              ) : null}
            </p>
          </div>

          {stale ? (
            <FormAlert title="The document or options changed since this preview.">
              Preview again before creating routes, so the server checks exactly what you see.
            </FormAlert>
          ) : null}

          {previewed.preview.routes.length === 0 ? (
            <p className="text-sm text-text-muted">The document has no operations that map to routes.</p>
          ) : (
            <>
              {readyRoutes.length > 0 ? (
                <div className="flex items-center gap-2">
                  <Checkbox
                    id={`${ids}-all`}
                    checked={allSelected ? true : selectedCount > 0 ? "indeterminate" : false}
                    onCheckedChange={(v) => setSelected(v === true ? new Set(readyRoutes.map((r) => r.key)) : new Set())}
                  />
                  <Label htmlFor={`${ids}-all`} className="font-normal">
                    Select all ready routes ({selectedCount} of {readyRoutes.length} selected)
                  </Label>
                </div>
              ) : (
                <p className="text-sm text-text-muted">No proposal is ready to create. Resolve the conflicts or problems below.</p>
              )}
              <ResourceTable
                caption="Proposed routes"
                columns={columns}
                rows={previewed.preview.routes}
                rowKey={(r) => r.key}
              />
            </>
          )}

          <div className="space-y-4 border-t pt-4">
            <h3 className="text-sm font-medium">3. Create in the draft</h3>
            <div className="max-w-sm">
              <Field
                id={`${ids}-service`}
                label="Upstream service"
                hint="Every created route forwards to this service."
              >
                <NativeSelect
                  {...fieldA11y(`${ids}-service`, undefined, "hint")}
                  value={serviceId}
                  onChange={(event) => setServiceId(event.target.value)}
                  disabled={services.isPending}
                >
                  <option value="">{services.isPending ? "Loading services…" : "Choose a service"}</option>
                  {serviceOptions.map((s) => (
                    <option key={s.id} value={s.id}>
                      {s.name}
                    </option>
                  ))}
                </NativeSelect>
              </Field>
              {services.data && serviceOptions.length === 0 ? (
                <p className="mt-1 text-xs text-text-muted">
                  No services yet. <Link href="/services" className="underline underline-offset-4">Create a service</Link> first.
                </p>
              ) : null}
            </div>
            <p className="text-sm text-text-muted">
              Routes are created with no authentication, priority 0, no policies and no retries. They are added to the draft
              only: nothing is published to the gateway until you validate and publish in Configurations.
            </p>
            {applyErrorText ? <ImportError text={applyErrorText} error={apply.error} /> : null}
            <Button type="button" disabled={!canApply} onClick={() => apply.mutate()}>
              {apply.isPending ? <Loader2Icon className="animate-spin motion-reduce:animate-none" aria-hidden /> : null}
              {apply.isPending
                ? "Creating…"
                : `Create ${selectedCount} draft route${selectedCount === 1 ? "" : "s"}`}
            </Button>
          </div>
        </section>
      ) : null}
    </div>
  );
}

function ImportError({ text, error }: { text: ImportErrorText; error: unknown }) {
  return (
    <FormAlert title={text.title}>
      <p>{text.description}</p>
      {text.items?.length ? (
        <ul className="mt-1 list-disc space-y-0.5 pl-5 font-mono text-xs">
          {text.items.map((item) => (
            <li key={item}>
              <LiteralText value={item} />
            </li>
          ))}
        </ul>
      ) : null}
      {text.conflicts?.length ? (
        <ul className="mt-1 list-disc space-y-0.5 pl-5 text-xs">
          {text.conflicts.map((c) => (
            <li key={c.route_id}>
              {c.name} (<LiteralText value={c.path} />)
            </li>
          ))}
        </ul>
      ) : null}
      {isApiError(error) && error.requestId ? (
        <div className="mt-1">
          <RequestId id={error.requestId} />
        </div>
      ) : null}
    </FormAlert>
  );
}

function ImportResult({ result }: { result: OpenApiImportResult }) {
  return (
    <section role="status" className="space-y-3 rounded-lg border border-success/40 bg-success-subtle p-4">
      <p className="flex items-center gap-2 font-medium">
        <CheckCircle2Icon className="size-4 text-success" aria-hidden />
        {result.routes.length} draft route{result.routes.length === 1 ? " was" : "s were"} created. Nothing is published yet.
      </p>
      <ul className="space-y-1 text-sm">
        {result.routes.map((route) => (
          <li key={route.id} className="flex flex-wrap items-center gap-2">
            <MethodList methods={route.methods} />
            <Link href={`/routes/${encodeURIComponent(route.id)}`} className="font-mono underline-offset-4 hover:underline">
              {route.path}
            </Link>
            <LiteralText value={route.name} mono={false} className="text-text-muted" />
          </li>
        ))}
      </ul>
      <p className="text-sm text-text-muted">Validate the draft and publish it to make these routes live at the gateway.</p>
      <div className="flex flex-wrap gap-2">
        <Button asChild size="sm">
          <Link href="/configurations">Validate and publish</Link>
        </Button>
        <Button asChild size="sm" variant="outline">
          <Link href="/routes">View routes</Link>
        </Button>
      </div>
    </section>
  );
}
