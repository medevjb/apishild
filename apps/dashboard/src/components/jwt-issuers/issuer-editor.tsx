"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { ArrowLeftIcon, CircleAlertIcon, Loader2Icon, RefreshCwIcon } from "lucide-react";
import Link from "next/link";
import { useParams, useRouter } from "next/navigation";
import { useState } from "react";
import { Controller, useForm, useWatch, type FieldPath } from "react-hook-form";
import { toast } from "sonner";

import { RequestId } from "@/components/feedback/copy-button";
import { PageHeader } from "@/components/feedback/page-header";
import { EmptyState, ErrorState } from "@/components/feedback/states";
import { Field, FormAlert, fieldA11y } from "@/components/forms/field";
import { StaleAlert } from "@/components/forms/stale-alert";
import { EnvironmentGate, EnvironmentName } from "@/components/gateway/environment-gate";
import { UsedByRoutes } from "@/components/policies/used-by-routes";
import { useWorkspace } from "@/components/workspace-provider";
import { Button } from "@/components/ui/button";
import { Checkbox } from "@/components/ui/checkbox";
import { Input } from "@/components/ui/input";
import { Skeleton } from "@/components/ui/skeleton";
import { Textarea } from "@/components/ui/textarea";
import { ApiError, detailReason, isApiError } from "@/lib/api/errors";
import { api } from "@/lib/api/endpoints";
import type { CreateJwtIssuerRequest, Environment, JwtAlgorithm, JwtIssuer, UpdateJwtIssuerRequest } from "@/lib/api/types";
import { shortDigest } from "@/lib/format";
import { describeGatewayError, mapFieldErrors, resolveIssuerField } from "@/lib/form-errors";
import { queryKeys } from "@/lib/queries";
import { canManageSecurity, manageSecurityHint } from "@/lib/rbac";
import { JWT_ALGORITHMS, jwksReasonText, splitLines } from "@/lib/security";
import { toNullableDescription } from "@/lib/validation";
import { ISSUER_LIMITS, issuerSchema, parseJwks, type IssuerFormValues } from "@/lib/validation-security";

import { JwksSourceStatus } from "./jwks-status";

/** `/jwt-issuers/new` and `/jwt-issuers/{id}`: issuer form, stored keys and "Refresh keys". */
export function IssuerEditor({ mode }: { mode: "create" | "edit" }) {
  const params = useParams<{ issuerId?: string }>();
  return (
    <div className="space-y-4">
      <EnvironmentGate>
        {(environment) =>
          mode === "create" ? (
            <IssuerPage key={environment.id} environment={environment} />
          ) : (
            <ExistingIssuer key={params.issuerId} environment={environment} issuerId={params.issuerId ?? ""} />
          )
        }
      </EnvironmentGate>
    </div>
  );
}

function BackLink() {
  return (
    <div>
      <Button asChild variant="ghost" size="sm" className="-ml-2">
        <Link href="/jwt-issuers">
          <ArrowLeftIcon aria-hidden /> JWT issuers
        </Link>
      </Button>
    </div>
  );
}

function ExistingIssuer({ environment, issuerId }: { environment: Environment; issuerId: string }) {
  const { role } = useWorkspace();
  const issuer = useQuery({
    queryKey: queryKeys.jwtIssuer(issuerId),
    queryFn: ({ signal }) => api.getJwtIssuer(issuerId, signal).then((r) => r.data),
    enabled: Boolean(issuerId),
  });
  if (issuer.isPending) {
    return (
      <div className="space-y-3" aria-busy="true">
        <span className="sr-only" role="status">
          Loading issuer…
        </span>
        <Skeleton className="h-8 w-64" />
        <Skeleton className="h-64 w-full max-w-3xl" />
      </div>
    );
  }
  if (issuer.isError) {
    return (
      <>
        <BackLink />
        <ErrorState error={issuer.error} onRetry={() => void issuer.refetch()} role={role} what="This issuer" />
      </>
    );
  }
  if (issuer.data.environment_id !== environment.id) {
    return (
      <EmptyState
        title="This issuer belongs to another environment."
        description="Switch to its environment in the top bar to view it, or go back to the issuers of this environment."
        action={
          <Button asChild size="sm" variant="outline">
            <Link href="/jwt-issuers">Back to JWT issuers</Link>
          </Button>
        }
      />
    );
  }
  // Keyed by id only: a key refresh bumps `version` without discarding unsaved form edits.
  return <IssuerPage key={issuer.data.id} environment={environment} initial={issuer.data} />;
}

function toValues(issuer?: JwtIssuer): IssuerFormValues {
  return {
    name: issuer?.name ?? "",
    description: issuer?.description ?? "",
    issuer: issuer?.issuer ?? "",
    audiences: issuer?.audiences.join("\n") ?? "",
    algorithms: issuer ? [...issuer.algorithms] : ["RS256"],
    clock_skew_seconds: issuer?.clock_skew_seconds ?? ISSUER_LIMITS.clockSkew.default,
    jwks_source: issuer?.jwks_source ?? "url",
    jwks_url: issuer?.jwks_url ?? "",
    jwks: "",
  };
}

function IssuerPage({ environment, initial }: { environment: Environment; initial?: JwtIssuer }) {
  const mode = initial ? "edit" : "create";
  const { role } = useWorkspace();
  const canManage = canManageSecurity(role);
  const router = useRouter();
  const queryClient = useQueryClient();
  const [issuer, setIssuer] = useState(initial);
  const [stale, setStale] = useState<ApiError | null>(null);
  const [failure, setFailure] = useState<{ error: unknown; extra: string[] } | null>(null);
  const [reloading, setReloading] = useState(false);

  const form = useForm<IssuerFormValues>({
    resolver: (values, context, options) =>
      zodResolver(
        issuerSchema({
          // Editing an inline issuer without pasting a new JWKS keeps the stored keys.
          requireInlineJwks: !issuer || issuer.jwks_source !== "inline",
        }),
      )(values, context, options),
    defaultValues: toValues(initial),
    mode: "onBlur",
  });
  const {
    register,
    control,
    handleSubmit,
    setError,
    reset,
    formState: { errors, isSubmitting },
  } = form;
  const source = useWatch({ control, name: "jwks_source" });

  const submit = handleSubmit(async (values) => {
    setFailure(null);
    setStale(null);
    const parsed = values.jwks_source === "inline" && values.jwks.trim() ? parseJwks(values.jwks) : null;
    const jwks = parsed && "jwks" in parsed ? parsed.jwks : undefined;
    const common = {
      name: values.name.trim(),
      description: toNullableDescription(values.description),
      issuer: values.issuer.trim(),
      audiences: splitLines(values.audiences),
      algorithms: JWT_ALGORITHMS.filter((a) => values.algorithms.includes(a)),
      clock_skew_seconds: values.clock_skew_seconds,
      jwks_source: values.jwks_source,
    };
    try {
      let saved: JwtIssuer;
      if (issuer) {
        const body: UpdateJwtIssuerRequest = { ...common, version: issuer.version };
        if (values.jwks_source === "url") {
          // A new or changed URL is fetched synchronously by the server; an unchanged one is not resent.
          if (issuer.jwks_source !== "url" || values.jwks_url !== issuer.jwks_url) body.jwks_url = values.jwks_url;
        } else {
          if (jwks) body.jwks = jwks;
          if (issuer.jwks_source === "url") body.jwks_url = null;
        }
        saved = (await api.updateJwtIssuer(issuer.id, body)).data;
      } else {
        const body: CreateJwtIssuerRequest =
          values.jwks_source === "url" ? { ...common, jwks_url: values.jwks_url } : { ...common, jwks };
        saved = (await api.createJwtIssuer(environment.id, body)).data;
      }
      queryClient.setQueryData(queryKeys.jwtIssuer(saved.id), saved);
      await queryClient.invalidateQueries({ queryKey: queryKeys.jwtIssuers(environment.id) });
      toast.success(
        `Issuer ${saved.name} was ${mode === "create" ? "created" : "saved"} with ${saved.jwks_key_count} signing key${saved.jwks_key_count === 1 ? "" : "s"}.${saved.route_count > 0 ? " Publish the configuration to apply it." : ""}`,
      );
      router.push("/jwt-issuers");
    } catch (error) {
      if (!isApiError(error)) {
        setFailure({ error, extra: [] });
        return;
      }
      if (error.code === "stale_version") {
        setStale(error);
        return;
      }
      if (error.code === "conflict") {
        setError("issuer", { message: error.message || "An issuer with this iss value already exists here." }, { shouldFocus: true });
        return;
      }
      const reason = jwksReasonText(detailReason(error));
      if ((error.code === "jwks_fetch_failed" || error.code === "jwks_invalid") && Object.keys(error.fields).length === 0) {
        const field = error.code === "jwks_fetch_failed" ? "jwks_url" : "jwks";
        setError(field, { message: [error.message, reason].filter(Boolean).join(" ") }, { shouldFocus: true });
        return;
      }
      if (Object.keys(error.fields).length > 0) {
        const { mapped, unmapped } = mapFieldErrors(error, resolveIssuerField);
        mapped.forEach(({ field, message }, index) => {
          let text = message;
          if ((field === "jwks_url" || field === "jwks") && reason && !text.includes(reason)) text = `${text} ${reason}`;
          if (error.code === "jwks_invalid" && typeof error.details.dropped === "number" && error.details.dropped > 0) {
            text = `${text} ${error.details.dropped} key${error.details.dropped === 1 ? " was" : "s were"} dropped (private, symmetric or unsupported).`;
          }
          setError(field as FieldPath<IssuerFormValues>, { message: text }, { shouldFocus: index === 0 });
        });
        if (unmapped.length > 0 || mapped.length === 0) setFailure({ error, extra: unmapped });
        return;
      }
      setFailure({ error, extra: [] });
    }
  });

  const reload = async () => {
    if (!issuer) return;
    setReloading(true);
    try {
      const fresh = (await api.getJwtIssuer(issuer.id)).data;
      setIssuer(fresh);
      reset(toValues(fresh));
      setStale(null);
    } catch (error) {
      setFailure({ error, extra: [] });
    } finally {
      setReloading(false);
    }
  };

  const id = `issuer-${mode}`;
  const readOnly = !canManage;
  const algorithmsError = errors.algorithms?.message ?? errors.algorithms?.root?.message;

  return (
    <>
      <BackLink />
      <PageHeader
        title={mode === "create" ? "New issuer" : `Edit issuer ${initial?.name}`}
        description={
          <>
            {mode === "create" ? "Add a JWT issuer to " : "In "}
            <EnvironmentName environment={environment} />. Routes with JWT authentication accept tokens whose iss, aud and
            signature match. Changes reach the gateway on the next publish.
          </>
        }
      />
      {readOnly ? <p className="text-sm text-text-muted">{manageSecurityHint(role, "change JWT issuers")}</p> : null}

      <div className="grid gap-6 xl:grid-cols-[minmax(0,720px)_minmax(0,1fr)]">
        <form onSubmit={submit} noValidate className="min-w-0">
          <fieldset disabled={readOnly || isSubmitting} className="min-w-0 space-y-5">
            {stale ? <StaleAlert what="issuer" error={stale} version={issuer?.version} reloading={reloading} onReload={reload} /> : null}
            {failure ? (
              <FormAlert title={`Could not ${mode === "create" ? "create" : "save"} the issuer`}>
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

            <Field id={`${id}-name`} label="Name" error={errors.name?.message}>
              <Input {...fieldA11y(`${id}-name`, errors.name?.message)} autoComplete="off" {...register("name")} />
            </Field>
            <Field id={`${id}-description`} label="Description" optional error={errors.description?.message}>
              <Textarea {...fieldA11y(`${id}-description`, errors.description?.message)} rows={2} {...register("description")} />
            </Field>
            <Field
              id={`${id}-issuer`}
              label="Issuer (iss)"
              error={errors.issuer?.message}
              hint="The exact iss claim value, including any trailing slash. Unique in this environment."
            >
              <Input
                {...fieldA11y(`${id}-issuer`, errors.issuer?.message, "hint")}
                className="font-mono"
                autoComplete="off"
                spellCheck={false}
                autoCapitalize="none"
                placeholder="https://idp.example.com/"
                {...register("issuer")}
              />
            </Field>
            <Field
              id={`${id}-audiences`}
              label="Audiences (aud)"
              error={errors.audiences?.message}
              hint={`One per line, up to ${ISSUER_LIMITS.audiences}. A token must name at least one of them.`}
            >
              <Textarea
                {...fieldA11y(`${id}-audiences`, errors.audiences?.message, "hint")}
                rows={2}
                className="font-mono"
                spellCheck={false}
                autoCapitalize="none"
                {...register("audiences")}
              />
            </Field>

            <fieldset
              className="space-y-2"
              aria-describedby={`${id}-algorithms-hint${algorithmsError ? ` ${id}-algorithms-error` : ""}`}
              aria-invalid={algorithmsError ? true : undefined}
            >
              <legend className="text-sm font-medium">Allowed algorithms</legend>
              <p id={`${id}-algorithms-hint`} className="text-xs text-text-muted">
                Only keys compatible with these algorithms are kept. “none” and HMAC (HS*) are never accepted.
              </p>
              <Controller
                control={control}
                name="algorithms"
                render={({ field }) => (
                  <div className="flex flex-wrap gap-x-4 gap-y-2">
                    {JWT_ALGORITHMS.map((alg) => (
                      <label key={alg} className="flex items-center gap-2 font-mono text-sm">
                        <Checkbox
                          checked={field.value.includes(alg)}
                          onCheckedChange={(checked) => {
                            const next = checked ? [...field.value, alg] : field.value.filter((a) => a !== alg);
                            field.onChange(JWT_ALGORITHMS.filter((a: JwtAlgorithm) => next.includes(a)));
                          }}
                          onBlur={field.onBlur}
                          aria-label={alg}
                        />
                        {alg}
                      </label>
                    ))}
                  </div>
                )}
              />
              {algorithmsError ? (
                <p id={`${id}-algorithms-error`} className="flex items-start gap-1 text-xs text-danger">
                  <CircleAlertIcon className="mt-px size-3.5 shrink-0" aria-hidden />
                  {algorithmsError}
                </p>
              ) : null}
            </fieldset>

            <Field
              id={`${id}-skew`}
              label="Clock skew (seconds)"
              error={errors.clock_skew_seconds?.message}
              hint={`${ISSUER_LIMITS.clockSkew.min}–${ISSUER_LIMITS.clockSkew.max} s tolerance for exp and nbf.`}
            >
              <Input
                {...fieldA11y(`${id}-skew`, errors.clock_skew_seconds?.message, "hint")}
                type="number"
                inputMode="numeric"
                min={ISSUER_LIMITS.clockSkew.min}
                max={ISSUER_LIMITS.clockSkew.max}
                className="max-w-40 tabular-nums"
                {...register("clock_skew_seconds", { valueAsNumber: true })}
              />
            </Field>

            <fieldset className="space-y-2">
              <legend className="text-sm font-medium">Signing keys (JWKS)</legend>
              <div className="grid gap-2 sm:grid-cols-2">
                {(
                  [
                    ["url", "Fetch from a URL", "APIShield fetches the JWKS over https (public addresses only) now, on Refresh keys, and every 15 minutes."],
                    ["inline", "Paste a JWKS", "Paste the public JWKS JSON. Private and symmetric keys are removed before storage."],
                  ] as const
                ).map(([value, label, description]) => (
                  <label key={value} className="flex items-start gap-2 rounded-md border p-3 text-sm">
                    <input type="radio" value={value} className="mt-1 accent-[var(--primary)]" {...register("jwks_source")} />
                    <span>
                      <span className="font-medium">{label}</span>
                      <span className="block text-xs text-text-muted">{description}</span>
                    </span>
                  </label>
                ))}
              </div>
              {source === "url" ? (
                <Field
                  id={`${id}-jwks-url`}
                  label="JWKS URL"
                  error={errors.jwks_url?.message}
                  hint="https only, port 443. Saving fetches it immediately; nothing is saved if the fetch fails."
                >
                  <Input
                    {...fieldA11y(`${id}-jwks-url`, errors.jwks_url?.message, "hint")}
                    className="font-mono"
                    type="url"
                    autoComplete="off"
                    spellCheck={false}
                    autoCapitalize="none"
                    maxLength={ISSUER_LIMITS.urlMax}
                    placeholder="https://idp.example.com/.well-known/jwks.json"
                    {...register("jwks_url")}
                  />
                </Field>
              ) : (
                <Field
                  id={`${id}-jwks`}
                  label="JWKS JSON"
                  error={errors.jwks?.message}
                  hint={
                    issuer?.jwks_source === "inline"
                      ? `Leave empty to keep the ${issuer.jwks_key_count} stored key${issuer.jwks_key_count === 1 ? "" : "s"}. Up to 64 KiB.`
                      : 'A JSON object with a "keys" array. Up to 64 KiB.'
                  }
                >
                  <Textarea
                    {...fieldA11y(`${id}-jwks`, errors.jwks?.message, "hint")}
                    rows={8}
                    className="font-mono text-xs"
                    spellCheck={false}
                    autoCapitalize="none"
                    placeholder='{"keys": [{"kty": "RSA", "kid": "…", "n": "…", "e": "AQAB"}]}'
                    {...register("jwks")}
                  />
                </Field>
              )}
            </fieldset>

            {!readOnly ? (
              <div className="sticky bottom-0 -mx-3 flex justify-end gap-2 border-t bg-background p-3 md:static md:mx-0 md:border-0 md:p-0">
                <Button type="button" variant="outline" onClick={() => router.push("/jwt-issuers")}>
                  Cancel
                </Button>
                <Button type="submit" disabled={isSubmitting || reloading || Boolean(stale)}>
                  {isSubmitting ? <Loader2Icon className="animate-spin" aria-hidden /> : null}
                  {isSubmitting ? "Saving…" : mode === "create" ? "Create issuer" : "Save changes"}
                </Button>
              </div>
            ) : null}
          </fieldset>
        </form>

        {issuer ? (
          <IssuerKeysPanel
            environmentId={environment.id}
            issuer={issuer}
            canManage={canManage}
            onIssuerChange={(fresh) => {
              setIssuer(fresh);
              queryClient.setQueryData(queryKeys.jwtIssuer(fresh.id), fresh);
              void queryClient.invalidateQueries({ queryKey: queryKeys.jwtIssuers(environment.id) });
            }}
          />
        ) : null}
      </div>
    </>
  );
}

type RefreshResult = { kind: "ok"; changed: boolean; count: number } | { kind: "error"; error: unknown };

/** Stored public keys (kid/alg) plus the "Refresh keys" action for url-sourced issuers. */
function IssuerKeysPanel({
  environmentId,
  issuer,
  canManage,
  onIssuerChange,
}: {
  environmentId: string;
  issuer: JwtIssuer;
  canManage: boolean;
  onIssuerChange: (issuer: JwtIssuer) => void;
}) {
  const [refreshing, setRefreshing] = useState(false);
  const [result, setResult] = useState<RefreshResult | null>(null);

  const refresh = async () => {
    setRefreshing(true);
    setResult(null);
    try {
      const fresh = (await api.refreshJwtIssuerKeys(issuer.id)).data;
      const changed = fresh.jwks_digest !== issuer.jwks_digest;
      onIssuerChange(fresh);
      setResult({ kind: "ok", changed, count: fresh.jwks_key_count });
      toast.success(
        changed
          ? `Keys of ${fresh.name} were refreshed and changed. Publish the configuration to use them.`
          : `Keys of ${fresh.name} were refreshed; they did not change.`,
      );
    } catch (error) {
      setResult({ kind: "error", error });
      // A failed fetch records `jwks_last_error` and keeps the stored keys: show the new state.
      try {
        onIssuerChange((await api.getJwtIssuer(issuer.id)).data);
      } catch {
        // keep the current view
      }
    } finally {
      setRefreshing(false);
    }
  };

  return (
    <aside aria-labelledby="issuer-keys-heading" className="min-w-0 space-y-3 rounded-lg border bg-surface-1 p-4 text-sm xl:self-start">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <h2 id="issuer-keys-heading" className="text-base font-medium">
          Stored signing keys
        </h2>
        {canManage && issuer.jwks_source === "url" ? (
          <Button type="button" size="sm" variant="outline" onClick={refresh} disabled={refreshing}>
            {refreshing ? <Loader2Icon className="animate-spin" aria-hidden /> : <RefreshCwIcon aria-hidden />}
            {refreshing ? "Refreshing…" : "Refresh keys"}
          </Button>
        ) : null}
      </div>
      <JwksSourceStatus issuer={issuer} />
      <div aria-live="polite">
        {result?.kind === "ok" ? (
          <p className="rounded-md border border-success/30 bg-success-subtle p-2" data-testid="refresh-result">
            Fetched {result.count} key{result.count === 1 ? "" : "s"}.{" "}
            {result.changed ? "The keys changed; publish the configuration to apply them." : "The keys did not change."}
          </p>
        ) : result?.kind === "error" ? (
          <div role="alert" className="space-y-1 rounded-md border border-danger/40 bg-danger-subtle p-2" data-testid="refresh-result">
            <p className="font-medium">Could not refresh the keys. The stored keys are kept.</p>
            <p className="text-text-muted">
              {isApiError(result.error) && result.error.code === "jwks_source_inline"
                ? "This issuer uses a pasted JWKS; paste new keys in the form instead."
                : isApiError(result.error)
                  ? [result.error.message, jwksReasonText(detailReason(result.error))].filter(Boolean).join(" ")
                  : "Something went wrong."}
            </p>
            {isApiError(result.error) && result.error.requestId ? <RequestId id={result.error.requestId} /> : null}
          </div>
        ) : null}
      </div>
      {issuer.jwks.keys.length > 0 ? (
        <table className="w-full text-left text-xs">
          <caption className="sr-only">Signing keys of {issuer.name}</caption>
          <thead className="text-text-muted">
            <tr>
              <th scope="col" className="py-1 pr-2 font-medium">
                Key ID (kid)
              </th>
              <th scope="col" className="py-1 pr-2 font-medium">
                Algorithm
              </th>
              <th scope="col" className="py-1 font-medium">
                Type
              </th>
            </tr>
          </thead>
          <tbody>
            {issuer.jwks.keys.map((key, index) => (
              <tr key={`${key.kid ?? "nokid"}-${key.alg ?? ""}-${index}`} className="border-t">
                <td className="py-1 pr-2 font-mono break-all">{key.kid ?? <span className="text-text-muted">none</span>}</td>
                <td className="py-1 pr-2 font-mono">{key.alg ?? "—"}</td>
                <td className="py-1 font-mono">
                  {key.kty}
                  {key.crv ? ` ${key.crv}` : ""}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      ) : (
        <p className="text-text-muted">No keys stored.</p>
      )}
      <p className="text-xs text-text-muted">
        Digest <code className="font-mono">{shortDigest(issuer.jwks_digest)}</code>. The gateway uses the keys of the published
        configuration; refreshed keys apply after the next publish.
      </p>
      <div className="border-t pt-3">
        <UsedByRoutes
          environmentId={environmentId}
          count={issuer.route_count}
          what="issuer"
          match={(route) => route.jwt_issuer_id === issuer.id}
        />
      </div>
    </aside>
  );
}
