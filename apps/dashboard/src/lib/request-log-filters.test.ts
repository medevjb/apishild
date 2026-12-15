import { describe, expect, it } from "vitest";

import {
  DEFAULT_REQUEST_LOG_FILTERS,
  activeFilterCount,
  buildRequestLogQuery,
  filtersFromSearchParams,
  validateRequestLogFilters,
} from "./request-log-filters";

const W = { from: "2026-12-05T10:00:00.000Z", to: "2026-12-06T10:00:00.000Z" };
const ROUTE = "0193a6b2-0000-7000-8000-00000000r001".replace("r", "a");
const REQ = "0193A6B2-7C1E-7A3B-9F10-2B6F4B8E2D11";

describe("buildRequestLogQuery", () => {
  it("always sends the resolved window and the page size", () => {
    expect(buildRequestLogQuery(DEFAULT_REQUEST_LOG_FILTERS, W, { limit: 50 })).toEqual({ limit: 50, ...W });
  });

  it("maps every filter onto the documented query parameters", () => {
    const query = buildRequestLogQuery(
      {
        range: "1h",
        routeId: ROUTE,
        consumerId: ROUTE,
        method: "POST",
        statusClass: "5xx",
        status: "0",
        requestId: ` ${REQ} `,
        minDurationMs: "250",
      },
      W,
      { limit: 50, cursor: "abc" },
    );
    expect(query).toEqual({
      limit: 50,
      cursor: "abc",
      ...W,
      route_id: ROUTE,
      consumer_id: ROUTE,
      method: "POST",
      status_class: "5xx",
      status: 0,
      request_id: REQ.toLowerCase(),
      min_duration_ms: 250,
    });
  });

  it("never sends malformed values the API would reject", () => {
    const filters = { ...DEFAULT_REQUEST_LOG_FILTERS, status: "700", requestId: "not-a-uuid", minDurationMs: "-5", method: "BREW" };
    expect(validateRequestLogFilters(filters)).toEqual({
      status: expect.stringContaining("0 to 599"),
      requestId: expect.stringContaining("UUID"),
      minDurationMs: expect.stringContaining("0 to 300000"),
    });
    expect(buildRequestLogQuery(filters, W, { limit: 50 })).toEqual({ limit: 50, ...W });
  });

  it("counts active filters (the range is not a filter)", () => {
    expect(activeFilterCount(DEFAULT_REQUEST_LOG_FILTERS)).toBe(0);
    expect(activeFilterCount({ ...DEFAULT_REQUEST_LOG_FILTERS, range: "7d", method: "GET", status: "404" })).toBe(2);
  });
});

describe("filtersFromSearchParams", () => {
  it("accepts links from Analytics and Overview and drops unknown values", () => {
    const params = new URLSearchParams({
      route_id: ROUTE,
      request_id: "javascript:alert(1)",
      status_class: "5xx",
      method: "<b>",
      range: "6h",
    });
    expect(filtersFromSearchParams(params)).toEqual({
      ...DEFAULT_REQUEST_LOG_FILTERS,
      range: "6h",
      routeId: ROUTE,
      statusClass: "5xx",
    });
  });
});
