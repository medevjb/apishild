import { isApiError } from "@/lib/api/errors";

export interface LoginErrorView {
  /** Message for the form-level alert. */
  summary: string;
  detail?: string;
  /** Server field errors to map onto inputs. */
  fields: Partial<Record<"email" | "password", string>>;
}

/** Maps a failed POST /auth/login to what the form shows (docs/API.md §4: 422 / 429 semantics). */
export function describeLoginError(error: unknown): LoginErrorView {
  if (!isApiError(error)) return { summary: "Sign-in failed. Try again.", fields: {} };
  if (error.status === 422 && error.code === "invalid_credentials") {
    return { summary: "Email or password is incorrect.", fields: {} };
  }
  if (error.status === 422) {
    return {
      summary: "Check the highlighted fields.",
      fields: { email: error.fields.email?.[0], password: error.fields.password?.[0] },
    };
  }
  if (error.status === 429) {
    const wait = error.retryAfter;
    return {
      summary: "Too many sign-in attempts.",
      detail: wait
        ? `Try again in ${wait} second${wait === 1 ? "" : "s"}.`
        : "Wait a moment before trying again.",
      fields: {},
    };
  }
  if (error.status === 0) return { summary: "Could not reach the server.", detail: error.message, fields: {} };
  return {
    summary: "Sign-in failed.",
    detail: error.requestId ? `${error.message} (request ID ${error.requestId})` : error.message,
    fields: {},
  };
}
