import { StatusBadge } from "@/components/gateway/status-badge";
import { RelativeTime } from "@/components/gateway/time";
import type { JwtIssuer } from "@/lib/api/types";
import { jwksReasonText } from "@/lib/security";

/** Where the issuer's keys come from and how the last fetch went (url sources). */
export function JwksSourceStatus({ issuer, compact = false }: { issuer: JwtIssuer; compact?: boolean }) {
  const count = `${issuer.jwks_key_count} key${issuer.jwks_key_count === 1 ? "" : "s"}`;
  if (issuer.jwks_source === "inline") {
    return (
      <span className="flex flex-col">
        <span>{count}</span>
        <span className="text-xs text-text-muted">Pasted JWKS</span>
      </span>
    );
  }
  const error = issuer.jwks_last_error;
  return (
    <span className="flex flex-col items-start gap-0.5">
      <span>{count}</span>
      {error ? (
        <StatusBadge
          status={{
            label: "Last fetch failed",
            tone: "danger",
            icon: "x",
            description: jwksReasonText(error) ?? error,
          }}
        />
      ) : null}
      <span className="text-xs text-text-muted">
        {compact ? "From URL" : <code className="font-mono break-all">{issuer.jwks_url}</code>}
        {issuer.jwks_fetched_at ? (
          <>
            {" "}
            · fetched <RelativeTime iso={issuer.jwks_fetched_at} />
          </>
        ) : (
          " · never fetched"
        )}
      </span>
      {error && !compact ? <span className="text-xs text-danger">{jwksReasonText(error) ?? error} The stored keys are kept.</span> : null}
    </span>
  );
}
