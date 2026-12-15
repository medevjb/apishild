package main

import (
	"regexp"
	"strings"
	"testing"
	"time"
)

var (
	sampleRE  = regexp.MustCompile(`^apishield_telemetry_[a-z_]+(\{reason="(queue_full|db_error|commit_unknown)"\})? [0-9]+(\.[0-9]+)?$`)
	commentRE = regexp.MustCompile(`^# (HELP|TYPE) apishield_telemetry_[a-z_]+ .+$`)
)

// §14.10.4 / TEL-08 / T-TEL-06: exactly the contract metric names, no label
// but reason, and the series set does not depend on traffic (10,000 distinct
// paths change values, never the series).
func TestTEL08MetricsSeriesFixed(t *testing.T) {
	logs := &syncBuffer{}
	st := newFakeStore(t)
	p, cnt := testPipeline(t, testConfig(), st, logs)
	h := &metricsHandler{cnt: cnt, queue: func() int { return len(p.queue) }, capacity: 10000}
	series := func() []string {
		var out []string
		for _, l := range strings.Split(strings.TrimSpace(h.render()), "\n") {
			if strings.HasPrefix(l, "#") {
				if !commentRE.MatchString(l) {
					t.Fatalf("bad comment line %q", l)
				}
				continue
			}
			if !sampleRE.MatchString(l) {
				t.Fatalf("bad sample line %q", l)
			}
			out = append(out, l[:strings.LastIndexByte(l, ' ')])
		}
		return out
	}
	before := series()
	want := []string{
		"apishield_telemetry_entries_received_total",
		"apishield_telemetry_entries_written_total",
		"apishield_telemetry_entries_unattributed_total",
		"apishield_telemetry_entries_invalid_total",
		`apishield_telemetry_entries_dropped_total{reason="queue_full"}`,
		`apishield_telemetry_entries_dropped_total{reason="db_error"}`,
		`apishield_telemetry_entries_dropped_total{reason="commit_unknown"}`,
		"apishield_telemetry_messages_rejected_total",
		"apishield_telemetry_batches_written_total",
		"apishield_telemetry_batches_failed_total",
		"apishield_telemetry_queue_depth",
		"apishield_telemetry_queue_capacity",
		"apishield_telemetry_streams_active",
		"apishield_telemetry_last_write_timestamp_seconds",
	}
	if strings.Join(before, "\n") != strings.Join(want, "\n") {
		t.Fatalf("series:\n%s", strings.Join(before, "\n"))
	}

	s := &alsServer{logName: defaultLogName, cnt: cnt, pipe: p, log: p.log, now: time.Now}
	now := time.Now()
	for i := 0; i < 10000; i++ {
		e := entry(t, now)
		e.Request.Path = "/v1/items/" + canary + "-" + strings.Repeat("x", i%50) + string(rune('a'+i%26))
		s.ingest(entryList(e))
	}
	p.process(t.Context(), takeAll(p))
	after := series()
	if strings.Join(before, "\n") != strings.Join(after, "\n") {
		t.Fatal("series changed with traffic")
	}
	out := h.render()
	if strings.Contains(out, canary) || strings.Contains(out, "/v1/items") || strings.Contains(out, tRoute) || strings.Contains(out, tEnv) {
		t.Fatal("metrics output contains paths or ids")
	}
	if !strings.Contains(out, "apishield_telemetry_entries_written_total 10000") {
		t.Fatalf("written count:\n%s", out)
	}
	// Aggregates collapse all 10,000 paths into (route, minute, class) keys.
	if len(st.committed) != 1 || len(st.committed[0].aggKeys) > 2 {
		t.Fatalf("aggregate keys %d", len(st.committed[0].aggKeys))
	}
}
