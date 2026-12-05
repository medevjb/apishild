import { describe, expect, it, vi } from "vitest";

import { ApiError } from "@/lib/api/errors";
import type { Deployment, DeploymentState } from "@/lib/api/types";

import { POLL_DEFAULTS, isTerminal, nextPollDelay, pollDeployment } from "./deployment-poller";

function deployment(state: DeploymentState, extra: Partial<Deployment> = {}): Deployment {
  return {
    id: "d1",
    organization_id: "o",
    environment_id: "e",
    configuration_version_id: "c",
    configuration_version_number: 3,
    kind: "publish",
    state,
    reason: null,
    message: null,
    rejected_resource: null,
    composition_digest: null,
    previous_applied_version_id: null,
    superseded_by_deployment_id: null,
    requested_by: null,
    queued_at: "2026-12-05T10:00:00Z",
    writing_at: null,
    observing_at: null,
    finished_at: null,
    ...extra,
  };
}

/** Fake clock: sleep advances time instantly and records delays. */
function fakeClock() {
  let time = 0;
  const delays: number[] = [];
  return {
    delays,
    now: () => time,
    sleep: async (ms: number) => {
      delays.push(ms);
      time += ms;
    },
  };
}

describe("isTerminal", () => {
  it("treats applied, failed and superseded as terminal", () => {
    expect(["applied", "failed", "superseded"].every((s) => isTerminal(s as DeploymentState))).toBe(true);
    expect(["queued", "writing", "observing"].some((s) => isTerminal(s as DeploymentState))).toBe(false);
  });
});

describe("nextPollDelay", () => {
  it("honours Retry-After while non-terminal", () => {
    expect(nextPollDelay({ retryAfterSeconds: 1, attempt: 5, consecutiveErrors: 0 })).toBe(1000);
    expect(nextPollDelay({ retryAfterSeconds: 3, attempt: 0, consecutiveErrors: 0 })).toBe(3000);
  });

  it("caps Retry-After at the max delay", () => {
    expect(nextPollDelay({ retryAfterSeconds: 60, attempt: 0, consecutiveErrors: 0 })).toBe(POLL_DEFAULTS.maxDelayMs);
  });

  it("grows gently without Retry-After", () => {
    const delays = [0, 1, 2, 3, 10].map((attempt) =>
      nextPollDelay({ retryAfterSeconds: null, attempt, consecutiveErrors: 0 }),
    );
    expect(delays).toEqual([1000, 1500, 2250, 3375, 5000]);
  });

  it("backs off exponentially on errors, capped, honouring a larger Retry-After", () => {
    const delays = [1, 2, 3, 4, 5, 6].map((n) =>
      nextPollDelay({ retryAfterSeconds: 1, attempt: 0, consecutiveErrors: n }),
    );
    expect(delays).toEqual([1000, 2000, 4000, 8000, 15000, 15000]);
    expect(nextPollDelay({ retryAfterSeconds: null, attempt: 0, consecutiveErrors: 1, errorRetryAfterSeconds: 7 })).toBe(
      7000,
    );
  });
});

describe("pollDeployment", () => {
  it("returns immediately when the initial deployment is terminal", async () => {
    const fetchDeployment = vi.fn();
    const result = await pollDeployment({
      initial: deployment("applied"),
      initialRetryAfterSeconds: null,
      fetchDeployment,
    });
    expect(result.outcome).toBe("terminal");
    expect(fetchDeployment).not.toHaveBeenCalled();
  });

  it("polls through the states until applied, reporting each update", async () => {
    const clock = fakeClock();
    const states: DeploymentState[] = ["writing", "observing", "observing", "applied"];
    const fetchDeployment = vi.fn(async () => ({
      deployment: deployment(states.shift()!),
      retryAfterSeconds: 1,
    }));
    const seen: DeploymentState[] = [];
    const result = await pollDeployment({
      initial: deployment("queued"),
      initialRetryAfterSeconds: 1,
      fetchDeployment,
      onUpdate: (d) => seen.push(d.state),
      sleep: clock.sleep,
      now: clock.now,
    });
    expect(result).toMatchObject({ outcome: "terminal", deployment: { state: "applied" } });
    expect(seen).toEqual(["queued", "writing", "observing", "observing", "applied"]);
    expect(clock.delays).toEqual([1000, 1000, 1000, 1000]);
  });

  it.each(["failed", "superseded"] as const)("stops at %s", async (state) => {
    const clock = fakeClock();
    const result = await pollDeployment({
      initial: deployment("queued"),
      initialRetryAfterSeconds: 1,
      fetchDeployment: async () => ({
        deployment: deployment(state, { reason: state === "failed" ? "envoy_rejected" : null }),
        retryAfterSeconds: null,
      }),
      sleep: clock.sleep,
      now: clock.now,
    });
    expect(result).toMatchObject({ outcome: "terminal", deployment: { state } });
  });

  it("retries transient errors with backoff and recovers", async () => {
    const clock = fakeClock();
    const responses: Array<() => Promise<{ deployment: Deployment; retryAfterSeconds: number | null }>> = [
      async () => {
        throw new ApiError({ status: 0, code: "network_error", message: "down" });
      },
      async () => {
        throw new ApiError({ status: 503, code: "service_unavailable", message: "busy" });
      },
      async () => ({ deployment: deployment("applied"), retryAfterSeconds: null }),
    ];
    const onTransientError = vi.fn();
    const result = await pollDeployment({
      initial: deployment("queued"),
      initialRetryAfterSeconds: 1,
      fetchDeployment: () => responses.shift()!(),
      onTransientError,
      sleep: clock.sleep,
      now: clock.now,
    });
    expect(result.outcome).toBe("terminal");
    expect(clock.delays).toEqual([1000, 1000, 2000]);
    expect(onTransientError).toHaveBeenCalledTimes(2);
  });

  it("rethrows non-transient errors", async () => {
    const clock = fakeClock();
    await expect(
      pollDeployment({
        initial: deployment("queued"),
        initialRetryAfterSeconds: 1,
        fetchDeployment: async () => {
          throw new ApiError({ status: 404, code: "not_found", message: "gone" });
        },
        sleep: clock.sleep,
        now: clock.now,
      }),
    ).rejects.toMatchObject({ code: "not_found" });
  });

  it("gives up with a timeout instead of guessing the outcome", async () => {
    const clock = fakeClock();
    const result = await pollDeployment({
      initial: deployment("queued"),
      initialRetryAfterSeconds: 1,
      fetchDeployment: async () => ({ deployment: deployment("observing"), retryAfterSeconds: 1 }),
      sleep: clock.sleep,
      now: clock.now,
      maxWaitMs: 5_000,
    });
    expect(result).toMatchObject({ outcome: "timeout", deployment: { state: "observing" } });
    expect(clock.now()).toBeLessThanOrEqual(5_000);
  });

  it("stops when aborted", async () => {
    const controller = new AbortController();
    const promise = pollDeployment({
      initial: deployment("queued"),
      initialRetryAfterSeconds: 1,
      fetchDeployment: async () => ({ deployment: deployment("writing"), retryAfterSeconds: 1 }),
      signal: controller.signal,
    });
    controller.abort();
    await expect(promise).rejects.toBeDefined();
  });
});
