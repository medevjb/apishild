package main

import (
	"testing"
	"time"
)

// TEL-17 / TEL-18: the DOMAIN_MODEL §7.3 shared vector. The PHP percentile
// code must produce the same indexes for the same inputs.
func TestBucketVectorSet1(t *testing.T) {
	vector := []struct {
		us   int64
		want int
	}{
		{0, 0}, {250, 0}, {251, 1}, {999, 2}, {1000, 2}, {1001, 3}, {7500, 6},
		{30000000, 23}, {30000001, 24}, {2147483647, 24},
	}
	for _, v := range vector {
		if got := bucketIndex(v.us); got != v.want {
			t.Fatalf("bucketIndex(%d) = %d, want %d", v.us, got, v.want)
		}
	}
	if len(bucketUpperUS) != 24 || bucketCount != 25 || boundarySet != 1 {
		t.Fatal("boundary set 1 must have 24 upper bounds and 25 buckets")
	}
	for i := 1; i < len(bucketUpperUS); i++ {
		if bucketUpperUS[i] <= bucketUpperUS[i-1] {
			t.Fatal("upper bounds must increase")
		}
	}
	want := []int64{250, 500, 1000, 2000, 3000, 5000, 7500, 10000, 15000, 20000, 30000, 50000,
		75000, 100000, 150000, 200000, 300000, 500000, 750000, 1000000, 2000000, 5000000, 10000000, 30000000}
	for i, u := range want {
		if bucketUpperUS[i] != u {
			t.Fatalf("upper[%d] = %d, want %d", i, bucketUpperUS[i], u)
		}
	}
}

// Every bucket's exact upper bound and the next microsecond.
func TestBucketEdges(t *testing.T) {
	for i, u := range bucketUpperUS {
		if bucketIndex(u) != i || bucketIndex(u+1) != i+1 {
			t.Fatalf("edge %d (%d µs)", i, u)
		}
	}
}

// TEL-19 (unit part): aggregation keys are (environment, route, UTC minute,
// status class); Σ buckets = request_count; durations summed.
func TestAggregateRows(t *testing.T) {
	envA, envB := mustUUID(t, tEnv), mustUUID(t, tOrg)
	org := mustUUID(t, tOrg)
	route := mustUUID(t, tRoute)
	base := time.Date(2026, 12, 6, 10, 15, 0, 0, time.UTC)
	mk := func(env uuid16, at time.Time, class int16, dur int32) attributedRow {
		return attributedRow{row: row{routeID: route, occurredAt: at, statusClass: class, durationUS: dur},
			owner: routeOwner{environmentID: env, organizationID: org}}
	}
	rows := []attributedRow{
		mk(envA, base, 2, 100),
		mk(envA, base.Add(59*time.Second+999999*time.Microsecond), 2, 251),
		mk(envA, base.Add(60*time.Second), 2, 1000),
		mk(envA, base.Add(time.Second), 5, 40000000),
		mk(envB, base, 2, 0),
		mk(envA, base.Add(2*time.Second), 0, 7500),
	}
	keys, aggs := aggregateRows(rows)
	if len(keys) != 5 || len(aggs) != 5 {
		t.Fatalf("got %d keys, want 5", len(keys))
	}
	k := aggKey{environmentID: envA, routeID: route, bucketStart: base.Unix(), statusClass: 2}
	a := aggs[k]
	if a == nil || a.requestCount != 2 || a.durationSumUS != 351 || a.buckets[0] != 1 || a.buckets[1] != 1 {
		t.Fatalf("first minute class 2: %+v", a)
	}
	var total int64
	for _, k := range keys {
		a := aggs[k]
		var sum int64
		for _, c := range a.buckets {
			sum += c
		}
		if sum != a.requestCount {
			t.Fatalf("Σ buckets %d != request_count %d", sum, a.requestCount)
		}
		total += a.requestCount
		if time.Unix(k.bucketStart, 0).UTC().Second() != 0 {
			t.Fatal("bucket_start not on a minute")
		}
	}
	if total != int64(len(rows)) {
		t.Fatalf("aggregated %d of %d rows", total, len(rows))
	}
	if aggs[aggKey{environmentID: envA, routeID: route, bucketStart: base.Unix(), statusClass: 5}].buckets[24] != 1 {
		t.Fatal("40 s request must land in the overflow bucket")
	}
}
