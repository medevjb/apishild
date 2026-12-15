package main

import (
	"encoding/json"
	"errors"
	"io"
	"net/http"
	"sync"
)

// app holds per-process state. All state is in memory and bounded.
type app struct {
	mode     string
	instance string

	mu        sync.Mutex
	mutations map[string]int // POST /v1/mutations count per Idempotency-Key
	flaky     map[string]int // GET /v1/flaky call count per key
	hits      map[string]int // /v1/hits/{key} request count per key (any method)
	receipts  ring           // webhook receipts
	seq       uint64         // webhook receipt sequence (deterministic, no clocks)
}

func newHandler(c config) http.Handler {
	a := &app{
		mode:      c.mode,
		instance:  c.instance,
		mutations: map[string]int{},
		flaky:     map[string]int{},
		hits:      map[string]int{},
		receipts:  ring{max: maxReceipts},
	}
	mux := http.NewServeMux()
	mux.HandleFunc("GET /healthz", a.healthz)
	mux.HandleFunc("/", a.notFound)
	switch c.mode {
	case "rest":
		a.registerREST(mux)
	case "graphql":
		a.registerGraphQL(mux)
	case "webhook":
		a.registerWebhook(mux)
	}
	return a.middleware(mux)
}

func (a *app) middleware(next http.Handler) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		h := w.Header()
		h.Set("X-Upstream-Instance", a.instance)
		h.Set("X-Upstream-Mode", a.mode)
		h.Set("Cache-Control", "no-store")
		h.Set("X-Content-Type-Options", "nosniff")
		r.Body = http.MaxBytesReader(w, r.Body, maxBodyBytes)
		next.ServeHTTP(w, r)
	})
}

// writeJSON writes body with "instance" and "mode" added at the top level.
func (a *app) writeJSON(w http.ResponseWriter, status int, body map[string]any) {
	if body == nil {
		body = map[string]any{}
	}
	body["instance"] = a.instance
	body["mode"] = a.mode
	writeRaw(w, status, body)
}

func writeRaw(w http.ResponseWriter, status int, body any) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	enc := json.NewEncoder(w)
	enc.SetEscapeHTML(false)
	_ = enc.Encode(body)
}

func (a *app) errorJSON(w http.ResponseWriter, status int, code, message string) {
	a.writeJSON(w, status, map[string]any{"error": map[string]any{"code": code, "message": message}})
}

var errTooLarge = errors.New("body too large")

// readAllCapped reads the request body (already wrapped in MaxBytesReader).
func readAllCapped(r *http.Request) ([]byte, error) {
	b, err := io.ReadAll(r.Body)
	var mbe *http.MaxBytesError
	if errors.As(err, &mbe) {
		return nil, errTooLarge
	}
	return b, err
}

// readBody reads the request body. On failure it writes the error response
// and returns ok=false.
func (a *app) readBody(w http.ResponseWriter, r *http.Request) ([]byte, bool) {
	b, err := readAllCapped(r)
	if err == errTooLarge {
		a.errorJSON(w, http.StatusRequestEntityTooLarge, "body_too_large", "request body exceeds 1 MiB")
		return nil, false
	}
	if err != nil {
		a.errorJSON(w, http.StatusBadRequest, "body_unreadable", "could not read request body")
		return nil, false
	}
	return b, true
}

func (a *app) healthz(w http.ResponseWriter, _ *http.Request) {
	a.writeJSON(w, http.StatusOK, map[string]any{"status": "ok"})
}

func (a *app) notFound(w http.ResponseWriter, r *http.Request) {
	a.errorJSON(w, http.StatusNotFound, "not_found", "no such endpoint")
}

// ring is a fixed-capacity FIFO of webhook receipts. Callers hold app.mu.
type ring struct {
	max   int
	items []receipt
	next  int
}

func (r *ring) push(v receipt) {
	if len(r.items) < r.max {
		r.items = append(r.items, v)
		return
	}
	r.items[r.next] = v
	r.next = (r.next + 1) % r.max
}

// newestFirst returns a copy, most recent receipt first.
func (r *ring) newestFirst() []receipt {
	n := len(r.items)
	out := make([]receipt, 0, n)
	for i := 0; i < n; i++ {
		idx := (r.next - 1 - i + 2*n) % n
		if n < r.max {
			idx = n - 1 - i
		}
		out = append(out, r.items[idx])
	}
	return out
}
