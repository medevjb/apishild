"use client";

import { CircleAlertIcon } from "lucide-react";
import Link from "next/link";
import { Controller, useWatch, type UseFormReturn } from "react-hook-form";

import { Field, fieldA11y } from "@/components/forms/field";
import { NativeSelect } from "@/components/forms/native-select";
import { RouteSecurityBadges } from "@/components/gateway/security-badges";
import { Checkbox } from "@/components/ui/checkbox";
import { Input } from "@/components/ui/input";
import { RadioGroup, RadioGroupItem } from "@/components/ui/radio-group";
import type { JwtIssuer, Policy, PolicyType, RouteAuth } from "@/lib/api/types";
import { POLICY_TYPE_LABELS, policySummary, WEBHOOK_PROVIDER_LABELS } from "@/lib/security";
import { RETRY_LIMITS, type RouteFormValues } from "@/lib/validation";

const AUTH_OPTIONS: { value: RouteAuth; label: string; description: string }[] = [
  { value: "none", label: "None", description: "Anyone who can reach the gateway can call this route." },
  {
    value: "api_key",
    label: "API key",
    description: "Clients send a consumer's key in the X-API-Key header. Keys are checked at the gateway; no publish needed for new keys.",
  },
  {
    value: "jwt",
    label: "JWT",
    description: "Clients send Authorization: Bearer <token>, verified against the issuer's keys (never from a query parameter).",
  },
];

const POLICY_FIELDS: {
  type: PolicyType;
  field: "policy_rate_limit" | "policy_ip" | "policy_cors" | "policy_webhook";
  label: string;
}[] = [
  { type: "ip", field: "policy_ip", label: "IP policy" },
  { type: "cors", field: "policy_cors", label: "CORS policy" },
  { type: "webhook_signature", field: "policy_webhook", label: "Signed-webhook policy" },
  { type: "rate_limit", field: "policy_rate_limit", label: "Rate limit policy" },
];

/**
 * Authentication, policy attachments (one per type) and retries for the route editor
 * (docs/openapi.yaml 0.3.0 `Route.auth`, `jwt_issuer_id`, `policy_ids`, `retries`; 0.5.0 adds
 * `webhook_signature` policies).
 */
export function RouteSecurityFields({
  id,
  form,
  readOnly,
  policies,
  policiesPending,
  issuers,
  issuersPending,
  canRetry,
  problems,
  keptPolicyCount,
}: {
  id: string;
  form: UseFormReturn<RouteFormValues>;
  readOnly: boolean;
  policies: readonly Policy[];
  policiesPending: boolean;
  issuers: readonly JwtIssuer[];
  issuersPending: boolean;
  canRetry: boolean;
  problems: string[];
  keptPolicyCount: number;
}) {
  const {
    control,
    register,
    formState: { errors },
  } = form;
  const [auth, retriesEnabled, webhookId] = useWatch({ control, name: ["auth", "retries_enabled", "policy_webhook"] });
  const webhookPolicy = policies.find((p) => p.id === webhookId);
  const policiesError = errors.root?.policies?.message;

  return (
    <>
      <fieldset className="space-y-2" aria-describedby={errors.auth?.message ? `${id}-auth-error` : undefined}>
        <legend className="text-sm font-medium">Authentication</legend>
        <Controller
          control={control}
          name="auth"
          render={({ field }) => (
            <RadioGroup value={field.value} onValueChange={field.onChange} className="gap-2" aria-label="Authentication">
              {AUTH_OPTIONS.map((option) => (
                <label key={option.value} className="flex items-start gap-2 rounded-md border p-3 text-sm">
                  <RadioGroupItem value={option.value} aria-label={option.label} className="mt-0.5" />
                  <span>
                    <span className="font-medium">{option.label}</span>
                    <span className="block text-xs text-text-muted">{option.description}</span>
                  </span>
                </label>
              ))}
            </RadioGroup>
          )}
        />
        {errors.auth?.message ? (
          <p id={`${id}-auth-error`} className="flex items-start gap-1 text-xs text-danger">
            <CircleAlertIcon className="mt-px size-3.5 shrink-0" aria-hidden />
            {errors.auth.message}
          </p>
        ) : null}
        {auth === "jwt" ? (
          <Field id={`${id}-issuer`} label="JWT issuer" error={errors.jwt_issuer_id?.message}>
            <NativeSelect
              {...fieldA11y(`${id}-issuer`, errors.jwt_issuer_id?.message)}
              disabled={readOnly || issuers.length === 0}
              {...register("jwt_issuer_id")}
            >
              <option value="">{issuersPending ? "Loading issuers…" : issuers.length === 0 ? "No issuers yet" : "Choose an issuer"}</option>
              {issuers.map((issuer) => (
                <option key={issuer.id} value={issuer.id}>
                  {issuer.name} ({issuer.issuer})
                </option>
              ))}
            </NativeSelect>
            {!issuersPending && issuers.length === 0 ? (
              <p className="text-xs text-text-muted">
                JWT authentication needs an issuer.{" "}
                <Link href="/jwt-issuers/new" className="underline underline-offset-4">
                  Create an issuer
                </Link>{" "}
                first.
              </p>
            ) : null}
          </Field>
        ) : null}
      </fieldset>

      <fieldset className="space-y-3" aria-describedby={`${id}-policies-hint${policiesError ? ` ${id}-policies-error` : ""}`}>
        <legend className="text-sm font-medium">Policies</legend>
        <p id={`${id}-policies-hint`} className="text-xs text-text-muted">
          At most one policy of each type. The gateway applies them in this order: IP allow/deny, then CORS, then
          authentication, then the signed-webhook check, then the rate limit. Policies are configuration: they apply on the
          next publish.{" "}
          <Link href="/policies" className="underline underline-offset-4">
            Manage policies
          </Link>
        </p>
        <div className="grid gap-3 sm:grid-cols-2">
          {POLICY_FIELDS.map(({ type, field, label }) => {
            const options = policies.filter((p) => p.type === type);
            const error = errors[field]?.message;
            return (
              <Field key={type} id={`${id}-${field}`} label={label} error={error}>
                <NativeSelect {...fieldA11y(`${id}-${field}`, error)} disabled={readOnly || policiesPending} {...register(field)}>
                  <option value="">{policiesPending ? "Loading…" : "None"}</option>
                  {options.map((p) => (
                    <option key={p.id} value={p.id}>
                      {p.name} ({policySummary(p)})
                    </option>
                  ))}
                </NativeSelect>
              </Field>
            );
          })}
        </div>
        <p data-testid="route-webhook-status" className="text-xs text-text-muted">
          {webhookPolicy?.type === "webhook_signature" ? (
            <>
              <strong className="text-foreground">Signature verified.</strong> Requests without a valid{" "}
              {WEBHOOK_PROVIDER_LABELS[webhookPolicy.config.provider]} signature are rejected with 401 and never reach the
              upstream.
            </>
          ) : (
            <>
              No signed-webhook policy: if this route receives webhooks, it is plain routing and does not check signatures.
              Anyone who knows the URL can post to the upstream.
            </>
          )}
        </p>
        {keptPolicyCount > 0 ? (
          <p className="text-xs text-text-muted">
            {keptPolicyCount} attached polic{keptPolicyCount === 1 ? "y is" : "ies are"} not in the list and will be kept.
          </p>
        ) : null}
        {policiesError ? (
          <p id={`${id}-policies-error`} className="flex items-start gap-1 text-xs text-danger">
            <CircleAlertIcon className="mt-px size-3.5 shrink-0" aria-hidden />
            {policiesError}
          </p>
        ) : null}
        <div aria-live="polite" className="text-xs">
          {problems.length > 0 ? (
            <ul className="space-y-0.5 text-warning" aria-label="Policy problems">
              {problems.map((p) => (
                <li key={p} className="flex items-start gap-1">
                  <CircleAlertIcon className="mt-px size-3.5 shrink-0" aria-hidden />
                  {p}
                </li>
              ))}
            </ul>
          ) : null}
        </div>
      </fieldset>

      <fieldset className="space-y-2">
        <legend className="text-sm font-medium">Retries</legend>
        <label htmlFor={`${id}-retries`} className="flex items-start gap-2 text-sm">
          <Controller
            control={control}
            name="retries_enabled"
            render={({ field }) => (
              <Checkbox
                id={`${id}-retries`}
                checked={field.value && canRetry}
                disabled={readOnly || !canRetry}
                onCheckedChange={(checked) => field.onChange(checked === true)}
                aria-describedby={`${id}-retries-hint${errors.retries_enabled?.message ? ` ${id}-retries-error` : ""}`}
                aria-invalid={errors.retries_enabled?.message ? true : undefined}
                className="mt-0.5"
              />
            )}
          />
          <span>
            Retry failed requests
            <span id={`${id}-retries-hint`} className="block text-xs text-text-muted">
              Retries on 5xx, connection reset or connect failure. Only for routes whose methods are GET, HEAD or OPTIONS
              (not Any), because retrying other methods could repeat a change.
              {!canRetry ? " Unavailable for the selected methods; no retries will be saved." : null}
            </span>
          </span>
        </label>
        {errors.retries_enabled?.message ? (
          <p id={`${id}-retries-error`} className="flex items-start gap-1 text-xs text-danger">
            <CircleAlertIcon className="mt-px size-3.5 shrink-0" aria-hidden />
            {errors.retries_enabled.message}
          </p>
        ) : null}
        {retriesEnabled && canRetry ? (
          <div className="grid gap-3 sm:grid-cols-2">
            <Field
              id={`${id}-num-retries`}
              label="Retries"
              error={errors.num_retries?.message}
              hint={`${RETRY_LIMITS.numRetries.min}–${RETRY_LIMITS.numRetries.max} attempts after the first`}
            >
              <Input
                {...fieldA11y(`${id}-num-retries`, errors.num_retries?.message, "hint")}
                type="number"
                inputMode="numeric"
                min={RETRY_LIMITS.numRetries.min}
                max={RETRY_LIMITS.numRetries.max}
                className="tabular-nums"
                {...register("num_retries", { valueAsNumber: true })}
              />
            </Field>
            <Field
              id={`${id}-per-try`}
              label="Per-try timeout (ms)"
              error={errors.per_try_timeout_ms?.message}
              hint={`${RETRY_LIMITS.perTryTimeout.min}–${RETRY_LIMITS.perTryTimeout.max} ms, at most the service's request timeout`}
            >
              <Input
                {...fieldA11y(`${id}-per-try`, errors.per_try_timeout_ms?.message, "hint")}
                type="number"
                inputMode="numeric"
                min={RETRY_LIMITS.perTryTimeout.min}
                max={RETRY_LIMITS.perTryTimeout.max}
                className="tabular-nums"
                {...register("per_try_timeout_ms", { valueAsNumber: true })}
              />
            </Field>
          </div>
        ) : null}
      </fieldset>
    </>
  );
}

/** Preview line: auth, policies and retries as text badges. */
export function SecuritySummary({
  auth,
  issuerName,
  policies,
  retries,
}: {
  auth: RouteAuth;
  issuerName?: string;
  policies: Policy[];
  retries: boolean;
}) {
  return (
    <div className="space-y-1">
      <RouteSecurityBadges auth={auth} issuerName={issuerName} policies={policies} />
      <p className="text-xs text-text-muted">
        {policies.length === 0 ? "No policies attached." : policies.map((p) => `${POLICY_TYPE_LABELS[p.type]}: ${p.name}`).join(" · ")}
        {policies.some((p) => p.type === "webhook_signature") ? " · Signature verified" : ""}
        {retries ? " · Retries on" : ""}
      </p>
    </div>
  );
}
