package main

import (
	"fmt"
	"net/http"
	"strings"
)

// Prometheus text endpoint on metrics.sock (GATEWAY_CONTRACT §14.10.4),
// written with the standard library. Only GET /telemetry/metrics; everything
// else is 404. No label except reason: no tenant, route, path or identity
// label exists (TEL-08, T-TEL-06).

const metricsPath = "/telemetry/metrics"

type metricsHandler struct {
	cnt      *counters
	queue    func() int
	capacity int
}

func (h *metricsHandler) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet || r.URL.Path != metricsPath {
		http.NotFound(w, r)
		return
	}
	w.Header().Set("Content-Type", "text/plain; version=0.0.4")
	w.Header().Set("Cache-Control", "no-store")
	_, _ = w.Write([]byte(h.render()))
}

func (h *metricsHandler) render() string {
	c := h.cnt
	var b strings.Builder
	metric := func(name, typ, help string, samples ...string) {
		fmt.Fprintf(&b, "# HELP apishield_telemetry_%s %s\n# TYPE apishield_telemetry_%s %s\n", name, help, name, typ)
		for _, s := range samples {
			fmt.Fprintf(&b, "apishield_telemetry_%s\n", s)
		}
	}
	i := func(name string, v int64) string { return fmt.Sprintf("%s %d", name, v) }
	metric("entries_received_total", "counter", "Access-log entries received from Envoy.",
		i("entries_received_total", c.received.Load()))
	metric("entries_written_total", "counter", "Entries committed to request_logs.",
		i("entries_written_total", c.written.Load()))
	metric("entries_unattributed_total", "counter", "Entries matching no known route (never stored).",
		i("entries_unattributed_total", c.unattributed.Load()))
	metric("entries_invalid_total", "counter", "Entries failing validation.",
		i("entries_invalid_total", c.invalid.Load()))
	metric("entries_dropped_total", "counter", "Entries dropped, by reason.",
		i(`entries_dropped_total{reason="queue_full"}`, c.droppedQueueFull.Load()),
		i(`entries_dropped_total{reason="db_error"}`, c.droppedDBError.Load()),
		i(`entries_dropped_total{reason="commit_unknown"}`, c.commitUnknown.Load()))
	metric("messages_rejected_total", "counter", "Stream messages rejected (identifier, decoding, tcp_logs).",
		i("messages_rejected_total", c.messagesRejected.Load()))
	metric("batches_written_total", "counter", "Batches committed.",
		i("batches_written_total", c.batchesWritten.Load()))
	metric("batches_failed_total", "counter", "Batches not committed.",
		i("batches_failed_total", c.batchesFailed.Load()))
	metric("queue_depth", "gauge", "Entries waiting in the queue.",
		i("queue_depth", int64(h.queue())))
	metric("queue_capacity", "gauge", "Queue capacity.",
		i("queue_capacity", int64(h.capacity)))
	metric("streams_active", "gauge", "Open access-log streams.",
		i("streams_active", c.streamsActive.Load()))
	last := 0.0
	if ns := c.lastWriteUnixNs.Load(); ns > 0 {
		last = float64(ns) / 1e9
	}
	metric("last_write_timestamp_seconds", "gauge", "Unix time of the last committed transaction (0 if none).",
		fmt.Sprintf("last_write_timestamp_seconds %.3f", last))
	return b.String()
}
