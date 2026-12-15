"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { Loader2Icon, PlusIcon, RefreshCwIcon, Trash2Icon } from "lucide-react";
import { useState } from "react";
import { useFieldArray, useForm, type FieldPath } from "react-hook-form";

import { RequestId } from "@/components/feedback/copy-button";
import { Field, FormAlert, fieldA11y } from "@/components/forms/field";
import { EnvironmentName } from "@/components/gateway/environment-gate";
import { HealthCheckFields } from "@/components/services/health-check-fields";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from "@/components/ui/sheet";
import { Textarea } from "@/components/ui/textarea";
import { ApiError, isApiError } from "@/lib/api/errors";
import { api } from "@/lib/api/endpoints";
import type { Environment, Service } from "@/lib/api/types";
import { describeGatewayError, mapFieldErrors, resolveServiceField } from "@/lib/form-errors";
import {
  DENIED_UPSTREAM_PORTS,
  HEALTH_CHECK_LIMITS,
  SERVICE_LIMITS,
  serviceSchema,
  toNullableDescription,
  type ServiceFormValues,
} from "@/lib/validation";

function toFormValues(service?: Service): ServiceFormValues {
  return {
    name: service?.name ?? "",
    description: service?.description ?? "",
    connect_timeout_ms: service?.connect_timeout_ms ?? SERVICE_LIMITS.connectTimeout.default,
    request_timeout_ms: service?.request_timeout_ms ?? SERVICE_LIMITS.requestTimeout.default,
    targets: service?.targets.map((t) => ({ host: t.host, port: t.port, weight: t.weight })) ?? [
      { host: "", port: 80, weight: 100 },
    ],
    health_check_enabled: Boolean(service?.health_check),
    health_check: {
      path: service?.health_check?.path ?? "/healthz",
      interval_seconds: service?.health_check?.interval_seconds ?? HEALTH_CHECK_LIMITS.interval.default,
      timeout_ms: service?.health_check?.timeout_ms ?? HEALTH_CHECK_LIMITS.timeout.default,
      healthy_threshold: service?.health_check?.healthy_threshold ?? HEALTH_CHECK_LIMITS.healthyDefault,
      unhealthy_threshold: service?.health_check?.unhealthy_threshold ?? HEALTH_CHECK_LIMITS.unhealthyDefault,
    },
  };
}

/**
 * Create/edit sheet for a service with embedded upstream targets (T1 sheet). On edit the whole
 * target list is sent and replaces the stored set (docs/openapi.yaml `UpdateServiceRequest`).
 */
export function ServiceSheet({
  open,
  onOpenChange,
  environment,
  service,
  onSaved,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  environment: Environment;
  service?: Service;
  onSaved: (service: Service) => void;
}) {
  return (
    <Sheet open={open} onOpenChange={onOpenChange}>
      <SheetContent className="w-full gap-0 sm:max-w-[560px]">
        {open ? (
          <ServiceForm
            key={service ? `${service.id}-${service.version}` : "create"}
            environment={environment}
            service={service}
            onSaved={onSaved}
            onCancel={() => onOpenChange(false)}
          />
        ) : null}
      </SheetContent>
    </Sheet>
  );
}

function ServiceForm({
  environment,
  service: initial,
  onSaved,
  onCancel,
}: {
  environment: Environment;
  service?: Service;
  onSaved: (service: Service) => void;
  onCancel: () => void;
}) {
  const mode = initial ? "edit" : "create";
  const [service, setService] = useState(initial);
  const [stale, setStale] = useState<ApiError | null>(null);
  const [failure, setFailure] = useState<{ error: unknown; extra: string[] } | null>(null);
  const [reloading, setReloading] = useState(false);

  const form = useForm<ServiceFormValues>({
    resolver: zodResolver(serviceSchema),
    defaultValues: toFormValues(initial),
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
  const targets = useFieldArray({ control, name: "targets" });

  const submit = handleSubmit(async (values) => {
    setFailure(null);
    setStale(null);
    const body = {
      name: values.name.trim(),
      description: toNullableDescription(values.description),
      connect_timeout_ms: values.connect_timeout_ms,
      request_timeout_ms: values.request_timeout_ms,
      targets: values.targets.map((t) => ({ host: t.host.trim(), port: t.port, weight: t.weight })),
      health_check: values.health_check_enabled
        ? {
            path: values.health_check.path.trim(),
            interval_seconds: values.health_check.interval_seconds,
            timeout_ms: values.health_check.timeout_ms,
            healthy_threshold: values.health_check.healthy_threshold,
            unhealthy_threshold: values.health_check.unhealthy_threshold,
          }
        : null,
    };
    try {
      const response = service
        ? await api.updateService(service.id, { ...body, version: service.version })
        : await api.createService(environment.id, body);
      onSaved(response.data);
    } catch (error) {
      if (isApiError(error) && error.code === "stale_version") {
        setStale(error);
        return;
      }
      if (isApiError(error) && Object.keys(error.fields).length > 0) {
        const { mapped, unmapped } = mapFieldErrors(error, resolveServiceField);
        mapped.forEach(({ field, message }, index) =>
          setError(field as FieldPath<ServiceFormValues>, { message }, { shouldFocus: index === 0 }),
        );
        if (unmapped.length > 0 || mapped.length === 0) setFailure({ error, extra: unmapped });
        else if (error.code === "destination_not_allowed") setFailure({ error, extra: [] });
        return;
      }
      if (isApiError(error) && error.code === "conflict") {
        setError("name", { message: error.message || "A service with this name already exists." }, { shouldFocus: true });
        return;
      }
      setFailure({ error, extra: [] });
    }
  });

  const reload = async () => {
    if (!service) return;
    setReloading(true);
    try {
      const fresh = (await api.getService(service.id)).data;
      setService(fresh);
      reset(toFormValues(fresh));
      setStale(null);
    } catch (error) {
      setFailure({ error, extra: [] });
    } finally {
      setReloading(false);
    }
  };

  const id = `service-${mode}`;
  const targetsError = errors.targets?.root?.message ?? errors.targets?.message;

  return (
    <form onSubmit={submit} noValidate className="flex h-full flex-col">
      <SheetHeader className="border-b">
        <SheetTitle>{mode === "create" ? "New service" : `Edit service ${initial?.name}`}</SheetTitle>
        <SheetDescription>
          {mode === "create" ? "Create a service in " : "In "}
          <EnvironmentName environment={environment} />. The gateway changes only when you publish.
        </SheetDescription>
      </SheetHeader>
      <div className="flex-1 space-y-4 overflow-y-auto p-4">
        {stale ? (
          <div role="alert" className="space-y-2 rounded-md border border-warning/50 bg-warning-subtle p-3 text-sm">
            <p className="font-medium">This service was changed by someone else.</p>
            <p className="text-text-muted">
              {stale.currentVersion ? `It is now at version ${stale.currentVersion}; you edited version ${service?.version}. ` : null}
              Reload to get the latest values, then reapply your changes. Your unsaved edits will be replaced.
            </p>
            <Button type="button" variant="outline" size="sm" onClick={reload} disabled={reloading}>
              {reloading ? <Loader2Icon className="animate-spin" aria-hidden /> : <RefreshCwIcon aria-hidden />}
              Reload latest
            </Button>
          </div>
        ) : null}
        {failure ? (
          <FormAlert title={`Could not ${mode === "create" ? "create" : "save"} the service`}>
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
        <p className="text-sm">
          <span className="text-text-muted">Protocol:</span> HTTP/1.1{" "}
          <span className="text-xs text-text-muted">(the only upstream protocol in this version)</span>
        </p>

        <div className="grid gap-4 sm:grid-cols-2">
          <Field
            id={`${id}-connect`}
            label="Connect timeout (ms)"
            error={errors.connect_timeout_ms?.message}
            hint={`${SERVICE_LIMITS.connectTimeout.min}–${SERVICE_LIMITS.connectTimeout.max} ms`}
          >
            <Input
              {...fieldA11y(`${id}-connect`, errors.connect_timeout_ms?.message, "hint")}
              type="number"
              inputMode="numeric"
              min={SERVICE_LIMITS.connectTimeout.min}
              max={SERVICE_LIMITS.connectTimeout.max}
              step={1}
              className="tabular-nums"
              {...register("connect_timeout_ms", { valueAsNumber: true })}
            />
          </Field>
          <Field
            id={`${id}-request`}
            label="Request timeout (ms)"
            error={errors.request_timeout_ms?.message}
            hint={`${SERVICE_LIMITS.requestTimeout.min}–${SERVICE_LIMITS.requestTimeout.max} ms, for every route to this service`}
          >
            <Input
              {...fieldA11y(`${id}-request`, errors.request_timeout_ms?.message, "hint")}
              type="number"
              inputMode="numeric"
              min={SERVICE_LIMITS.requestTimeout.min}
              max={SERVICE_LIMITS.requestTimeout.max}
              step={1}
              className="tabular-nums"
              {...register("request_timeout_ms", { valueAsNumber: true })}
            />
          </Field>
        </div>

        <fieldset className="space-y-2" aria-describedby={`${id}-targets-hint${targetsError ? ` ${id}-targets-error` : ""}`}>
          <legend className="text-sm font-medium">Upstream targets</legend>
          <p id={`${id}-targets-hint`} className="text-xs text-text-muted">
            1–{SERVICE_LIMITS.maxTargets} targets, round-robin by weight (1–100). Hosts must be public or on the upstream
            allowlist; ports {DENIED_UPSTREAM_PORTS.join(", ")} are reserved.
            {mode === "edit" ? " Saving replaces the whole target list." : null}
          </p>
          <ol className="space-y-3">
            {targets.fields.map((field, index) => {
              const e = errors.targets?.[index];
              const base = `${id}-target-${index}`;
              return (
                <li key={field.id} className="rounded-md border bg-surface-1 p-3">
                  <div className="flex items-center justify-between pb-2">
                    <span className="text-xs font-medium text-text-muted">Target {index + 1}</span>
                    <Button
                      type="button"
                      variant="ghost"
                      size="icon-sm"
                      aria-label={`Remove target ${index + 1}`}
                      disabled={targets.fields.length <= 1}
                      onClick={() => targets.remove(index)}
                    >
                      <Trash2Icon aria-hidden />
                    </Button>
                  </div>
                  <div className="grid gap-3 sm:grid-cols-[1fr_6rem_5rem]">
                    <Field id={`${base}-host`} label="Host" error={e?.host?.message}>
                      <Input
                        {...fieldA11y(`${base}-host`, e?.host?.message)}
                        className="font-mono"
                        autoComplete="off"
                        spellCheck={false}
                        autoCapitalize="none"
                        placeholder="api.example.com"
                        {...register(`targets.${index}.host`)}
                      />
                    </Field>
                    <Field id={`${base}-port`} label="Port" error={e?.port?.message}>
                      <Input
                        {...fieldA11y(`${base}-port`, e?.port?.message)}
                        type="number"
                        inputMode="numeric"
                        min={1}
                        max={65535}
                        className="font-mono tabular-nums"
                        {...register(`targets.${index}.port`, { valueAsNumber: true })}
                      />
                    </Field>
                    <Field id={`${base}-weight`} label="Weight" error={e?.weight?.message}>
                      <Input
                        {...fieldA11y(`${base}-weight`, e?.weight?.message)}
                        type="number"
                        inputMode="numeric"
                        min={1}
                        max={100}
                        className="tabular-nums"
                        {...register(`targets.${index}.weight`, { valueAsNumber: true })}
                      />
                    </Field>
                  </div>
                </li>
              );
            })}
          </ol>
          {targetsError ? (
            <p id={`${id}-targets-error`} className="text-xs text-danger">
              {targetsError}
            </p>
          ) : null}
          <Button
            type="button"
            variant="outline"
            size="sm"
            disabled={targets.fields.length >= SERVICE_LIMITS.maxTargets}
            onClick={() => targets.append({ host: "", port: 80, weight: 100 })}
          >
            <PlusIcon aria-hidden /> Add target
          </Button>
        </fieldset>

        <HealthCheckFields id={id} form={form} />
      </div>
      <SheetFooter className="flex-row justify-end gap-2 border-t">
        <Button type="button" variant="outline" onClick={onCancel} disabled={isSubmitting}>
          Cancel
        </Button>
        <Button type="submit" disabled={isSubmitting || reloading || Boolean(stale)}>
          {isSubmitting ? <Loader2Icon className="animate-spin" aria-hidden /> : null}
          {isSubmitting ? (mode === "create" ? "Creating…" : "Saving…") : mode === "create" ? "Create service" : "Save changes"}
        </Button>
      </SheetFooter>
    </form>
  );
}
