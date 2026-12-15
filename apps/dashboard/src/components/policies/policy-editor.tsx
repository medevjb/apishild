"use client";

import { useQuery } from "@tanstack/react-query";
import { ArrowLeftIcon } from "lucide-react";
import Link from "next/link";
import { useParams, useSearchParams } from "next/navigation";
import { useState } from "react";

import { PageHeader } from "@/components/feedback/page-header";
import { EmptyState, ErrorState } from "@/components/feedback/states";
import { EnvironmentGate, EnvironmentName } from "@/components/gateway/environment-gate";
import { PolicyTypeBadge } from "@/components/gateway/security-badges";
import { useWorkspace } from "@/components/workspace-provider";
import { Button } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import { api } from "@/lib/api/endpoints";
import type { Environment, Policy, PolicyType } from "@/lib/api/types";
import { queryKeys } from "@/lib/queries";
import { canManageSecurity, manageSecurityHint } from "@/lib/rbac";
import { isPolicyType, POLICY_TYPE_LABELS, POLICY_TYPES } from "@/lib/security";

import { CorsPolicyForm, IpPolicyForm, RateLimitPolicyForm, WebhookSignaturePolicyForm } from "./policy-forms";
import { NoActiveSecretWarning, WebhookSecretsPanel } from "./webhook-secrets-panel";

/** `/policies/new` and `/policies/{id}`: full-page policy editor (DESIGN_SYSTEM: complex config on a page). */
export function PolicyEditor({ mode }: { mode: "create" | "edit" }) {
  const params = useParams<{ policyId?: string }>();
  return (
    <div className="space-y-4">
      <EnvironmentGate>
        {(environment) =>
          mode === "create" ? (
            <NewPolicy key={environment.id} environment={environment} />
          ) : (
            <ExistingPolicy key={params.policyId} environment={environment} policyId={params.policyId ?? ""} />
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
        <Link href="/policies">
          <ArrowLeftIcon aria-hidden /> Policies
        </Link>
      </Button>
    </div>
  );
}

const TYPE_DESCRIPTIONS: Record<PolicyType, string> = {
  rate_limit: "Limit requests per consumer or per client IP in a fixed time window (429 when exceeded).",
  ip: "Allow or deny client addresses by CIDR (403 when blocked).",
  cors: "Answer browser preflights and set CORS headers for exact origins.",
  webhook_signature: "Reject inbound webhooks without a valid GitHub, Stripe, Slack or Standard Webhooks signature (401).",
};

function NewPolicy({ environment }: { environment: Environment }) {
  const { role } = useWorkspace();
  const searchParams = useSearchParams();
  const initial = searchParams.get("type");
  const [type, setType] = useState<PolicyType>(isPolicyType(initial) ? initial : "rate_limit");

  return (
    <>
      <BackLink />
      <PageHeader
        title="New policy"
        description={
          <>
            Create a policy in <EnvironmentName environment={environment} />. It affects traffic only once it is attached to a
            route and the configuration is published.
          </>
        }
      />
      {!canManageSecurity(role) ? (
        <p className="text-sm text-text-muted">{manageSecurityHint(role, "create policies")}</p>
      ) : (
        <>
          <fieldset className="max-w-3xl space-y-2">
            <legend className="text-sm font-medium">Type</legend>
            <p className="text-xs text-text-muted">The type cannot be changed after the policy is created.</p>
            <div className="grid gap-2 sm:grid-cols-2 xl:grid-cols-4">
              {POLICY_TYPES.map((t) => (
                <label key={t} className="flex items-start gap-2 rounded-md border p-3 text-sm has-[:checked]:border-primary">
                  <input
                    type="radio"
                    name="policy-type"
                    value={t}
                    checked={type === t}
                    onChange={() => setType(t)}
                    className="mt-1 accent-[var(--primary)]"
                  />
                  <span>
                    <span className="font-medium">{POLICY_TYPE_LABELS[t]}</span>
                    <span className="block text-xs text-text-muted">{TYPE_DESCRIPTIONS[t]}</span>
                  </span>
                </label>
              ))}
            </div>
          </fieldset>
          <PolicyForm key={type} type={type} environment={environment} />
        </>
      )}
    </>
  );
}

function ExistingPolicy({ environment, policyId }: { environment: Environment; policyId: string }) {
  const { role } = useWorkspace();
  const policy = useQuery({
    queryKey: queryKeys.policy(policyId),
    queryFn: ({ signal }) => api.getPolicy(policyId, signal).then((r) => r.data),
    enabled: Boolean(policyId),
  });
  if (policy.isPending) {
    return (
      <div className="space-y-3" aria-busy="true">
        <span className="sr-only" role="status">
          Loading policy…
        </span>
        <Skeleton className="h-8 w-64" />
        <Skeleton className="h-64 w-full max-w-3xl" />
      </div>
    );
  }
  if (policy.isError) {
    return (
      <>
        <BackLink />
        <ErrorState error={policy.error} onRetry={() => void policy.refetch()} role={role} what="This policy" />
      </>
    );
  }
  if (policy.data.environment_id !== environment.id) {
    return (
      <EmptyState
        title="This policy belongs to another environment."
        description="Switch to its environment in the top bar to view it, or go back to the policies of this environment."
        action={
          <Button asChild size="sm" variant="outline">
            <Link href="/policies">Back to policies</Link>
          </Button>
        }
      />
    );
  }
  const p = policy.data;
  return (
    <>
      <BackLink />
      <PageHeader
        title={`Edit policy ${p.name}`}
        description={
          <span className="inline-flex flex-wrap items-center gap-2">
            <PolicyTypeBadge type={p.type} /> in <EnvironmentName environment={environment} />. Changes reach the gateway on
            the next publish.
          </span>
        }
      />
      {!canManageSecurity(role) ? <p className="text-sm text-text-muted">{manageSecurityHint(role, "change policies")}</p> : null}
      {p.type === "webhook_signature" && p.active_secret_count === 0 ? <NoActiveSecretWarning className="max-w-3xl" /> : null}
      <PolicyForm key={`${p.id}-${p.version}`} type={p.type} environment={environment} policy={p} />
      {p.type === "webhook_signature" ? <WebhookSecretsPanel policy={p} /> : null}
    </>
  );
}

function PolicyForm({ type, environment, policy }: { type: PolicyType; environment: Environment; policy?: Policy }) {
  const props = { environment };
  switch (type) {
    case "rate_limit":
      return <RateLimitPolicyForm {...props} policy={policy?.type === "rate_limit" ? policy : undefined} />;
    case "ip":
      return <IpPolicyForm {...props} policy={policy?.type === "ip" ? policy : undefined} />;
    case "cors":
      return <CorsPolicyForm {...props} policy={policy?.type === "cors" ? policy : undefined} />;
    case "webhook_signature":
      return <WebhookSignaturePolicyForm {...props} policy={policy?.type === "webhook_signature" ? policy : undefined} />;
  }
}
