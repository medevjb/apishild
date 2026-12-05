import { CopyButton } from "@/components/feedback/copy-button";
import { shortDigest } from "@/lib/format";

/** Truncated SHA-256 in mono with copy (DESIGN_SYSTEM §3.3). */
export function Digest({ value, label = "digest" }: { value: string | null | undefined; label?: string }) {
  if (!value) return <span className="text-text-subtle">None</span>;
  return (
    <span className="inline-flex items-center gap-0.5">
      <code className="font-mono text-xs" title={value}>
        {shortDigest(value)}
      </code>
      <CopyButton value={value} label={`Copy ${label}`} />
    </span>
  );
}
