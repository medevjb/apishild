// Adapted from Studio Admin (MIT) — see THIRD_PARTY_NOTICES.md
// (src/lib/cookie.client.ts: client-side cookie helpers; values are URI-encoded here and
// cookies are SameSite=Lax.)

/** Reads a cookie from a `document.cookie`-style string. Returns the decoded value or null. */
export function readCookie(name: string, cookieString?: string): string | null {
  const source = cookieString ?? (typeof document === "undefined" ? "" : document.cookie);
  for (const part of source.split(";")) {
    const trimmed = part.trim();
    if (!trimmed.startsWith(`${name}=`)) continue;
    const raw = trimmed.slice(name.length + 1);
    try {
      return decodeURIComponent(raw);
    } catch {
      return raw;
    }
  }
  return null;
}

/** Writes a non-sensitive UI preference cookie (theme, sidebar state, workspace selection). */
export function writeCookie(name: string, value: string, maxAgeSeconds = 60 * 60 * 24 * 365): void {
  if (typeof document === "undefined") return;
  document.cookie = `${name}=${encodeURIComponent(value)}; Path=/; Max-Age=${maxAgeSeconds}; SameSite=Lax`;
}

export function deleteCookie(name: string): void {
  if (typeof document === "undefined") return;
  document.cookie = `${name}=; Path=/; Max-Age=0; SameSite=Lax`;
}
