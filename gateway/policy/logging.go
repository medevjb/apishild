package main

import (
	"encoding/json"
	"io"
	"regexp"
	"sync"
	"time"
)

// JSON line logger (GATEWAY_CONTRACT §13.6.4, PS-05, LEAK-02).
//
// Never logged: the raw key, any header value, the digest, the pepper, JWT
// claims or payload, client IP addresses, the Redis record body, the Redis
// password, webhook signature headers, the request body, webhook secrets,
// MACs and the replay key (§16.7). Only fields whose values were validated against a fixed grammar
// (UUIDs, enums, the 8-char key prefix) are written.

type logger struct {
	mu    sync.Mutex
	w     io.Writer
	level logLevel
	now   func() time.Time
}

var levelNames = map[logLevel]string{levelDebug: "debug", levelInfo: "info", levelWarn: "warn", levelError: "error"}

// decisionLine has exactly the contract fields. Optional ones are omitted
// when empty.
type decisionLine struct {
	TS           string `json:"ts"`
	Level        string `json:"level"`
	Msg          string `json:"msg"`
	RequestID    string `json:"request_id"`
	Env          string `json:"env"`
	Route        string `json:"route"`
	Decision     string `json:"decision"`
	Status       int    `json:"status"`
	Reason       string `json:"reason"`
	Auth         string `json:"auth"`
	KeyPrefix    string `json:"key_prefix,omitempty"`
	ConsumerID   string `json:"consumer_id,omitempty"`
	IdentityKind string `json:"identity_kind,omitempty"`
	WhProvider   string `json:"wh_provider,omitempty"`
	DurationUS   int64  `json:"duration_us"`
}

// checkRequestLine is a debug-only diagnostic (GW-KEY-09): the NAMES of the
// headers Envoy put into the CheckRequest (never values) and whether a source
// address was present. Emitted only at level debug.
type checkRequestLine struct {
	TS            string   `json:"ts"`
	Level         string   `json:"level"`
	Msg           string   `json:"msg"`
	RequestID     string   `json:"request_id"`
	HeaderNames   []string `json:"header_names"`
	SourcePresent bool     `json:"source_present"`
	MetadataNS    []string `json:"metadata_namespaces"`
}

type messageLine struct {
	TS    string `json:"ts"`
	Level string `json:"level"`
	Msg   string `json:"msg"`
	Error string `json:"error,omitempty"`
}

// requestIDRE: Envoy generates a UUID. Anything else is dropped from logs.
var requestIDRE = regexp.MustCompile(`^[0-9A-Za-z-]{1,64}$`)

func safeRequestID(s string) string {
	if requestIDRE.MatchString(s) {
		return s
	}
	return ""
}

func (l *logger) enabled(lv logLevel) bool { return lv >= l.level }

func (l *logger) ts() string { return l.now().UTC().Format(time.RFC3339) }

func (l *logger) write(v any) {
	b, err := json.Marshal(v)
	if err != nil {
		return
	}
	b = append(b, '\n')
	l.mu.Lock()
	_, _ = l.w.Write(b)
	l.mu.Unlock()
}

func (l *logger) msg(lv logLevel, msg string, err error) {
	if !l.enabled(lv) {
		return
	}
	line := messageLine{TS: l.ts(), Level: levelNames[lv], Msg: msg}
	if err != nil {
		line.Error = err.Error()
	}
	l.write(line)
}
