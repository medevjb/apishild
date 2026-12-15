import { GlobeLockIcon, KeyRoundIcon, LockOpenIcon, NetworkIcon, RepeatIcon, ShieldCheckIcon, SignatureIcon, TimerIcon } from "lucide-react";

import type { Policy, PolicyType, RouteAuth } from "@/lib/api/types";
import { POLICY_TYPE_LABELS, ROUTE_AUTH_LABELS } from "@/lib/security";
import { cn } from "@/lib/utils";

const BADGE = "inline-flex h-5 items-center gap-1 rounded-sm border px-1.5 text-xs font-medium whitespace-nowrap";

/** Route auth mode as icon + text (never colour alone). */
export function AuthBadge({ auth, issuerName }: { auth: RouteAuth; issuerName?: string | null }) {
  const Icon = auth === "none" ? LockOpenIcon : auth === "jwt" ? ShieldCheckIcon : KeyRoundIcon;
  return (
    <span
      className={cn(BADGE, auth === "none" ? "border-border bg-surface-2 text-text-muted" : "border-info/30 bg-info-subtle text-info")}
      title={auth === "jwt" && issuerName ? `JWT issued by ${issuerName}` : undefined}
    >
      <Icon className="size-3.5" aria-hidden />
      {ROUTE_AUTH_LABELS[auth]}
      {auth === "jwt" && issuerName ? <span className="sr-only">, issuer {issuerName}</span> : null}
    </span>
  );
}

const POLICY_ICONS: Record<PolicyType, typeof TimerIcon> = {
  rate_limit: TimerIcon,
  ip: NetworkIcon,
  cors: GlobeLockIcon,
  webhook_signature: SignatureIcon,
};

export function PolicyTypeBadge({ type, name }: { type: PolicyType; name?: string }) {
  const Icon = POLICY_ICONS[type];
  return (
    <span className={cn(BADGE, "border-border bg-surface-2 text-foreground")} title={name}>
      <Icon className="size-3.5 text-text-muted" aria-hidden />
      {POLICY_TYPE_LABELS[type]}
      {name ? <span className="sr-only">: {name}</span> : null}
    </span>
  );
}

export function RetriesBadge({ count }: { count: number }) {
  return (
    <span className={cn(BADGE, "border-border bg-surface-2 text-text-muted")}>
      <RepeatIcon className="size-3.5" aria-hidden />
      {count} {count === 1 ? "retry" : "retries"}
    </span>
  );
}

/** Auth, attached policies and retries of a route, for tables and the editor preview. */
export function RouteSecurityBadges({
  auth,
  issuerName,
  policies,
  unknownPolicies = 0,
  retries,
}: {
  auth: RouteAuth;
  issuerName?: string | null;
  policies: readonly Policy[];
  unknownPolicies?: number;
  retries?: number | null;
}) {
  return (
    <span className="inline-flex flex-wrap gap-1">
      <AuthBadge auth={auth} issuerName={issuerName} />
      {policies.map((p) => (
        <PolicyTypeBadge key={p.id} type={p.type} name={p.name} />
      ))}
      {unknownPolicies > 0 ? (
        <span className={cn(BADGE, "border-border bg-surface-2 text-text-muted")}>
          {unknownPolicies} polic{unknownPolicies === 1 ? "y" : "ies"}
        </span>
      ) : null}
      {retries ? <RetriesBadge count={retries} /> : null}
    </span>
  );
}
