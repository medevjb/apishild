/**
 * Runs once per server process before requests are rendered. Installs the forwarding-header guard
 * that keeps a browser-sent X-Forwarded-For from reaching Laravel (src/lib/forwarded-headers.ts).
 */
export async function register(): Promise<void> {
  if (process.env.NEXT_RUNTIME !== "nodejs") return;
  const { installForwardedHeaderGuard } = await import("@/lib/forwarded-header-guard");
  installForwardedHeaderGuard();
}
