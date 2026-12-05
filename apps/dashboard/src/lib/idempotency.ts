import { isApiError } from "@/lib/api/errors";

/**
 * Idempotency keys for publish and rollback (docs/API.md §9).
 *
 * One key per user action. If the attempt ends without a definitive answer (network failure,
 * 5xx, 429 throttling, or 409 `idempotency_key_in_flight`), retrying the *same* request reuses
 * the key, so the server replays or deduplicates instead of publishing twice. Any definitive
 * response (2xx, or a stored 4xx such as 409 `no_changes` or 422) settles the action and the next
 * attempt gets a new key. A different request body always gets a new key (the server would
 * answer 422 `idempotency_key_reused`).
 */

const KEY_PATTERN = /^[A-Za-z0-9_-]{1,128}$/;

export function generateIdempotencyKey(): string {
  const cryptoApi = globalThis.crypto;
  if (cryptoApi && typeof cryptoApi.randomUUID === "function") return cryptoApi.randomUUID();
  const bytes = new Uint8Array(16);
  cryptoApi.getRandomValues(bytes);
  return Array.from(bytes, (b) => b.toString(16).padStart(2, "0")).join("");
}

export function isValidIdempotencyKey(key: string): boolean {
  return KEY_PATTERN.test(key);
}

/** True when the outcome of an attempt is unknown and a retry must reuse the same key. */
export function shouldReuseKey(error: unknown): boolean {
  if (!isApiError(error)) return true; // unknown failure (e.g. aborted): be safe and reuse
  if (error.status === 0) return true; // network error
  if (error.status >= 500) return true; // 5xx releases the key server-side; reuse is safe
  if (error.status === 429) return true;
  if (error.code === "idempotency_key_in_flight") return true;
  return false;
}

export interface IdempotencyKeys {
  /** Key for this request: the pending key when retrying the same request, otherwise a new one. */
  keyFor(fingerprint: string): string;
  /** Records the attempt's outcome. Pass the error for failures, nothing for success. */
  settle(error?: unknown): void;
  readonly pendingKey: string | null;
}

export function createIdempotencyKeys(generate: () => string = generateIdempotencyKey): IdempotencyKeys {
  let pending: { key: string; fingerprint: string } | null = null;
  return {
    keyFor(fingerprint) {
      if (pending && pending.fingerprint === fingerprint) return pending.key;
      pending = { key: generate(), fingerprint };
      return pending.key;
    },
    settle(error) {
      if (error === undefined || !shouldReuseKey(error)) pending = null;
    },
    get pendingKey() {
      return pending?.key ?? null;
    },
  };
}

/**
 * Runs one attempt with the right key and settles it. `fingerprint` identifies the request
 * (endpoint + environment + body).
 */
export async function runIdempotent<T>(
  keys: IdempotencyKeys,
  fingerprint: string,
  attempt: (key: string) => Promise<T>,
): Promise<T> {
  const key = keys.keyFor(fingerprint);
  try {
    const result = await attempt(key);
    keys.settle();
    return result;
  } catch (error) {
    keys.settle(error);
    throw error;
  }
}
