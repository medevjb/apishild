import type { NextConfig } from "next";
import { resolveBackendUrl } from "./src/lib/backend-url";
import { STATIC_SECURITY_HEADERS } from "./src/lib/security-headers";

const backendUrl = resolveBackendUrl(process.env.BACKEND_INTERNAL_URL);

const nextConfig: NextConfig = {
  // Self-contained server bundle for the dashboard Docker image (.next/standalone).
  output: "standalone",
  cacheComponents: true,
  partialPrefetching: true,
  poweredByHeader: false,
  turbopack: {
    rules: {
      "*.css": {
        loaders: ["@tailwindcss/turbopack"],
        as: "*.css",
      },
    },
  },
  // Security headers on every response (P5-06). The nonce-based CSP is set per request in src/proxy.ts.
  async headers() {
    return [{ source: "/:path*", headers: [...STATIC_SECURITY_HEADERS] }];
  },
  // Same-origin proxy to the Laravel control plane (ADR-0006): Sanctum session
  // cookies and the XSRF-TOKEN stay first-party on the dashboard origin.
  async rewrites() {
    return [
      { source: "/api/:path*", destination: `${backendUrl}/api/:path*` },
      { source: "/sanctum/:path*", destination: `${backendUrl}/sanctum/:path*` },
    ];
  },
};

export default nextConfig;
