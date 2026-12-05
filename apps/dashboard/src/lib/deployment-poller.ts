import { isApiError } from "@/lib/api/errors";
import type { Deployment, DeploymentState } from "@/lib/api/types";

/**
 * Polls a deployment after a 202 publish/rollback until it reaches a terminal state
 * (docs/API.md §10). The server sends `Retry-After: 1` while non-terminal; the poller honours
 * it, backs off gently when the header is missing, and backs off exponentially on transient
 * failures (network, 5xx, 429). It gives up after `maxWaitMs` and reports a timeout rather
 * than pretending to know the outcome.
 */

export const TERMINAL_STATES: ReadonlySet<DeploymentState> = new Set(["applied", "failed", "superseded"]);

export function isTerminal(state: DeploymentState): boolean {
  return TERMINAL_STATES.has(state);
}

export const POLL_DEFAULTS = {
  baseDelayMs: 1_000,
  maxDelayMs: 5_000,
  maxErrorDelayMs: 15_000,
  /** Server observe deadline is 15 s plus one queued deployment; 2 min is generous. */
  maxWaitMs: 120_000,
  maxConsecutiveErrors: 6,
};

/**
 * Delay before the next poll.
 * - after a successful non-terminal poll: `Retry-After` if sent, else grow 1.5× per poll up to 5 s;
 * - after a transient error: 2^n s (n = consecutive errors − 1) capped at 15 s, or the error's
 *   `Retry-After` if larger.
 */
export function nextPollDelay(input: {
  retryAfterSeconds: number | null;
  attempt: number;
  consecutiveErrors: number;
  errorRetryAfterSeconds?: number | null;
}): number {
  const { baseDelayMs, maxDelayMs, maxErrorDelayMs } = POLL_DEFAULTS;
  if (input.consecutiveErrors > 0) {
    const backoff = Math.min(maxErrorDelayMs, baseDelayMs * 2 ** (input.consecutiveErrors - 1));
    const server = input.errorRetryAfterSeconds ? input.errorRetryAfterSeconds * 1000 : 0;
    return Math.min(maxErrorDelayMs, Math.max(backoff, server));
  }
  if (input.retryAfterSeconds !== null && input.retryAfterSeconds > 0) {
    return Math.min(maxDelayMs, input.retryAfterSeconds * 1000);
  }
  return Math.min(maxDelayMs, Math.round(baseDelayMs * 1.5 ** Math.max(0, input.attempt)));
}

export function isTransientPollError(error: unknown): boolean {
  if (!isApiError(error)) return false;
  return error.status === 0 || error.status >= 500 || error.status === 429;
}

export type PollOutcome =
  | { outcome: "terminal"; deployment: Deployment }
  | { outcome: "timeout"; deployment: Deployment };

export interface PollOptions {
  initial: Deployment;
  initialRetryAfterSeconds: number | null;
  fetchDeployment: (signal?: AbortSignal) => Promise<{ deployment: Deployment; retryAfterSeconds: number | null }>;
  onUpdate?: (deployment: Deployment) => void;
  /** Called on a transient error that will be retried. */
  onTransientError?: (error: unknown, delayMs: number) => void;
  signal?: AbortSignal;
  sleep?: (ms: number, signal?: AbortSignal) => Promise<void>;
  now?: () => number;
  maxWaitMs?: number;
}

export function abortableSleep(ms: number, signal?: AbortSignal): Promise<void> {
  return new Promise((resolve, reject) => {
    if (signal?.aborted) {
      reject(signal.reason ?? new DOMException("Aborted", "AbortError"));
      return;
    }
    const timer = setTimeout(() => {
      signal?.removeEventListener("abort", onAbort);
      resolve();
    }, ms);
    const onAbort = () => {
      clearTimeout(timer);
      reject(signal?.reason ?? new DOMException("Aborted", "AbortError"));
    };
    signal?.addEventListener("abort", onAbort, { once: true });
  });
}

/** Resolves with the terminal deployment, or a timeout; rejects on abort or a non-transient error. */
export async function pollDeployment(options: PollOptions): Promise<PollOutcome> {
  const sleep = options.sleep ?? abortableSleep;
  const now = options.now ?? Date.now;
  const maxWaitMs = options.maxWaitMs ?? POLL_DEFAULTS.maxWaitMs;
  const startedAt = now();

  let deployment = options.initial;
  options.onUpdate?.(deployment);
  if (isTerminal(deployment.state)) return { outcome: "terminal", deployment };

  let retryAfter = options.initialRetryAfterSeconds;
  let attempt = 0;
  let consecutiveErrors = 0;
  let errorRetryAfter: number | null = null;

  for (;;) {
    const delay = nextPollDelay({
      retryAfterSeconds: retryAfter,
      attempt,
      consecutiveErrors,
      errorRetryAfterSeconds: errorRetryAfter,
    });
    if (now() - startedAt + delay > maxWaitMs) return { outcome: "timeout", deployment };
    await sleep(delay, options.signal);

    try {
      const result = await options.fetchDeployment(options.signal);
      consecutiveErrors = 0;
      errorRetryAfter = null;
      attempt += 1;
      deployment = result.deployment;
      retryAfter = result.retryAfterSeconds;
      options.onUpdate?.(deployment);
      if (isTerminal(deployment.state)) return { outcome: "terminal", deployment };
    } catch (error) {
      if (options.signal?.aborted) throw error;
      if (!isTransientPollError(error)) throw error;
      consecutiveErrors += 1;
      if (consecutiveErrors > POLL_DEFAULTS.maxConsecutiveErrors) throw error;
      errorRetryAfter = isApiError(error) ? error.retryAfter : null;
      options.onTransientError?.(
        error,
        nextPollDelay({ retryAfterSeconds: null, attempt, consecutiveErrors, errorRetryAfterSeconds: errorRetryAfter }),
      );
    }
  }
}
