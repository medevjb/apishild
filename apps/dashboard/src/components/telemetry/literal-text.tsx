import { toVisibleText } from "@/lib/literal-text";
import { cn } from "@/lib/utils";

/**
 * Untrusted text (log paths, user agents, OpenAPI summaries) as a plain text node with control
 * and bidi characters shown as escapes. Never a link, never HTML (TEL-04, FE-03, OAS-07).
 */
export function LiteralText({
  value,
  mono = true,
  className,
  empty = "—",
}: {
  value: string | null | undefined;
  mono?: boolean;
  className?: string;
  empty?: string;
}) {
  if (value === null || value === undefined || value === "") {
    return <span className="text-text-subtle">{empty}</span>;
  }
  const visible = toVisibleText(value);
  return (
    <span
      className={cn(mono && "font-mono", "break-all whitespace-pre-wrap [font-variant-ligatures:none]", className)}
      title={visible}
    >
      {visible}
    </span>
  );
}
