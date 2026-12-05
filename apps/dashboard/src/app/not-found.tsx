import Link from "next/link";

export default function NotFound() {
  return (
    <main className="mx-auto flex min-h-svh max-w-lg flex-col justify-center gap-3 px-4">
      <p className="text-sm font-semibold text-primary-text">404</p>
      <h1 className="text-xl font-semibold">Page not found</h1>
      <p className="text-sm text-text-muted">
        This page does not exist. Pages for services, routes and other gateway features appear as their phases ship.
      </p>
      <p>
        <Link href="/" className="text-sm font-medium text-primary-text underline underline-offset-4">
          Go to Overview
        </Link>
      </p>
    </main>
  );
}
