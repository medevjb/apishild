package main

import (
	"encoding/json"
	"io"
	"sync"
	"time"
)

// JSON line logger (GATEWAY_CONTRACT §14.10.3, LEAK-01, TEL-02).
//
// Never logged: any field of an access-log entry (paths, user agents,
// identities, request ids, addresses), metadata, the database password, DSNs,
// and Postgres error messages or details (which can contain row values). Only
// fixed event names, counters, grammar-checked node ids, fixed reason codes,
// SQLSTATE codes and constraint names are written.

type logger struct {
	mu    sync.Mutex
	w     io.Writer
	level logLevel
	now   func() time.Time
}

var levelNames = map[logLevel]string{levelDebug: "debug", levelInfo: "info", levelWarn: "warn", levelError: "error"}

func (l *logger) enabled(lv logLevel) bool { return lv >= l.level }

// event writes {"ts","level","msg", fields...}. Callers pass only values that
// are safe by construction (see the package comment above).
func (l *logger) event(lv logLevel, msg string, fields map[string]any) {
	if !l.enabled(lv) {
		return
	}
	line := make(map[string]any, len(fields)+3)
	for k, v := range fields {
		line[k] = v
	}
	line["ts"] = l.now().UTC().Format(time.RFC3339)
	line["level"] = levelNames[lv]
	line["msg"] = msg
	b, err := json.Marshal(line)
	if err != nil {
		return
	}
	b = append(b, '\n')
	l.mu.Lock()
	_, _ = l.w.Write(b)
	l.mu.Unlock()
}
