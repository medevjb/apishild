"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { CircleAlertIcon, WandSparklesIcon } from "lucide-react";
import { useState } from "react";
import { Controller, useForm, useWatch, type FieldPath } from "react-hook-form";

import { Field, fieldA11y } from "@/components/forms/field";
import { Button } from "@/components/ui/button";
import { Checkbox } from "@/components/ui/checkbox";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { cidrEntries, type ApiError, type CidrEntryDetail } from "@/lib/api/errors";
import type { CorsMethod, CorsPolicy, Environment, IpPolicy, RateLimitPolicy } from "@/lib/api/types";
import { cidrListMessages } from "@/lib/form-errors";
import { formatWindow, splitLines } from "@/lib/security";
import {
  CORS_LIMITS,
  CORS_METHODS,
  corsPolicySchema,
  IP_LIMITS,
  ipPolicySchema,
  RATE_LIMIT_LIMITS,
  rateLimitSchema,
  type CorsPolicyFormValues,
  type IpPolicyFormValues,
  type RateLimitFormValues,
} from "@/lib/validation-security";

import { NameDescriptionFields, PolicyFormLayout, usePolicySave } from "./policy-form-shell";

// ------------------------------------------------------------------ rate limit

export function RateLimitPolicyForm({ environment, policy: initial }: { environment: Environment; policy?: RateLimitPolicy }) {
  const state = usePolicySave(environment, "rate_limit", initial);
  const toValues = (p?: RateLimitPolicy): RateLimitFormValues => ({
    name: p?.name ?? "",
    description: p?.description ?? "",
    requests: p?.config.requests ?? 100,
    window_seconds: p?.config.window_seconds ?? 60,
    key_by: p?.config.key_by ?? "consumer",
  });
  const form = useForm<RateLimitFormValues>({ resolver: zodResolver(rateLimitSchema), defaultValues: toValues(initial), mode: "onBlur" });
  const {
    register,
    control,
    handleSubmit,
    setError,
    reset,
    formState: { errors, isSubmitting },
  } = form;
  const [requests, windowSeconds, keyBy] = useWatch({ control, name: ["requests", "window_seconds", "key_by"] });
  const id = "policy-rate-limit";

  const submit = handleSubmit((values) =>
    state.save(
      values,
      { requests: values.requests, window_seconds: values.window_seconds, key_by: values.key_by },
      (field, message, focus) => setError(field as FieldPath<RateLimitFormValues>, { message }, { shouldFocus: focus }),
    ),
  );

  return (
    <PolicyFormLayout
      id={id}
      environmentId={environment.id}
      policy={state.policy}
      state={state}
      onReload={() => void state.reload((fresh) => reset(toValues(fresh)))}
      isSubmitting={isSubmitting}
      onSubmit={() => void submit()}
      nameFields={<NameDescriptionFields id={id} register={register} errors={errors} />}
      explanation={
        <>
          <p>
            Counts requests in fixed windows aligned to the clock. Over the limit, the gateway answers{" "}
            <strong>429 Too Many Requests</strong> with a <code className="font-mono text-xs">Retry-After</code> header.
          </p>
          <p className="text-text-muted">
            Fixed windows can let up to twice the limit through around a window boundary (for example at the end of one
            minute and the start of the next).
          </p>
          <p className="text-text-muted">
            Per consumer counts each API key consumer or JWT subject separately and needs routes with API key or JWT
            authentication. Per client IP uses the connection address the gateway sees; X-Forwarded-For is not trusted.
          </p>
        </>
      }
    >
      <div className="grid gap-4 sm:grid-cols-2">
        <Field
          id={`${id}-requests`}
          label="Requests"
          error={errors.requests?.message}
          hint={`${RATE_LIMIT_LIMITS.requests.min}–${RATE_LIMIT_LIMITS.requests.max.toLocaleString("en")} per window`}
        >
          <Input
            {...fieldA11y(`${id}-requests`, errors.requests?.message, "hint")}
            type="number"
            inputMode="numeric"
            min={RATE_LIMIT_LIMITS.requests.min}
            max={RATE_LIMIT_LIMITS.requests.max}
            className="tabular-nums"
            {...register("requests", { valueAsNumber: true })}
          />
        </Field>
        <Field
          id={`${id}-window`}
          label="Window (seconds)"
          error={errors.window_seconds?.message}
          hint={`${RATE_LIMIT_LIMITS.window.min}–${RATE_LIMIT_LIMITS.window.max.toLocaleString("en")} s (one day)`}
        >
          <Input
            {...fieldA11y(`${id}-window`, errors.window_seconds?.message, "hint")}
            type="number"
            inputMode="numeric"
            min={RATE_LIMIT_LIMITS.window.min}
            max={RATE_LIMIT_LIMITS.window.max}
            className="tabular-nums"
            {...register("window_seconds", { valueAsNumber: true })}
          />
        </Field>
      </div>
      <fieldset className="space-y-2" aria-describedby={errors.key_by?.message ? `${id}-key-by-error` : undefined}>
        <legend className="text-sm font-medium">Count requests per</legend>
        {(
          [
            ["consumer", "Consumer", "Each API key consumer (or JWT issuer + subject) has its own counter. Only for routes with API key or JWT authentication; attaching it to a route without authentication is rejected."],
            ["ip", "Client IP", "Each client address has its own counter. Works on any route."],
          ] as const
        ).map(([value, label, description]) => (
          <label key={value} className="flex items-start gap-2 rounded-md border p-3 text-sm">
            <input type="radio" value={value} className="mt-1 accent-[var(--primary)]" {...register("key_by")} />
            <span>
              <span className="font-medium">{label}</span>
              <span className="block text-xs text-text-muted">{description}</span>
            </span>
          </label>
        ))}
        {errors.key_by?.message ? (
          <p id={`${id}-key-by-error`} className="flex items-start gap-1 text-xs text-danger">
            <CircleAlertIcon className="mt-px size-3.5 shrink-0" aria-hidden />
            {errors.key_by.message}
          </p>
        ) : null}
      </fieldset>
      {Number.isInteger(requests) && Number.isInteger(windowSeconds) && windowSeconds > 0 ? (
        <p className="text-sm text-text-muted" aria-live="polite">
          Allows {requests.toLocaleString("en")} requests per {formatWindow(windowSeconds)} per{" "}
          {keyBy === "ip" ? "client IP" : "consumer"}.
        </p>
      ) : null}
    </PolicyFormLayout>
  );
}

// ------------------------------------------------------------------ IP

export function IpPolicyForm({ environment, policy: initial }: { environment: Environment; policy?: IpPolicy }) {
  const state = usePolicySave(environment, "ip", initial);
  const [canonical, setCanonical] = useState<CidrEntryDetail[]>([]);
  const toValues = (p?: IpPolicy): IpPolicyFormValues => ({
    name: p?.name ?? "",
    description: p?.description ?? "",
    allow: p?.config.allow.join("\n") ?? "",
    deny: p?.config.deny.join("\n") ?? "",
  });
  const form = useForm<IpPolicyFormValues>({ resolver: zodResolver(ipPolicySchema), defaultValues: toValues(initial), mode: "onBlur" });
  const {
    register,
    handleSubmit,
    setError,
    getValues,
    setValue,
    reset,
    formState: { errors, isSubmitting },
  } = form;
  const id = "policy-ip";

  const submit = handleSubmit((values) => {
    setCanonical([]);
    return state.save(
      values,
      { allow: splitLines(values.allow), deny: splitLines(values.deny) },
      (field, message, focus) => setError(field as FieldPath<IpPolicyFormValues>, { message }, { shouldFocus: focus }),
      (error: ApiError) => {
        if (error.code !== "cidr_not_canonical") return false;
        // Show the server's canonical forms inline, line by line, and offer to apply them.
        const messages = cidrListMessages(error);
        let focused = false;
        (["allow", "deny"] as const).forEach((list) => {
          if (messages[list].length > 0) {
            setError(list, { message: messages[list].join(" ") }, { shouldFocus: !focused });
            focused = true;
          }
        });
        if (!focused) setError("allow", { message: error.message }, { shouldFocus: true });
        setCanonical(cidrEntries(error).filter((e) => e.canonical !== null));
        return true;
      },
    );
  });

  const applyCanonical = () => {
    for (const list of ["allow", "deny"] as const) {
      const lines = splitLines(getValues(list));
      let changed = false;
      for (const entry of canonical) {
        const match = new RegExp(`^config\\.${list}\\.(\\d+)$`).exec(entry.field);
        const index = match ? Number(match[1]) : -1;
        if (entry.canonical && index >= 0 && lines[index] === entry.value) {
          lines[index] = entry.canonical;
          changed = true;
        }
      }
      if (changed) setValue(list, lines.join("\n"), { shouldDirty: true, shouldValidate: true });
    }
    setCanonical([]);
  };

  const listField = (list: "allow" | "deny", label: string, hint: string) => (
    <Field id={`${id}-${list}`} label={label} error={errors[list]?.message} hint={hint}>
      <Textarea
        {...fieldA11y(`${id}-${list}`, errors[list]?.message, "hint")}
        rows={5}
        className="font-mono"
        spellCheck={false}
        autoCapitalize="none"
        placeholder={list === "allow" ? "10.0.0.0/8\n2001:db8::/32" : "203.0.113.7/32"}
        {...register(list)}
      />
    </Field>
  );

  return (
    <PolicyFormLayout
      id={id}
      environmentId={environment.id}
      policy={state.policy}
      state={state}
      onReload={() => void state.reload((fresh) => reset(toValues(fresh)))}
      isSubmitting={isSubmitting}
      onSubmit={() => void submit()}
      nameFields={<NameDescriptionFields id={id} register={register} errors={errors} />}
      explanation={
        <>
          <p>
            <strong>Deny wins.</strong> An address that matches a deny entry is rejected with 403, even if it also matches
            the allow list.
          </p>
          <p>
            <strong>The allow list restricts.</strong> If it has entries, only matching addresses pass. If it is empty,
            every address that is not denied passes.
          </p>
          <p className="text-text-muted">
            The address is the client connection the gateway sees; X-Forwarded-For is not trusted. CIDRs must be in
            canonical form (no host bits, for example 10.0.0.0/8 rather than 10.0.0.1/8; IPv6 in RFC 5952 form).
          </p>
        </>
      }
    >
      {listField("allow", "Allow list", `One CIDR per line, up to ${IP_LIMITS.perList}. Empty allows every address that is not denied.`)}
      {listField("deny", "Deny list", `One CIDR per line, up to ${IP_LIMITS.perList}. Checked first.`)}
      {canonical.length > 0 ? (
        <div className="flex flex-wrap items-center gap-2 rounded-md border border-info/30 bg-info-subtle p-3 text-sm">
          <span>The server suggested canonical forms for {canonical.length} entr{canonical.length === 1 ? "y" : "ies"}.</span>
          <Button type="button" size="sm" variant="outline" onClick={applyCanonical}>
            <WandSparklesIcon aria-hidden /> Use canonical forms
          </Button>
        </div>
      ) : null}
    </PolicyFormLayout>
  );
}

// ------------------------------------------------------------------ CORS

export function CorsPolicyForm({ environment, policy: initial }: { environment: Environment; policy?: CorsPolicy }) {
  const state = usePolicySave(environment, "cors", initial);
  const toValues = (p?: CorsPolicy): CorsPolicyFormValues => ({
    name: p?.name ?? "",
    description: p?.description ?? "",
    allow_origins: p?.config.allow_origins.join("\n") ?? "",
    allow_methods: p ? [...p.config.allow_methods] : ["GET", "POST"],
    allow_headers: p?.config.allow_headers.join(", ") ?? "content-type",
    expose_headers: p?.config.expose_headers.join(", ") ?? "",
    allow_credentials: p?.config.allow_credentials ?? false,
    max_age_seconds: p ? (p.config.max_age_seconds === null ? "" : String(p.config.max_age_seconds)) : "600",
  });
  const form = useForm<CorsPolicyFormValues>({ resolver: zodResolver(corsPolicySchema), defaultValues: toValues(initial), mode: "onBlur" });
  const {
    register,
    control,
    handleSubmit,
    setError,
    reset,
    formState: { errors, isSubmitting },
  } = form;
  const id = "policy-cors";

  const submit = handleSubmit((values) =>
    state.save(
      values,
      {
        allow_origins: splitLines(values.allow_origins),
        allow_methods: CORS_METHODS.filter((m) => values.allow_methods.includes(m)),
        allow_headers: splitLines(values.allow_headers, true).map((h) => h.toLowerCase()),
        expose_headers: splitLines(values.expose_headers, true).map((h) => h.toLowerCase()),
        allow_credentials: values.allow_credentials,
        max_age_seconds: values.max_age_seconds === "" ? null : Number(values.max_age_seconds),
      },
      (field, message, focus) => setError(field as FieldPath<CorsPolicyFormValues>, { message }, { shouldFocus: focus }),
    ),
  );

  return (
    <PolicyFormLayout
      id={id}
      environmentId={environment.id}
      policy={state.policy}
      state={state}
      onReload={() => void state.reload((fresh) => reset(toValues(fresh)))}
      isSubmitting={isSubmitting}
      onSubmit={() => void submit()}
      nameFields={<NameDescriptionFields id={id} register={register} errors={errors} />}
      explanation={
        <>
          <p>
            <strong>CORS is not authentication.</strong> It only tells browsers which web origins may read responses. Any
            other client can still call the route; use API key or JWT authentication to restrict who can.
          </p>
          <p>
            <strong>Routes must accept OPTIONS.</strong> Browsers send a preflight OPTIONS request first. The gateway picks the
            route before CORS runs, so attaching this policy to a route without OPTIONS (or Any) is rejected.
          </p>
          <p className="text-text-muted">
            Origins are matched exactly (no wildcards except a single “*”, and “*” cannot be used with credentials).
          </p>
        </>
      }
    >
      <Field
        id={`${id}-origins`}
        label="Allowed origins"
        error={errors.allow_origins?.message}
        hint={`One per line, up to ${CORS_LIMITS.origins}: scheme://host[:port], lower case, no path. Or a single “*”.`}
      >
        <Textarea
          {...fieldA11y(`${id}-origins`, errors.allow_origins?.message, "hint")}
          rows={4}
          className="font-mono"
          spellCheck={false}
          autoCapitalize="none"
          placeholder="https://app.example.com"
          {...register("allow_origins")}
        />
      </Field>
      <fieldset
        className="space-y-2"
        aria-describedby={errors.allow_methods?.message ? `${id}-methods-error` : undefined}
        aria-invalid={errors.allow_methods?.message ? true : undefined}
      >
        <legend className="text-sm font-medium">Allowed methods</legend>
        <Controller
          control={control}
          name="allow_methods"
          render={({ field }) => (
            <div className="flex flex-wrap gap-x-4 gap-y-2">
              {CORS_METHODS.map((method) => (
                <label key={method} className="flex items-center gap-2 font-mono text-sm">
                  <Checkbox
                    checked={field.value.includes(method)}
                    onCheckedChange={(checked) => {
                      const next = checked
                        ? [...field.value.filter((m) => m !== method), method]
                        : field.value.filter((m) => m !== method);
                      field.onChange(CORS_METHODS.filter((m: CorsMethod) => next.includes(m)));
                    }}
                    onBlur={field.onBlur}
                    aria-label={method}
                  />
                  {method}
                </label>
              ))}
            </div>
          )}
        />
        {errors.allow_methods?.message ? (
          <p id={`${id}-methods-error`} className="flex items-start gap-1 text-xs text-danger">
            <CircleAlertIcon className="mt-px size-3.5 shrink-0" aria-hidden />
            {errors.allow_methods.message}
          </p>
        ) : null}
      </fieldset>
      <div className="grid gap-4 sm:grid-cols-2">
        <Field
          id={`${id}-allow-headers`}
          label="Allowed request headers"
          optional
          error={errors.allow_headers?.message}
          hint={`Comma or line separated, up to ${CORS_LIMITS.headers}.`}
        >
          <Textarea
            {...fieldA11y(`${id}-allow-headers`, errors.allow_headers?.message, "hint")}
            rows={2}
            className="font-mono"
            spellCheck={false}
            autoCapitalize="none"
            {...register("allow_headers")}
          />
        </Field>
        <Field
          id={`${id}-expose-headers`}
          label="Exposed response headers"
          optional
          error={errors.expose_headers?.message}
          hint={`Comma or line separated, up to ${CORS_LIMITS.headers}.`}
        >
          <Textarea
            {...fieldA11y(`${id}-expose-headers`, errors.expose_headers?.message, "hint")}
            rows={2}
            className="font-mono"
            spellCheck={false}
            autoCapitalize="none"
            {...register("expose_headers")}
          />
        </Field>
      </div>
      <div className="grid gap-4 sm:grid-cols-2">
        <Field
          id={`${id}-max-age`}
          label="Preflight max age (seconds)"
          optional
          error={errors.max_age_seconds?.message}
          hint={`${CORS_LIMITS.maxAge.min}–${CORS_LIMITS.maxAge.max.toLocaleString("en")} s. Empty sends no max age.`}
        >
          <Input
            {...fieldA11y(`${id}-max-age`, errors.max_age_seconds?.message, "hint")}
            inputMode="numeric"
            className="tabular-nums"
            {...register("max_age_seconds")}
          />
        </Field>
        <label htmlFor={`${id}-credentials`} className="flex items-start gap-2 self-center text-sm">
          <Controller
            control={control}
            name="allow_credentials"
            render={({ field }) => (
              <Checkbox
                id={`${id}-credentials`}
                checked={field.value}
                onCheckedChange={(checked) => field.onChange(checked === true)}
                onBlur={field.onBlur}
                className="mt-0.5"
              />
            )}
          />
          <span>
            Allow credentials
            <span className="block text-xs text-text-muted">Lets browsers send cookies or HTTP auth. Not allowed with “*”.</span>
          </span>
        </label>
      </div>
    </PolicyFormLayout>
  );
}
