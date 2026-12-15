"use client";

import { Controller, useWatch, type UseFormReturn } from "react-hook-form";

import { Field, fieldA11y } from "@/components/forms/field";
import { Checkbox } from "@/components/ui/checkbox";
import { Input } from "@/components/ui/input";
import { HEALTH_CHECK_LIMITS, type ServiceFormValues } from "@/lib/validation";

/**
 * Optional active HTTP health check (docs/openapi.yaml `HealthCheck`): Envoy probes every target;
 * only HTTP 200 counts as healthy. Part of the configuration, so it applies on the next publish.
 */
export function HealthCheckFields({ id, form }: { id: string; form: UseFormReturn<ServiceFormValues> }) {
  const {
    control,
    register,
    formState: { errors },
  } = form;
  const enabled = useWatch({ control, name: "health_check_enabled" });
  const e = errors.health_check;
  const L = HEALTH_CHECK_LIMITS;
  const base = `${id}-hc`;

  return (
    <fieldset className="space-y-3 rounded-md border p-3">
      <legend className="px-1 text-sm font-medium">Active health check</legend>
      <label htmlFor={`${base}-enabled`} className="flex items-start gap-2 text-sm">
        <Controller
          control={control}
          name="health_check_enabled"
          render={({ field }) => (
            <Checkbox
              id={`${base}-enabled`}
              checked={field.value}
              onCheckedChange={(checked) => field.onChange(checked === true)}
              onBlur={field.onBlur}
              className="mt-0.5"
            />
          )}
        />
        <span>
          Probe targets with HTTP GET
          <span className="block text-xs text-text-muted">
            Envoy stops sending traffic to a target after the unhealthy threshold of failed probes, and resumes after the
            healthy threshold. Only HTTP 200 counts as healthy. Applies on the next publish.
          </span>
        </span>
      </label>
      {enabled ? (
        <div className="grid gap-3 sm:grid-cols-2">
          <div className="sm:col-span-2">
            <Field id={`${base}-path`} label="Path" error={e?.path?.message} hint="For example /healthz. No query string.">
              <Input
                {...fieldA11y(`${base}-path`, e?.path?.message, "hint")}
                className="font-mono"
                autoComplete="off"
                spellCheck={false}
                autoCapitalize="none"
                maxLength={L.pathMax}
                {...register("health_check.path")}
              />
            </Field>
          </div>
          <Field
            id={`${base}-interval`}
            label="Interval (s)"
            error={e?.interval_seconds?.message}
            hint={`${L.interval.min}–${L.interval.max} s`}
          >
            <Input
              {...fieldA11y(`${base}-interval`, e?.interval_seconds?.message, "hint")}
              type="number"
              inputMode="numeric"
              min={L.interval.min}
              max={L.interval.max}
              className="tabular-nums"
              {...register("health_check.interval_seconds", { valueAsNumber: true })}
            />
          </Field>
          <Field
            id={`${base}-timeout`}
            label="Timeout (ms)"
            error={e?.timeout_ms?.message}
            hint={`${L.timeout.min}–${L.timeout.max} ms, shorter than the interval`}
          >
            <Input
              {...fieldA11y(`${base}-timeout`, e?.timeout_ms?.message, "hint")}
              type="number"
              inputMode="numeric"
              min={L.timeout.min}
              max={L.timeout.max}
              className="tabular-nums"
              {...register("health_check.timeout_ms", { valueAsNumber: true })}
            />
          </Field>
          <Field
            id={`${base}-healthy`}
            label="Healthy threshold"
            error={e?.healthy_threshold?.message}
            hint={`${L.threshold.min}–${L.threshold.max} passing probes`}
          >
            <Input
              {...fieldA11y(`${base}-healthy`, e?.healthy_threshold?.message, "hint")}
              type="number"
              inputMode="numeric"
              min={L.threshold.min}
              max={L.threshold.max}
              className="tabular-nums"
              {...register("health_check.healthy_threshold", { valueAsNumber: true })}
            />
          </Field>
          <Field
            id={`${base}-unhealthy`}
            label="Unhealthy threshold"
            error={e?.unhealthy_threshold?.message}
            hint={`${L.threshold.min}–${L.threshold.max} failed probes`}
          >
            <Input
              {...fieldA11y(`${base}-unhealthy`, e?.unhealthy_threshold?.message, "hint")}
              type="number"
              inputMode="numeric"
              min={L.threshold.min}
              max={L.threshold.max}
              className="tabular-nums"
              {...register("health_check.unhealthy_threshold", { valueAsNumber: true })}
            />
          </Field>
        </div>
      ) : null}
    </fieldset>
  );
}
