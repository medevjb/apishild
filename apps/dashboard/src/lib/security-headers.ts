/**
 * Browser security headers (security review P5-06).
 *
 * The static set is sent on every response from next.config `headers()`. The Content-Security-Policy
 * carries a per-request nonce, so it is built in `src/proxy.ts`; Next.js reads the nonce from the
 * request's CSP header and puts it on its own scripts, and the root layout puts it on the theme
 * boot script. Pages are rendered per request for this reason (see src/app/layout.tsx).
 */

export const STATIC_SECURITY_HEADERS: ReadonlyArray<{ key: string; value: string }> = [
  { key: "X-Content-Type-Options", value: "nosniff" },
  { key: "X-Frame-Options", value: "DENY" },
  { key: "Referrer-Policy", value: "strict-origin-when-cross-origin" },
  { key: "Cross-Origin-Opener-Policy", value: "same-origin" },
  {
    key: "Permissions-Policy",
    value: "camera=(), microphone=(), geolocation=(), payment=(), usb=(), browsing-topics=()",
  },
];

/** 128 bits of randomness, base64 (the alphabet Next.js accepts in a nonce). */
export function createNonce(): string {
  const bytes = new Uint8Array(16);
  crypto.getRandomValues(bytes);
  return btoa(String.fromCharCode(...bytes));
}

/**
 * Scripts: only nonce-bearing scripts and what they load ('strict-dynamic'); no inline handlers,
 * no eval outside `next dev`. Styles keep 'unsafe-inline': React, Radix and Recharts render
 * `style` attributes (positions, CSS variables, chart geometry) that a nonce cannot cover, and
 * style injection cannot run code. Everything else is same-origin only; the console talks to
 * Laravel through its own origin (ADR-0006), so connect-src is 'self'.
 */
export function buildContentSecurityPolicy(nonce: string, options: { dev?: boolean } = {}): string {
  const scriptSrc = ["'self'", `'nonce-${nonce}'`, "'strict-dynamic'"];
  if (options.dev) scriptSrc.push("'unsafe-eval'");
  const connectSrc = options.dev ? ["'self'", "ws:", "wss:"] : ["'self'"];
  return [
    "default-src 'self'",
    `script-src ${scriptSrc.join(" ")}`,
    "style-src 'self' 'unsafe-inline'",
    "img-src 'self' data: blob:",
    "font-src 'self'",
    `connect-src ${connectSrc.join(" ")}`,
    "object-src 'none'",
    "base-uri 'none'",
    "form-action 'self'",
    "frame-ancestors 'none'",
    "frame-src 'none'",
    "worker-src 'self' blob:",
    "manifest-src 'self'",
  ].join("; ");
}
