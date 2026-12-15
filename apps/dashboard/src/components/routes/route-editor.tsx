"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { ArrowLeftIcon, CheckCircle2Icon, CircleAlertIcon, Loader2Icon, RefreshCwIcon } from "lucide-react";
import Link from "next/link";
import { useParams, useRouter } from "next/navigation";
import { useEffect, useState } from "react";
import { Controller, useForm, useWatch, type FieldPath } from "react-hook-form";
import { toast } from "sonner";

import { RequestId } from "@/components/feedback/copy-button";
import { PageHeader } from "@/components/feedback/page-header";
import { EmptyState, ErrorState } from "@/components/feedback/states";
import { Field, FormAlert, fieldA11y } from "@/components/forms/field";
import { EnvironmentGate, EnvironmentName } from "@/components/gateway/environment-gate";
import { MethodList } from "@/components/gateway/method-badge";
import { useWorkspace } from "@/components/workspace-provider";
import { Button } from "@/components/ui/button";
import { Checkbox } from "@/components/ui/checkbox";
import { Input } from "@/components/ui/input";
import { RadioGroup, RadioGroupItem } from "@/components/ui/radio-group";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { Skeleton } from "@/components/ui/skeleton";
import { Textarea } from "@/components/ui/textarea";
import { ApiError, isApiError, routeConflicts, type RouteConflictDetail } from "@/lib/api/errors";
import { api } from "@/lib/api/endpoints";
import type { Environment, Policy, PolicyType, Route, RouteMethod } from "@/lib/api/types";
import { describeGatewayError, mapFieldErrors, routeFieldResolver } from "@/lib/form-errors";
import { queryKeys, useAllJwtIssuers, useAllPolicies, useAllServices } from "@/lib/queries";
import { canEditGateway, editGatewayHint } from "@/lib/rbac";
import { gatewayUrl, prefixRewriteProblems, rewriteExample, routePathProblems } from "@/lib/route-path";
import {
  acceptsPreflight,
  ANY_METHOD,
  RETRY_LIMITS,
  retriesAllowed,
  ROUTE_METHODS,
  routeSchema,
  toNullableDescription,
  type RouteFormValues,
} from "@/lib/validation";

import { RouteSecurityFields, SecuritySummary } from "./route-security-fields";

const RATE_LIMIT_NEEDS_AUTH =
  "This rate limit counts per consumer, so the route needs API key or JWT authentication. Choose an auth mode or a per-IP rate limit.";

function toFormValues(route: Route | undefined, policies: readonly Policy[]): RouteFormValues {
  const attached = (type: PolicyType) =>
    policies.find((p) => p.type === type && route?.policy_ids.includes(p.id))?.id ?? "";
  return {
    name: route?.name ?? "",
    description: route?.description ?? "",
    service_id: route?.service_id ?? "",
    methods: route ? [...route.methods] : ["GET"],
    path_match: route?.path_match ?? "prefix",
    path: route?.path ?? "/",
    priority: route?.priority ?? 0,
    prefix_rewrite: route?.prefix_rewrite ?? "",
    auth: route?.auth ?? "none",
    jwt_issuer_id: route?.jwt_issuer_id ?? "",
    policy_rate_limit: attached("rate_limit"),
    policy_ip: attached("ip"),
    policy_cors: attached("cors"),
    policy_webhook: attached("webhook_signature"),
    retries_enabled: Boolean(route?.retries),
    num_retries: route?.retries?.num_retries ?? RETRY_LIMITS.numRetries.default,
    per_try_timeout_ms: route?.retries?.per_try_timeout_ms ?? RETRY_LIMITS.perTryTimeout.default,
  };
}

/** Attached policy ids the environment's policy list does not contain (kept as they are on save). */
function unknownPolicyIds(route: Route | undefined, policies: readonly Policy[]): string[] {
  if (!route) return [];
  const known = new Set(policies.map((p) => p.id));
  return route.policy_ids.filter((id) => !known.has(id));
}

/** Full-page route editor (LAYOUT T3) for `/routes/new` and `/routes/{id}`. */
export function RouteEditor({ mode }: { mode: "create" | "edit" }) {
  const params = useParams<{ routeId?: string }>();
  return (
    <div className="space-y-4">
      <EnvironmentGate>
        {(environment) =>
          mode === "create" ? (
            <RouteForm key={environment.id} environment={environment} />
          ) : (
            <ExistingRoute key={params.routeId} environment={environment} routeId={params.routeId ?? ""} />
          )
        }
      </EnvironmentGate>
    </div>
  );
}

function ExistingRoute({ environment, routeId }: { environment: Environment; routeId: string }) {
  const { role } = useWorkspace();
  const route = useQuery({
    queryKey: queryKeys.route(routeId),
    queryFn: ({ signal }) => api.getRoute(routeId, signal).then((r) => r.data),
    enabled: Boolean(routeId),
  });
  // Attached policies are shown per type, so the policy list must be known before the form starts.
  const policies = useAllPolicies(environment.id);
  if (policies.isError) {
    return (
      <ErrorState
        error={policies.error}
        onRetry={() => void policies.refetch()}
        role={role}
        title="Could not load the policies of this environment"
      />
    );
  }
  if (route.isPending || policies.isPending) {
    return (
      <div className="space-y-3" aria-busy="true">
        <span className="sr-only" role="status">
          Loading route…
        </span>
        <Skeleton className="h-8 w-64" />
        <Skeleton className="h-64 w-full max-w-3xl" />
      </div>
    );
  }
  if (route.isError) {
    return <ErrorState error={route.error} onRetry={() => void route.refetch()} role={role} what="This route" />;
  }
  if (route.data.environment_id !== environment.id) {
    return (
      <EmptyState
        title="This route belongs to another environment."
        description="Switch to its environment in the top bar to view it, or go back to the routes of this environment."
        action={
          <Button asChild size="sm" variant="outline">
            <Link href="/routes">Back to routes</Link>
          </Button>
        }
      />
    );
  }
  return (
    <RouteForm
      key={`${route.data.id}-${route.data.version}`}
      environment={environment}
      route={route.data}
      initialPolicies={policies.data.data}
    />
  );
}

function RouteForm({
  environment,
  route: initial,
  initialPolicies = [],
}: {
  environment: Environment;
  route?: Route;
  initialPolicies?: readonly Policy[];
}) {
  const mode = initial ? "edit" : "create";
  const { role } = useWorkspace();
  const canEdit = canEditGateway(role);
  const router = useRouter();
  const queryClient = useQueryClient();
  const services = useAllServices(environment.id);
  const policiesQuery = useAllPolicies(environment.id);
  const issuersQuery = useAllJwtIssuers(environment.id);
  const policies = policiesQuery.data?.data ?? initialPolicies;
  const issuers = issuersQuery.data?.data ?? [];
  const [keptPolicyIds, setKeptPolicyIds] = useState(() => unknownPolicyIds(initial, initialPolicies));
  const [route, setRoute] = useState(initial);
  const [stale, setStale] = useState<ApiError | null>(null);
  const [conflicts, setConflicts] = useState<{ error: ApiError; items: RouteConflictDetail[] } | null>(null);
  const [failure, setFailure] = useState<{ error: unknown; extra: string[] } | null>(null);
  const [reloading, setReloading] = useState(false);

  const form = useForm<RouteFormValues>({
    resolver: zodResolver(routeSchema),
    defaultValues: toFormValues(initial, initialPolicies),
    mode: "onBlur",
  });
  const {
    register,
    control,
    handleSubmit,
    setError,
    setValue,
    reset,
    formState: { errors, isSubmitting, isDirty },
  } = form;
  const [path, pathMatch, rewrite, methods, auth, jwtIssuerId, rateLimitId, ipId, corsId, webhookId, retriesEnabled] = useWatch({
    control,
    name: [
      "path",
      "path_match",
      "prefix_rewrite",
      "methods",
      "auth",
      "jwt_issuer_id",
      "policy_rate_limit",
      "policy_ip",
      "policy_cors",
      "policy_webhook",
      "retries_enabled",
    ],
  });
  const policyById = new Map(policies.map((p) => [p.id, p]));
  const rateLimit = policyById.get(rateLimitId);
  const canRetry = retriesAllowed(methods);
  const securityProblems: string[] = [];
  if (rateLimit?.type === "rate_limit" && rateLimit.config.key_by === "consumer" && auth === "none") {
    securityProblems.push(RATE_LIMIT_NEEDS_AUTH);
  }
  if (corsId && !acceptsPreflight(methods)) {
    securityProblems.push("The CORS policy needs OPTIONS (or Any) in the methods, or preflight requests will not match this route.");
  }
  const webhookPolicy = policyById.get(webhookId);
  if (webhookPolicy?.type === "webhook_signature" && webhookPolicy.active_secret_count === 0) {
    securityProblems.push(
      `The signed-webhook policy ${webhookPolicy.name} has no active signing secret: every delivery to this route will be rejected until one is added.`,
    );
  }

  useEffect(() => {
    if (!isDirty) return;
    const onBeforeUnload = (event: BeforeUnloadEvent) => event.preventDefault();
    window.addEventListener("beforeunload", onBeforeUnload);
    return () => window.removeEventListener("beforeunload", onBeforeUnload);
  }, [isDirty]);

  const pathProblems = routePathProblems(path, pathMatch);
  const rewriteProblems = prefixRewriteProblems(rewrite.trim(), path, pathMatch);

  const submit = handleSubmit(async (values) => {
    setFailure(null);
    setStale(null);
    setConflicts(null);
    const selectedRateLimit = policyById.get(values.policy_rate_limit);
    if (selectedRateLimit?.type === "rate_limit" && selectedRateLimit.config.key_by === "consumer" && values.auth === "none") {
      setError("policy_rate_limit", { message: RATE_LIMIT_NEEDS_AUTH }, { shouldFocus: true });
      return;
    }
    const withRetries = values.retries_enabled && retriesAllowed(values.methods);
    const service = services.data?.data.find((s) => s.id === values.service_id);
    if (withRetries && service && values.per_try_timeout_ms > service.request_timeout_ms) {
      setError(
        "per_try_timeout_ms",
        { message: `Must not exceed the service's request timeout (${service.request_timeout_ms} ms).` },
        { shouldFocus: true },
      );
      return;
    }
    const body = {
      name: values.name.trim(),
      description: toNullableDescription(values.description),
      service_id: values.service_id,
      methods: values.methods as RouteMethod[],
      path_match: values.path_match,
      path: values.path,
      priority: values.priority,
      prefix_rewrite: values.path_match === "prefix" && values.prefix_rewrite.trim() ? values.prefix_rewrite.trim() : null,
      auth: values.auth,
      jwt_issuer_id: values.auth === "jwt" ? values.jwt_issuer_id : null,
      policy_ids: [values.policy_rate_limit, values.policy_ip, values.policy_cors, values.policy_webhook, ...keptPolicyIds].filter(
        Boolean,
      ),
      retries: withRetries ? { num_retries: values.num_retries, per_try_timeout_ms: values.per_try_timeout_ms } : null,
    };
    try {
      const response = route
        ? await api.updateRoute(route.id, { ...body, version: route.version })
        : await api.createRoute(environment.id, body);
      await Promise.all([
        queryClient.invalidateQueries({ queryKey: queryKeys.routes(environment.id) }),
        queryClient.invalidateQueries({ queryKey: queryKeys.services(environment.id) }),
        queryClient.invalidateQueries({ queryKey: queryKeys.policies(environment.id) }),
        queryClient.invalidateQueries({ queryKey: queryKeys.jwtIssuers(environment.id) }),
        queryClient.setQueryData(queryKeys.route(response.data.id), response.data),
      ]);
      toast.success(
        `Route ${response.data.name} was ${mode === "create" ? "created" : "saved"}. Publish the configuration to apply it.`,
      );
      reset(toFormValues(response.data, policies));
      router.push("/routes");
    } catch (error) {
      if (isApiError(error) && error.code === "stale_version") {
        setStale(error);
        return;
      }
      if (isApiError(error) && error.code === "route_conflict") {
        setConflicts({ error, items: routeConflicts(error) });
        return;
      }
      if (isApiError(error) && Object.keys(error.fields).length > 0) {
        const { mapped, unmapped } = mapFieldErrors(error, routeFieldResolver(error));
        mapped.forEach(({ field, message }, index) =>
          setError(field as FieldPath<RouteFormValues>, { message }, { shouldFocus: index === 0 }),
        );
        if (unmapped.length > 0 || mapped.length === 0) setFailure({ error, extra: unmapped });
        return;
      }
      setFailure({ error, extra: [] });
    }
  });

  const reload = async () => {
    if (!route) return;
    setReloading(true);
    try {
      const fresh = (await api.getRoute(route.id)).data;
      setRoute(fresh);
      setKeptPolicyIds(unknownPolicyIds(fresh, policies));
      reset(toFormValues(fresh, policies));
      setStale(null);
    } catch (error) {
      setFailure({ error, extra: [] });
    } finally {
      setReloading(false);
    }
  };

  const toggleMethod = (method: string, checked: boolean) => {
    let next: string[];
    if (method === ANY_METHOD) next = checked ? [ANY_METHOD] : [];
    else {
      const base = methods.filter((m) => m !== ANY_METHOD && m !== method);
      next = checked ? [...base, method] : base;
      next.sort((a, b) => ROUTE_METHODS.indexOf(a as never) - ROUTE_METHODS.indexOf(b as never));
    }
    setValue("methods", next, { shouldDirty: true, shouldValidate: true });
  };

  const id = `route-${mode}`;
  const readOnly = !canEdit;
  const serviceList = services.data?.data ?? [];
  const title = mode === "create" ? "New route" : `Edit route ${initial?.name}`;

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
        title={title}
        description={
          <>
            {mode === "create" ? "Create a route in " : "In "}
            <EnvironmentName environment={environment} />. Saved routes are part of the draft; publish the configuration to
            apply them to the gateway.
          </>
        }
      />
      {readOnly ? <p className="text-sm text-text-muted">{editGatewayHint(role)}</p> : null}

      <form onSubmit={submit} noValidate className="grid gap-6 xl:grid-cols-[minmax(0,720px)_minmax(0,1fr)]">
        <fieldset disabled={readOnly || isSubmitting} className="min-w-0 space-y-5">
          {stale ? (
            <div role="alert" className="space-y-2 rounded-md border border-warning/50 bg-warning-subtle p-3 text-sm">
              <p className="font-medium">This route was changed by someone else.</p>
              <p className="text-text-muted">
                {stale.currentVersion ? `It is now at version ${stale.currentVersion}; you edited version ${route?.version}. ` : null}
                Reload to get the latest values, then reapply your changes. Your unsaved edits will be replaced.
              </p>
              <Button type="button" variant="outline" size="sm" onClick={reload} disabled={reloading}>
                {reloading ? <Loader2Icon className="animate-spin" aria-hidden /> : <RefreshCwIcon aria-hidden />}
                Reload latest
              </Button>
            </div>
          ) : null}
          {conflicts ? <ConflictAlert error={conflicts.error} items={conflicts.items} currentId={route?.id} /> : null}
          {failure ? (
            <FormAlert title={`Could not ${mode === "create" ? "create" : "save"} the route`}>
              <p>{describeGatewayError(failure.error)}</p>
              {failure.extra.length > 0 ? (
                <ul className="list-disc pl-4">
                  {failure.extra.map((m) => (
                    <li key={m}>{m}</li>
                  ))}
                </ul>
              ) : null}
              {isApiError(failure.error) && failure.error.requestId ? <RequestId id={failure.error.requestId} /> : null}
            </FormAlert>
          ) : null}

          <div className="grid gap-4 sm:grid-cols-2">
            <Field id={`${id}-name`} label="Name" error={errors.name?.message}>
              <Input {...fieldA11y(`${id}-name`, errors.name?.message)} autoComplete="off" {...register("name")} />
            </Field>
            <Field id={`${id}-service`} label="Service" error={errors.service_id?.message}>
              <Controller
                control={control}
                name="service_id"
                render={({ field }) => (
                  <Select value={field.value} onValueChange={field.onChange} disabled={readOnly || serviceList.length === 0}>
                    <SelectTrigger
                      {...fieldA11y(`${id}-service`, errors.service_id?.message)}
                      className="w-full"
                      onBlur={field.onBlur}
                    >
                      <SelectValue
                        placeholder={
                          services.isPending ? "Loading services…" : serviceList.length === 0 ? "No services yet" : "Choose a service"
                        }
                      />
                    </SelectTrigger>
                    <SelectContent>
                      {serviceList.map((s) => (
                        <SelectItem key={s.id} value={s.id}>
                          {s.name}
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                )}
              />
              {services.data && serviceList.length === 0 ? (
                <p className="text-xs text-text-muted">
                  A route needs a service.{" "}
                  <Link href="/services" className="underline underline-offset-4">
                    Create a service
                  </Link>{" "}
                  first.
                </p>
              ) : null}
            </Field>
          </div>
          <Field id={`${id}-description`} label="Description" optional error={errors.description?.message}>
            <Textarea {...fieldA11y(`${id}-description`, errors.description?.message)} rows={2} {...register("description")} />
          </Field>

          <fieldset
            className="space-y-2"
            aria-describedby={errors.methods?.message ? `${id}-methods-error` : undefined}
            aria-invalid={errors.methods?.message ? true : undefined}
          >
            <legend className="text-sm font-medium">Methods</legend>
            <div className="flex flex-wrap gap-x-4 gap-y-2">
              <label className="flex items-center gap-2 text-sm">
                <Checkbox
                  checked={methods.includes(ANY_METHOD)}
                  onCheckedChange={(checked) => toggleMethod(ANY_METHOD, checked === true)}
                  aria-label="Any method"
                />
                Any method
              </label>
              {ROUTE_METHODS.map((method) => (
                <label key={method} className="flex items-center gap-2 font-mono text-sm">
                  <Checkbox
                    checked={methods.includes(method)}
                    onCheckedChange={(checked) => toggleMethod(method, checked === true)}
                    aria-label={method}
                  />
                  {method}
                </label>
              ))}
            </div>
            <p className="text-xs text-text-muted">Any matches every method and cannot be combined with others.</p>
            {errors.methods?.message ? (
              <p id={`${id}-methods-error`} className="flex items-start gap-1 text-xs text-danger">
                <CircleAlertIcon className="mt-px size-3.5 shrink-0" aria-hidden />
                {errors.methods.message}
              </p>
            ) : null}
          </fieldset>

          <fieldset className="space-y-2">
            <legend className="text-sm font-medium">Match type</legend>
            <Controller
              control={control}
              name="path_match"
              render={({ field }) => (
                <RadioGroup
                  value={field.value}
                  onValueChange={(value) => {
                    field.onChange(value);
                    if (value === "exact") setValue("prefix_rewrite", "", { shouldDirty: true });
                  }}
                  className="gap-2 sm:grid-cols-2"
                  aria-label="Match type"
                >
                  <label className="flex items-start gap-2 rounded-md border p-3 text-sm">
                    <RadioGroupItem value="prefix" aria-label="Prefix" className="mt-0.5" />
                    <span>
                      <span className="font-medium">Prefix</span>
                      <span className="block text-xs text-text-muted">
                        The path and its sub-paths on “/” boundaries (<code className="font-mono">/api</code> matches{" "}
                        <code className="font-mono">/api/x</code>, not <code className="font-mono">/apiv2</code>).
                      </span>
                    </span>
                  </label>
                  <label className="flex items-start gap-2 rounded-md border p-3 text-sm">
                    <RadioGroupItem value="exact" aria-label="Exact" className="mt-0.5" />
                    <span>
                      <span className="font-medium">Exact</span>
                      <span className="block text-xs text-text-muted">Only this exact path.</span>
                    </span>
                  </label>
                </RadioGroup>
              )}
            />
          </fieldset>

          <div className="grid gap-4 sm:grid-cols-[1fr_8rem]">
            <Field
              id={`${id}-path`}
              label="Path"
              error={errors.path?.message}
              hint="Starts with “/”. Letters, digits and . _ ~ - only; no “//”, “.” or “..” segments. Case-sensitive."
            >
              <Input
                {...fieldA11y(`${id}-path`, errors.path?.message, "hint")}
                className="font-mono"
                autoComplete="off"
                spellCheck={false}
                autoCapitalize="none"
                maxLength={600}
                {...register("path")}
              />
            </Field>
            <Field id={`${id}-priority`} label="Priority" error={errors.priority?.message} hint="0–1000, higher first">
              <Input
                {...fieldA11y(`${id}-priority`, errors.priority?.message, "hint")}
                type="number"
                inputMode="numeric"
                min={0}
                max={1000}
                className="tabular-nums"
                {...register("priority", { valueAsNumber: true })}
              />
            </Field>
          </div>
          <LiveProblems id={`${id}-path-live`} label="Path" problems={errors.path ? [] : pathProblems} />

          {pathMatch === "prefix" ? (
            <>
              <Field
                id={`${id}-rewrite`}
                label="Prefix rewrite"
                optional
                error={errors.prefix_rewrite?.message}
                hint="Replaces the matched prefix in the upstream path. “/” strips the prefix. No trailing “/”."
              >
                <Input
                  {...fieldA11y(`${id}-rewrite`, errors.prefix_rewrite?.message, "hint")}
                  className="font-mono"
                  autoComplete="off"
                  spellCheck={false}
                  autoCapitalize="none"
                  maxLength={600}
                  {...register("prefix_rewrite")}
                />
              </Field>
              <LiveProblems id={`${id}-rewrite-live`} label="Rewrite" problems={errors.prefix_rewrite ? [] : rewriteProblems} />
            </>
          ) : null}

          <RouteSecurityFields
            id={id}
            form={form}
            readOnly={readOnly}
            policies={policies}
            policiesPending={policiesQuery.isPending && initialPolicies.length === 0}
            issuers={issuers}
            issuersPending={issuersQuery.isPending}
            canRetry={canRetry}
            problems={securityProblems}
            keptPolicyCount={keptPolicyIds.length}
          />

          {!readOnly ? (
            <div className="sticky bottom-0 -mx-3 flex justify-end gap-2 border-t bg-background p-3 md:static md:mx-0 md:border-0 md:p-0">
              <Button type="button" variant="outline" onClick={() => router.push("/routes")}>
                Cancel
              </Button>
              <Button type="submit" disabled={isSubmitting || reloading || Boolean(stale)}>
                {isSubmitting ? <Loader2Icon className="animate-spin" aria-hidden /> : null}
                {isSubmitting ? "Saving…" : mode === "create" ? "Create route" : "Save changes"}
              </Button>
            </div>
          ) : null}
        </fieldset>

        <aside aria-labelledby={`${id}-preview-heading`} className="min-w-0 xl:sticky xl:top-[calc(var(--topbar-height)+16px)] xl:self-start">
          <div className="space-y-3 rounded-lg border bg-surface-1 p-4 text-sm">
            <h2 id={`${id}-preview-heading`} className="text-base font-medium">
              Preview
            </h2>
            <div className="space-y-1">
              <p className="text-xs text-text-muted">Gateway URL</p>
              {pathProblems.length === 0 ? (
                <p className="font-mono text-dense break-all" data-testid="gateway-url-preview">
                  {gatewayUrl(environment.gateway_hostname, path)}
                  {pathMatch === "prefix" ? <span className="text-text-muted">{path === "/" ? "…" : "/…"}</span> : null}
                </p>
              ) : (
                <p className="text-text-muted">Enter a valid path to see the URL.</p>
              )}
            </div>
            <div className="space-y-1">
              <p className="text-xs text-text-muted">Matches</p>
              <div className="flex flex-wrap items-center gap-2">
                {methods.length > 0 ? <MethodList methods={methods} /> : <span className="text-text-muted">No methods</span>}
                <span>
                  {pathMatch === "prefix" ? "requests to this path and its sub-paths" : "requests to exactly this path"}
                </span>
              </div>
            </div>
            {pathMatch === "prefix" && rewrite.trim() && rewriteProblems.length === 0 && pathProblems.length === 0 ? (
              <div className="space-y-1">
                <p className="text-xs text-text-muted">Upstream path</p>
                <p className="font-mono text-dense break-all">
                  {path === "/" ? "/x" : `${path}/x`} → {rewriteExample(path, rewrite.trim(), path === "/" ? "/x" : `${path}/x`)}
                </p>
              </div>
            ) : null}
            <div className="space-y-1">
              <p className="text-xs text-text-muted">Security</p>
              <SecuritySummary
                auth={auth}
                issuerName={issuers.find((i) => i.id === jwtIssuerId)?.name}
                policies={[rateLimitId, ipId, corsId, webhookId]
                  .map((pid) => policyById.get(pid))
                  .filter((p): p is Policy => Boolean(p))}
                retries={retriesEnabled && canRetry}
              />
            </div>
            <div className="space-y-1">
              <p className="text-xs text-text-muted">Collision check</p>
              {conflicts ? (
                <p className="flex items-center gap-1 text-danger">
                  <CircleAlertIcon className="size-4" aria-hidden /> Conflicts with {conflicts.items.length} route
                  {conflicts.items.length === 1 ? "" : "s"}
                </p>
              ) : (
                <p className="flex items-center gap-1 text-text-muted">
                  <CheckCircle2Icon className="size-4" aria-hidden /> Checked by the server when you save.
                </p>
              )}
            </div>
          </div>
        </aside>
      </form>
    </>
  );
}

function LiveProblems({ id, label, problems }: { id: string; label: string; problems: string[] }) {
  return (
    <div id={id} aria-live="polite" className="text-xs">
      {problems.length > 0 ? (
        <ul className="space-y-0.5 text-warning" aria-label={`${label} problems`}>
          {problems.map((p) => (
            <li key={p} className="flex items-start gap-1">
              <CircleAlertIcon className="mt-px size-3.5 shrink-0" aria-hidden />
              {p}
            </li>
          ))}
        </ul>
      ) : null}
    </div>
  );
}

function ConflictAlert({ error, items, currentId }: { error: ApiError; items: RouteConflictDetail[]; currentId?: string }) {
  return (
    <div role="alert" className="space-y-2 rounded-md border border-danger/40 bg-danger-subtle p-3 text-sm">
      <p className="flex items-center gap-1 font-medium">
        <CircleAlertIcon className="size-4 text-danger" aria-hidden /> Route conflict
      </p>
      <p className="text-text-muted">
        {error.message} Change the priority, path, match type or methods so the routes no longer match the same requests.
      </p>
      <ul className="space-y-1">
        {items
          .filter((c) => c.route_id !== currentId)
          .map((c) => (
            <li key={c.route_id} className="flex flex-wrap items-center gap-2">
              <Link href={`/routes/${encodeURIComponent(c.route_id)}`} className="font-medium underline underline-offset-4">
                {c.name}
              </Link>
              <code className="font-mono text-xs">{c.path}</code>
              <span className="text-xs text-text-muted">
                {c.path_match}, priority {c.priority}, overlapping
              </span>
              <MethodList methods={c.overlapping_methods} />
            </li>
          ))}
      </ul>
      {error.requestId ? <RequestId id={error.requestId} /> : null}
    </div>
  );
}
