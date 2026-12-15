import { describe, expect, it } from "vitest";

import { hasInvisibleCharacters, toVisibleText } from "./literal-text";
import { latencyRows, latencySummary, mainSeries, metricsQuery, trafficRows, trafficSummary } from "./metrics";
import {
  formatBucket,
  formatBytes,
  formatDurationMs,
  formatPercent,
  httpStatusPresentation,
  notEnoughDataText,
  percentileBounds,
  resolveWindow,
  statusClassOf,
  telemetryNotice,
} from "./telemetry";
import { metrics, NO_DATA, percentile, point } from "@/test/telemetry-fixtures";

describe("units (DESIGN_SYSTEM §3.4)", () => {
  it("formats durations in ms below 1 s and s above", () => {
    expect(formatDurationMs(0.42)).toBe("0.42 ms");
    expect(formatDurationMs(3.25)).toBe("3.3 ms");
    expect(formatDurationMs(184.4)).toBe("184 ms");
    expect(formatDurationMs(1400)).toBe("1.4 s");
    expect(formatDurationMs(null)).toBe("—");
  });

  it("formats bytes in binary units and rates with one decimal", () => {
    expect(formatBytes(512)).toBe("512 B");
    expect(formatBytes(1536)).toBe("1.5 KiB");
    expect(formatBytes(1_048_576)).toBe("1.0 MiB");
    expect(formatPercent(10 / 240)).toBe("4.2%");
    expect(formatPercent(null)).toBe("—");
  });

  it("labels buckets in UTC by granularity", () => {
    expect(formatBucket("2026-12-06T09:58:00Z", 60)).toBe("09:58");
    expect(formatBucket("2026-12-06T09:00:00Z", 3600)).toBe("12-06 09:00");
    expect(formatBucket("2026-12-06T00:00:00Z", 86400)).toBe("12-06");
  });
});

describe("status classes", () => {
  it("derives the class and presents status 0 as no response", () => {
    expect(statusClassOf(0)).toBe("none");
    expect(statusClassOf(404)).toBe("4xx");
    expect(httpStatusPresentation(0, "none")).toMatchObject({ label: "No response", tone: "danger" });
    expect(httpStatusPresentation(503, "5xx")).toMatchObject({ label: "503", tone: "danger" });
    expect(httpStatusPresentation(429, "4xx")).toMatchObject({ label: "429", tone: "warning" });
    expect(httpStatusPresentation(200, "2xx")).toMatchObject({ label: "200", tone: "success" });
  });
});

describe("time windows (docs/API.md §15.2)", () => {
  it("resolves a preset to a whole-second [from, to) window ending at the anchor", () => {
    const anchor = Date.parse("2026-12-06T10:00:00.750Z");
    expect(resolveWindow("1h", anchor)).toEqual({ from: "2026-12-06T09:00:00.000Z", to: "2026-12-06T10:00:00.000Z" });
    expect(resolveWindow("30d", anchor).from).toBe("2026-11-06T10:00:00.000Z");
    expect(metricsQuery("15m", anchor, { group_by: "route" })).toEqual({
      from: "2026-12-06T09:45:00.000Z",
      to: "2026-12-06T10:00:00.000Z",
      group_by: "route",
    });
  });
});

describe("percentiles (docs/API.md §15.5)", () => {
  it("states the bucket bounds, the overflow bucket, and the sample minimum", () => {
    expect(percentileBounds(percentile(6.1, 5, 7.5))).toBe("between 5.0 ms and 7.5 ms");
    expect(percentileBounds(percentile(30000, 30000, null))).toBe("above 30.0 s (overflow bucket)");
    expect(percentileBounds(NO_DATA)).toBeNull();
    expect(notEnoughDataText(100)).toBe("Not enough data (n < 100)");
  });
});

describe("telemetry status (docs/API.md §15.4)", () => {
  it("is silent when ok and warns when degraded or unavailable", () => {
    expect(telemetryNotice({ status: "ok", last_write_at: null, loss_detected: false })).toBeNull();
    expect(telemetryNotice({ status: "degraded", last_write_at: null, loss_detected: true })?.title).toBe(
      "Logs and metrics for this window may be incomplete",
    );
    expect(telemetryNotice({ status: "unavailable", last_write_at: null, loss_detected: false })?.tone).toBe("danger");
  });
});

describe("chart rows", () => {
  it("derives stacked traffic without inventing values", () => {
    const rows = trafficRows([point("2026-12-06T09:58:00Z", 140, { errors: 4, client_errors: 20 })], 60);
    expect(rows).toEqual([
      { t: "2026-12-06T09:58:00Z", label: "09:58", ok: 116, clientErrors: 20, errors: 4, requests: 140 },
    ]);
    expect(trafficSummary(rows)).toBe("140 requests in total; peak 140 in the bucket starting 09:58 UTC.");
    expect(trafficSummary(trafficRows([point("2026-12-06T09:58:00Z", 0)], 60))).toBe("No traffic in this time range.");
  });

  it("keeps null percentiles as gaps and summarises them", () => {
    const m = metrics();
    const rows = latencyRows(mainSeries(m), 60);
    expect(rows.map((r) => r.p95)).toEqual([6, null]);
    expect(latencySummary(rows, 100)).toBe("Highest p95 6.0 ms in the bucket starting 09:58 UTC; 1 of 2 buckets had enough samples.");
    expect(latencySummary([{ ...rows[1] }], 100)).toBe("No bucket has at least 100 requests, so no percentile is shown.");
  });
});

describe("literal text (TEL-04, FE-03)", () => {
  it("makes CR/LF, ANSI escapes and bidi overrides visible", () => {
    expect(toVisibleText("/v1/a\r\nX-Injected: 1")).toBe("/v1/a\\r\\nX-Injected: 1");
    expect(toVisibleText("\u001b[31mred\u001b[0m")).toBe("\\x1b[31mred\\x1b[0m");
    expect(toVisibleText("abc\u202etxt.exe")).toBe("abc\\u202etxt.exe");
    expect(toVisibleText("\u0000\u007f\t")).toBe("\\0\\x7f\\t");
    expect(toVisibleText('<img src=x onerror="alert(1)">')).toBe('<img src=x onerror="alert(1)">');
    expect(hasInvisibleCharacters("plain")).toBe(false);
    expect(hasInvisibleCharacters("a\nb")).toBe(true);
  });
});
