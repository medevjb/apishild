import { cn } from "@/lib/utils";

const METHOD_CLASS: Record<string, string> = {
  GET: "text-method-get bg-info-subtle border-method-get/30",
  POST: "text-method-post bg-success-subtle border-method-post/30",
  PUT: "text-method-put bg-warning-subtle border-method-put/30",
  PATCH: "text-method-patch bg-method-patch-subtle border-method-patch/30",
  DELETE: "text-method-delete bg-danger-subtle border-method-delete/30",
};

/** Literal method text in a fixed-width badge (DESIGN_SYSTEM §2.7). `*` renders as ANY. */
export function MethodBadge({ method }: { method: string }) {
  const label = method === "*" ? "ANY" : method;
  return (
    <span
      className={cn(
        "inline-flex h-5 min-w-[3.25rem] items-center justify-center rounded-sm border px-1.5 font-mono text-2xs font-semibold tracking-[0.02em]",
        METHOD_CLASS[method] ?? "border-method-other/30 bg-surface-2 text-method-other",
      )}
    >
      {label}
    </span>
  );
}

export function MethodList({ methods }: { methods: readonly string[] }) {
  return (
    <span className="inline-flex flex-wrap gap-1" aria-label={`Methods: ${methods.map((m) => (m === "*" ? "any" : m)).join(", ")}`}>
      {methods.map((m) => (
        <MethodBadge key={m} method={m} />
      ))}
    </span>
  );
}
