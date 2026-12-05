/**
 * Resolves the internal URL of the Laravel control plane that Next.js proxies
 * `/api/*` and `/sanctum/*` to, so the browser only ever talks to one origin
 * (ADR-0006). Throws on anything that is not a plain http(s) origin, so a
 * misconfiguration fails at startup instead of proxying somewhere unexpected.
 */
export function resolveBackendUrl(raw: string | undefined): string {
  const value = raw?.trim() || "http://127.0.0.1:8000";

  let url: URL;
  try {
    url = new URL(value);
  } catch {
    throw new Error(`BACKEND_INTERNAL_URL is not a valid URL: "${value}"`);
  }

  if (url.protocol !== "http:" && url.protocol !== "https:") {
    throw new Error(`BACKEND_INTERNAL_URL must use http or https, got "${url.protocol}"`);
  }
  if (url.username || url.password) {
    throw new Error("BACKEND_INTERNAL_URL must not contain credentials");
  }
  if (url.pathname !== "/" || url.search || url.hash) {
    throw new Error("BACKEND_INTERNAL_URL must be an origin without path, query or fragment");
  }

  return url.origin;
}
