import type { Metadata } from "next";

import { LoginForm } from "@/components/auth/login-form";

export const metadata: Metadata = { title: "Sign in" };

export default function LoginPage() {
  // Read at build/render time on the server; never part of the client bundle's logic otherwise.
  const showDemoHint = process.env.NEXT_PUBLIC_SHOW_DEMO_HINT === "true";
  return (
    <main className="flex min-h-svh flex-col items-center justify-center gap-4 px-4 py-10">
      <div className="w-full max-w-[400px] space-y-6 rounded-lg border bg-surface-1 p-6 shadow-xs">
        <div className="space-y-1">
          <p className="text-sm font-semibold text-primary-text">APIShield</p>
          <h1 className="text-xl font-semibold tracking-[-0.01em]">Sign in</h1>
          <p className="text-sm text-text-muted">Use your workspace account.</p>
        </div>
        <LoginForm />
      </div>
      {showDemoHint ? (
        <aside
          aria-labelledby="demo-heading"
          className="w-full max-w-[400px] rounded-lg border border-dashed p-4 text-sm"
        >
          <h2 id="demo-heading" className="font-medium">
            Local demo
          </h2>
          <p className="mt-1 text-text-muted">
            Demo accounts for the two seeded tenants are listed in the repository README (section
            &ldquo;Demo&rdquo;). They are never pre-filled.
          </p>
        </aside>
      ) : null}
    </main>
  );
}
