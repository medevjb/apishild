package main

import (
	"bufio"
	"encoding/json"
	"strings"
	"testing"
	"time"

	"github.com/jackc/pgx/v5/pgconn"
)

// TEL-02 (receiver logs) / LEAK-01: no entry field, metadata, identity,
// request id, Postgres message/detail or password ever reaches the logs, at
// debug level, across every event the receiver can emit.
func TestTEL02LogCanary(t *testing.T) {
	h := newALSHarness(t)
	now := time.Now()
	e := entry(t, now)
	e.Request.UserAgent = canary + "-ua"
	e.Request.Path = "/v1/" + canary + "-path?q=" + canary
	h.send(t, httpMsg(identifier(defaultLogName, "apishield-gateway-1"), e))
	h.send(t, httpMsg(identifier(canary+"-logname", "n1"), e))
	h.send(t, httpMsg(identifier(defaultLogName, canary+" bad node"), e))

	// A database error whose message and detail carry row values.
	st := newFakeStore(t)
	pgErr := &pgconn.PgError{Code: "23514", ConstraintName: "request_logs_path_length",
		Message: "new row violates check constraint " + canary, Detail: "Failing row contains (" + canary + ")"}
	st.writeErr = []error{pgErr, pgErr, pgErr, pgErr, &commitError{err: pgErr}}
	p, cnt := testPipeline(t, testConfig(), st, h.logs)
	cnt.received.Add(2)
	r := validRow(t)
	r.path = "/" + canary
	p.enqueue(r)
	p.process(t.Context(), takeAll(p))
	p.enqueue(r)
	p.process(t.Context(), takeAll(p))
	p.log.event(levelInfo, "summary", cnt.snapshot().fields())

	waitFor(t, "stream logs", func() bool { return strings.Count(h.logs.String(), `"msg":"stream_rejected"`) == 2 })
	logs := h.logs.String()
	if strings.Contains(logs, canary) {
		t.Fatalf("canary in logs:\n%s", logs)
	}
	for _, leak := range []string{tRequestID, tConsumer, tRoute, "user-1", "203.0.113.77", "curl/"} {
		if strings.Contains(logs, leak) {
			t.Fatalf("entry value %q in logs", leak)
		}
	}
	if !strings.Contains(logs, `"sqlstate":"23514"`) || !strings.Contains(logs, `"constraint":"request_logs_path_length"`) {
		t.Fatalf("batch_failed must carry sqlstate and constraint:\n%s", logs)
	}
	sc := bufio.NewScanner(strings.NewReader(logs))
	for sc.Scan() {
		var m map[string]any
		if err := json.Unmarshal(sc.Bytes(), &m); err != nil {
			t.Fatalf("non-JSON line %q", sc.Text())
		}
		for _, k := range []string{"ts", "level", "msg"} {
			if _, ok := m[k]; !ok {
				t.Fatalf("line without %s: %q", k, sc.Text())
			}
		}
	}
}

func TestLogLevels(t *testing.T) {
	out := &syncBuffer{}
	l := &logger{w: out, level: levelWarn, now: time.Now}
	l.event(levelInfo, "hidden", nil)
	l.event(levelError, "shown", map[string]any{"n": 1})
	if strings.Contains(out.String(), "hidden") || !strings.Contains(out.String(), `"msg":"shown"`) || !strings.Contains(out.String(), `"level":"error"`) {
		t.Fatalf("levels: %s", out.String())
	}
}
