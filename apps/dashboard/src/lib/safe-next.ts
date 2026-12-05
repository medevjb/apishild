/**
 * Validates a post-login redirect target. Only same-origin, absolute paths are accepted; anything
 * that could leave the origin (`//evil`, `https://…`, `/\evil`, control characters) falls back to
 * `/`. Auth pages are never a destination, to avoid redirect loops.
 */
export function safeNextPath(raw: string | null | undefined, fallback = "/"): string {
  if (!raw) return fallback;
  if (raw.length > 2048) return fallback;
  if (!raw.startsWith("/")) return fallback;
  if (raw.startsWith("//") || raw.startsWith("/\\")) return fallback;
  if (/[\u0000-\u001f\u007f\\]/.test(raw)) return fallback;
  try {
    const url = new URL(raw, "http://apishield.invalid");
    if (url.origin !== "http://apishield.invalid") return fallback;
    if (url.pathname === "/login" || url.pathname.startsWith("/login/")) return fallback;
    return `${url.pathname}${url.search}${url.hash}`;
  } catch {
    return fallback;
  }
}

/** `/login?next=<current path>` for the given location (path + query). */
export function loginUrl(currentPathWithQuery?: string | null): string {
  const next = safeNextPath(currentPathWithQuery, "");
  return next && next !== "/" ? `/login?next=${encodeURIComponent(next)}` : "/login";
}
