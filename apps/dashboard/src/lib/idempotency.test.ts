import { describe, expect, it } from "vitest";

import { ApiError } from "@/lib/api/errors";

import {
  createIdempotencyKeys,
  generateIdempotencyKey,
  isValidIdempotencyKey,
  runIdempotent,
  shouldReuseKey,
} from "./idempotency";

const err = (status: number, code: string) => new ApiError({ status, code, message: code });

function counter() {
  let n = 0;
  return () => `key-${++n}`;
}

describe("generateIdempotencyKey", () => {
  it("matches the contract pattern", () => {
    const key = generateIdempotencyKey();
    expect(isValidIdempotencyKey(key)).toBe(true);
    expect(generateIdempotencyKey()).not.toBe(key);
  });
});

describe("shouldReuseKey", () => {
  it.each([
    [err(0, "network_error"), true],
    [err(500, "server_error"), true],
    [err(503, "service_unavailable"), true],
    [err(429, "rate_limited"), true],
    [err(409, "idempotency_key_in_flight"), true],
    [err(409, "no_changes"), false],
    [err(422, "configuration_invalid"), false],
    [err(422, "idempotency_key_reused"), false],
    [err(403, "forbidden"), false],
  ])("%s → %s", (error, expected) => {
    expect(shouldReuseKey(error)).toBe(expected);
  });
});

describe("createIdempotencyKeys", () => {
  it("reuses the key when the same request is retried after a network failure", async () => {
    const keys = createIdempotencyKeys(counter());
    const sent: string[] = [];
    await expect(
      runIdempotent(keys, "publish:{}", async (key) => {
        sent.push(key);
        throw err(0, "network_error");
      }),
    ).rejects.toBeInstanceOf(ApiError);
    await runIdempotent(keys, "publish:{}", async (key) => {
      sent.push(key);
      return "ok";
    });
    expect(sent).toEqual(["key-1", "key-1"]);
  });

  it("reuses the key after a 5xx and after idempotency_key_in_flight", async () => {
    const keys = createIdempotencyKeys(counter());
    const sent: string[] = [];
    for (const error of [err(502, "server_error"), err(409, "idempotency_key_in_flight")]) {
      await runIdempotent(keys, "f", async (key) => {
        sent.push(key);
        throw error;
      }).catch(() => undefined);
    }
    expect(sent).toEqual(["key-1", "key-1"]);
  });

  it("uses a new key for the next user action after success", async () => {
    const keys = createIdempotencyKeys(counter());
    const first = await runIdempotent(keys, "f", async (key) => key);
    const second = await runIdempotent(keys, "f", async (key) => key);
    expect(first).toBe("key-1");
    expect(second).toBe("key-2");
  });

  it("uses a new key after a definitive 4xx (e.g. no_changes)", async () => {
    const keys = createIdempotencyKeys(counter());
    await runIdempotent(keys, "f", async () => {
      throw err(409, "no_changes");
    }).catch(() => undefined);
    expect(keys.pendingKey).toBeNull();
    expect(keys.keyFor("f")).toBe("key-2");
  });

  it("uses a new key when the request body changes", () => {
    const keys = createIdempotencyKeys(counter());
    expect(keys.keyFor("rollback:v1")).toBe("key-1");
    expect(keys.keyFor("rollback:v2")).toBe("key-2");
  });
});
