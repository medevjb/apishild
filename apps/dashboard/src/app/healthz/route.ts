import { connection } from "next/server";

/**
 * Liveness probe for the dashboard container. Lives outside /api because /api/* is rewritten to
 * Laravel. Makes no backend call; `connection()` keeps it out of the prerendered/cached output.
 */
export async function GET() {
  await connection();
  return Response.json(
    { status: "ok" },
    { headers: { "Cache-Control": "no-store, max-age=0" } },
  );
}
