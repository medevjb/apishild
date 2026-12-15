"use client";

import { useQueryClient } from "@tanstack/react-query";
import { Loader2Icon } from "lucide-react";
import { useRouter } from "next/navigation";
import { useState, type ReactNode } from "react";
import type { FieldErrors, FieldValues, Path, UseFormRegister } from "react-hook-form";
import { toast } from "sonner";

import { RequestId } from "@/components/feedback/copy-button";
import { Field, FormAlert, fieldA11y } from "@/components/forms/field";
import { StaleAlert } from "@/components/forms/stale-alert";
import { useWorkspace } from "@/components/workspace-provider";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { ApiError, inUseRouteIds, isApiError } from "@/lib/api/errors";
import { api } from "@/lib/api/endpoints";
import type {
  CorsPolicyConfig,
  Environment,
  IpPolicyConfig,
  Policy,
  PolicyType,
  RateLimitConfig,
  WebhookSignatureConfig,
} from "@/lib/api/types";
import { describeGatewayError, mapFieldErrors, policyFieldResolver } from "@/lib/form-errors";
import { queryKeys } from "@/lib/queries";
import { canManageSecurity } from "@/lib/rbac";
import { toNullableDescription } from "@/lib/validation";

import { RouteIdList, UsedByRoutes } from "./used-by-routes";

type AnyConfig = RateLimitConfig | IpPolicyConfig | CorsPolicyConfig | WebhookSignatureConfig;
type SetFieldError = (field: string, message: string, focus: boolean) => void;

/**
 * Shared save logic for the policy forms: create or PATCH (with `version`), 409
 * `stale_version` → reload panel, 422 field errors → fields, attachment rule failures
 * (`rate_limit_requires_auth`, `cors_requires_options`) → the routes that break.
 */
export function usePolicySave<P extends Policy>(environment: Environment, type: PolicyType, initial: P | undefined) {
  const router = useRouter();
  const queryClient = useQueryClient();
  const { role } = useWorkspace();
  const [policy, setPolicy] = useState(initial);
  const [stale, setStale] = useState<ApiError | null>(null);
  const [failure, setFailure] = useState<{ error: unknown; extra: string[] } | null>(null);
  const [attachError, setAttachError] = useState<ApiError | null>(null);
  const [reloading, setReloading] = useState(false);

  const save = async (
    values: { name: string; description: string },
    config: AnyConfig,
    setFieldError: SetFieldError,
    handleSpecial?: (error: ApiError) => boolean,
  ) => {
    setFailure(null);
    setStale(null);
    setAttachError(null);
    const base = { name: values.name.trim(), description: toNullableDescription(values.description) };
    try {
      const response = policy
        ? await api.updatePolicy(policy.id, { ...base, config, version: policy.version })
        : await api.createPolicy(environment.id, { ...base, type, config } as Parameters<typeof api.createPolicy>[1]);
      queryClient.setQueryData(queryKeys.policy(response.data.id), response.data);
      await queryClient.invalidateQueries({ queryKey: queryKeys.policies(environment.id) });
      if (!policy && response.data.type === "webhook_signature") {
        // A signed-webhook policy rejects everything until it has a secret: continue on its page.
        toast.success(`Policy ${response.data.name} was created. Add a signing secret before attaching it to routes.`);
        router.push(`/policies/${encodeURIComponent(response.data.id)}`);
        return;
      }
      toast.success(
        policy
          ? `Policy ${response.data.name} was saved.${response.data.route_count > 0 ? " Publish the configuration to apply it." : ""}`
          : `Policy ${response.data.name} was created. Attach it to routes in the route editor.`,
      );
      router.push("/policies");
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
        setFieldError("name", error.message || "A policy with this name already exists.", true);
        return;
      }
      if (handleSpecial?.(error)) return;
      if (error.code === "rate_limit_requires_auth" || error.code === "cors_requires_options") {
        setAttachError(error);
      }
      if (Object.keys(error.fields).length > 0) {
        const { mapped, unmapped } = mapFieldErrors(error, policyFieldResolver(type));
        mapped.forEach(({ field, message }, index) => setFieldError(field, message, index === 0));
        if (unmapped.length > 0 || (mapped.length === 0 && !attachErrorCode(error))) setFailure({ error, extra: unmapped });
        return;
      }
      if (!attachErrorCode(error)) setFailure({ error, extra: [] });
    }
  };

  const reload = async (resetTo: (fresh: P) => void) => {
    if (!policy) return;
    setReloading(true);
    try {
      const fresh = (await api.getPolicy(policy.id)).data as P;
      setPolicy(fresh);
      resetTo(fresh);
      setStale(null);
    } catch (error) {
      setFailure({ error, extra: [] });
    } finally {
      setReloading(false);
    }
  };

  return {
    policy,
    save,
    reload,
    stale,
    failure,
    attachError,
    reloading,
    readOnly: !canManageSecurity(role),
  };
}

function attachErrorCode(error: ApiError): boolean {
  return error.code === "rate_limit_requires_auth" || error.code === "cors_requires_options";
}

/** Layout shared by the policy forms: alerts, name/description, type fields, explanation aside. */
export function PolicyFormLayout({
  id,
  environmentId,
  policy,
  state,
  onReload,
  isSubmitting,
  onSubmit,
  nameFields,
  children,
  explanation,
}: {
  id: string;
  environmentId: string;
  policy?: Policy;
  state: Pick<ReturnType<typeof usePolicySave>, "stale" | "failure" | "attachError" | "reloading" | "readOnly">;
  onReload: () => void;
  isSubmitting: boolean;
  onSubmit: () => void;
  nameFields: ReactNode;
  children: ReactNode;
  explanation: ReactNode;
}) {
  const router = useRouter();
  const mode = policy ? "edit" : "create";
  const { stale, failure, attachError, reloading, readOnly } = state;
  return (
    <form
      onSubmit={(event) => {
        event.preventDefault();
        onSubmit();
      }}
      noValidate
      className="grid gap-6 xl:grid-cols-[minmax(0,720px)_minmax(0,1fr)]"
    >
      <fieldset disabled={readOnly || isSubmitting} className="min-w-0 space-y-5">
        {stale ? <StaleAlert what="policy" error={stale} version={policy?.version} reloading={reloading} onReload={onReload} /> : null}
        {attachError ? (
          <FormAlert title="This change breaks routes that use the policy">
            <p>
              {attachError.code === "rate_limit_requires_auth"
                ? "A per-consumer rate limit needs routes with API key or JWT authentication. These routes have no authentication:"
                : "A CORS policy needs routes that accept OPTIONS (or Any). These routes do not:"}
            </p>
            <RouteIdList environmentId={environmentId} routeIds={inUseRouteIds(attachError)} />
            <p>Change those routes first, or keep the current setting.</p>
            {attachError.requestId ? <RequestId id={attachError.requestId} /> : null}
          </FormAlert>
        ) : null}
        {failure ? (
          <FormAlert title={`Could not ${mode === "create" ? "create" : "save"} the policy`}>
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
        {nameFields}
        {children}
        {!readOnly ? (
          <div className="sticky bottom-0 -mx-3 flex justify-end gap-2 border-t bg-background p-3 md:static md:mx-0 md:border-0 md:p-0">
            <Button type="button" variant="outline" onClick={() => router.push("/policies")}>
              Cancel
            </Button>
            <Button type="submit" disabled={isSubmitting || reloading || Boolean(stale)}>
              {isSubmitting ? <Loader2Icon className="animate-spin" aria-hidden /> : null}
              {isSubmitting ? "Saving…" : mode === "create" ? "Create policy" : "Save changes"}
            </Button>
          </div>
        ) : null}
      </fieldset>
      <aside
        aria-labelledby={`${id}-about-heading`}
        className="min-w-0 xl:sticky xl:top-[calc(var(--topbar-height)+16px)] xl:self-start"
      >
        <div className="space-y-3 rounded-lg border bg-surface-1 p-4 text-sm">
          <h2 id={`${id}-about-heading`} className="text-base font-medium">
            How it works
          </h2>
          {explanation}
          {policy ? (
            <div className="space-y-1 border-t pt-3">
              <UsedByRoutes
                environmentId={environmentId}
                count={policy.route_count}
                what="policy"
                match={(route) => route.policy_ids.includes(policy.id)}
              />
            </div>
          ) : null}
        </div>
      </aside>
    </form>
  );
}

/** Name and description inputs shared by the policy forms. */
export function NameDescriptionFields<T extends FieldValues & { name: string; description: string }>({
  id,
  register,
  errors,
}: {
  id: string;
  register: UseFormRegister<T>;
  errors: FieldErrors<T>;
}) {
  const nameError = errors.name?.message as string | undefined;
  const descriptionError = errors.description?.message as string | undefined;
  return (
    <>
      <Field id={`${id}-name`} label="Name" error={nameError}>
        <Input {...fieldA11y(`${id}-name`, nameError)} autoComplete="off" {...register("name" as Path<T>)} />
      </Field>
      <Field id={`${id}-description`} label="Description" optional error={descriptionError}>
        <Textarea {...fieldA11y(`${id}-description`, descriptionError)} rows={2} {...register("description" as Path<T>)} />
      </Field>
    </>
  );
}
