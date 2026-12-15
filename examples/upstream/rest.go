package main

import (
	"encoding/json"
	"net/http"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"
)

const (
	maxDelay     = 10 * time.Second
	maxStateKeys = 10000 // bound for the mutation and flaky maps
	maxFailFirst = 100
)

type item struct {
	ID   string `json:"id"`
	Name string `json:"name"`
}

var items = []item{{ID: "1", Name: "alpha"}, {ID: "2", Name: "bravo"}, {ID: "3", Name: "charlie"}}

// echoHeaders is the allowlist of request headers whose values /v1/echo reports.
// Authorization and X-API-Key are reported only as present/absent, never their
// values. x-apishield-consumer-id and x-apishield-jwt-sub are the gateway-set
// identity headers (GATEWAY_CONTRACT §13.7.4, §13.4.6).
var echoHeaders = []string{"x-request-id", "x-forwarded-for", "x-forwarded-proto", "x-apishield-consumer-id", "x-apishield-jwt-sub"}

// reservedPrefixes: /v1/echo lists the NAMES (never values) of received headers
// with these prefixes, so gateway tests can prove client copies were stripped.
var reservedPrefixes = []string{"x-apishield-", "x-envoy-"}

var keyRE = regexp.MustCompile(`^[A-Za-z0-9._:-]{1,128}$`)

func (a *app) registerREST(mux *http.ServeMux) {
	mux.HandleFunc("GET /v1/items", a.listItems)
	mux.HandleFunc("GET /v1/items/{id}", a.getItem)
	mux.HandleFunc("POST /v1/items", a.createItem)
	mux.HandleFunc("/v1/echo", a.echo)
	mux.HandleFunc("/v1/echo/{rest...}", a.echo)
	mux.HandleFunc("GET /v1/status/{code}", a.status)
	mux.HandleFunc("GET /v1/delay/{ms}", a.delay)
	mux.HandleFunc("POST /v1/mutations", a.mutate)
	mux.HandleFunc("GET /v1/mutations/{key}", a.mutationCount)
	mux.HandleFunc("GET /v1/flaky", a.flakyCall)
	mux.HandleFunc("/v1/hits/{key}", a.hit)
	mux.HandleFunc("GET /v1/hitcount/{key}", a.hitCount)
}

func (a *app) listItems(w http.ResponseWriter, _ *http.Request) {
	a.writeJSON(w, http.StatusOK, map[string]any{"items": items})
}

func (a *app) getItem(w http.ResponseWriter, r *http.Request) {
	id := r.PathValue("id")
	for _, it := range items {
		if it.ID == id {
			a.writeJSON(w, http.StatusOK, map[string]any{"item": it})
			return
		}
	}
	a.errorJSON(w, http.StatusNotFound, "item_not_found", "no item with that id")
}

// createItem echoes the JSON payload. Stateless.
func (a *app) createItem(w http.ResponseWriter, r *http.Request) {
	body, ok := a.readBody(w, r)
	if !ok {
		return
	}
	if !json.Valid(body) {
		a.errorJSON(w, http.StatusBadRequest, "invalid_json", "body must be valid JSON")
		return
	}
	a.writeJSON(w, http.StatusCreated, map[string]any{"received": json.RawMessage(body), "bytes": len(body)})
}

func (a *app) echo(w http.ResponseWriter, r *http.Request) {
	body, ok := a.readBody(w, r)
	if !ok {
		return
	}
	headers := map[string]string{}
	for _, name := range echoHeaders {
		if v := r.Header.Values(name); len(v) > 0 {
			headers[name] = strings.Join(v, ", ")
		}
	}
	reserved := []string{}
	for name := range r.Header {
		lower := strings.ToLower(name)
		for _, p := range reservedPrefixes {
			if strings.HasPrefix(lower, p) {
				reserved = append(reserved, lower)
				break
			}
		}
	}
	sort.Strings(reserved)
	a.writeJSON(w, http.StatusOK, map[string]any{
		"method":                r.Method,
		"path":                  r.URL.EscapedPath(),
		"query":                 r.URL.RawQuery,
		"host":                  r.Host,
		"headers":               headers,
		"authorization_present": r.Header.Get("Authorization") != "",
		"api_key_present":       len(r.Header.Values("X-Api-Key")) > 0,
		"reserved_header_names": reserved,
		"body_bytes":            len(body),
	})
}

func (a *app) status(w http.ResponseWriter, r *http.Request) {
	code, err := strconv.Atoi(r.PathValue("code"))
	if err != nil || code < 200 || code > 599 {
		a.errorJSON(w, http.StatusBadRequest, "invalid_status", "status must be an integer 200..599")
		return
	}
	if code == http.StatusNoContent || code == http.StatusNotModified {
		w.WriteHeader(code) // no body allowed; instance/mode are in the headers
		return
	}
	a.writeJSON(w, code, map[string]any{"status": code})
}

func (a *app) delay(w http.ResponseWriter, r *http.Request) {
	ms, err := strconv.Atoi(r.PathValue("ms"))
	if err != nil || ms < 0 {
		a.errorJSON(w, http.StatusBadRequest, "invalid_delay", "delay must be a non-negative integer of milliseconds")
		return
	}
	d := time.Duration(ms) * time.Millisecond
	capped := false
	if ms > int(maxDelay/time.Millisecond) {
		d, capped = maxDelay, true
	}
	t := time.NewTimer(d)
	defer t.Stop()
	select {
	case <-t.C:
	case <-r.Context().Done():
		return // client went away or server is shutting down
	}
	a.writeJSON(w, http.StatusOK, map[string]any{
		"requested_ms": ms,
		"delayed_ms":   int(d / time.Millisecond),
		"capped":       capped,
	})
}

// bump increments m[key] under the lock, refusing new keys past maxStateKeys.
func (a *app) bump(m map[string]int, key string) (int, bool) {
	a.mu.Lock()
	defer a.mu.Unlock()
	if _, exists := m[key]; !exists && len(m) >= maxStateKeys {
		return 0, false
	}
	m[key]++
	return m[key], true
}

func (a *app) mutate(w http.ResponseWriter, r *http.Request) {
	key := r.Header.Get("Idempotency-Key")
	if !keyRE.MatchString(key) {
		a.errorJSON(w, http.StatusBadRequest, "invalid_idempotency_key", "Idempotency-Key header must match [A-Za-z0-9._:-]{1,128}")
		return
	}
	if _, ok := a.readBody(w, r); !ok {
		return
	}
	n, ok := a.bump(a.mutations, key)
	if !ok {
		a.errorJSON(w, http.StatusServiceUnavailable, "state_full", "too many distinct keys")
		return
	}
	if r.URL.Query().Get("fail") == "1" {
		// Counted, then failed: proves a POST is never retried (GW-UP-06).
		a.writeJSON(w, http.StatusServiceUnavailable, map[string]any{"key": key, "count": n, "failing": true})
		return
	}
	status := http.StatusOK
	if n == 1 {
		status = http.StatusCreated
	}
	a.writeJSON(w, status, map[string]any{"key": key, "count": n, "first": n == 1})
}

func (a *app) mutationCount(w http.ResponseWriter, r *http.Request) {
	key := r.PathValue("key")
	if !keyRE.MatchString(key) {
		a.errorJSON(w, http.StatusBadRequest, "invalid_idempotency_key", "key must match [A-Za-z0-9._:-]{1,128}")
		return
	}
	a.mu.Lock()
	n := a.mutations[key]
	a.mu.Unlock()
	a.writeJSON(w, http.StatusOK, map[string]any{"key": key, "count": n})
}

// flakyCall returns 503 for the first fail_first calls per key, then 200.
func (a *app) flakyCall(w http.ResponseWriter, r *http.Request) {
	q := r.URL.Query()
	key := q.Get("key")
	failFirst, err := strconv.Atoi(q.Get("fail_first"))
	if !keyRE.MatchString(key) || err != nil || failFirst < 0 || failFirst > maxFailFirst {
		a.errorJSON(w, http.StatusBadRequest, "invalid_flaky_params", "need key=[A-Za-z0-9._:-]{1,128} and fail_first=0..100")
		return
	}
	n, ok := a.bump(a.flaky, key)
	if !ok {
		a.errorJSON(w, http.StatusServiceUnavailable, "state_full", "too many distinct keys")
		return
	}
	if n <= failFirst {
		a.writeJSON(w, http.StatusServiceUnavailable, map[string]any{"key": key, "call": n, "failing": true})
		return
	}
	a.writeJSON(w, http.StatusOK, map[string]any{"key": key, "call": n, "failing": false})
}

// hit counts every request (any method) per key, so gateway tests can prove
// whether a request reached the upstream at all (GW-CORS-04, GW-EXT-01).
func (a *app) hit(w http.ResponseWriter, r *http.Request) {
	key := r.PathValue("key")
	if !keyRE.MatchString(key) {
		a.errorJSON(w, http.StatusBadRequest, "invalid_key", "key must match [A-Za-z0-9._:-]{1,128}")
		return
	}
	if _, ok := a.readBody(w, r); !ok {
		return
	}
	n, ok := a.bump(a.hits, key)
	if !ok {
		a.errorJSON(w, http.StatusServiceUnavailable, "state_full", "too many distinct keys")
		return
	}
	a.writeJSON(w, http.StatusOK, map[string]any{"key": key, "count": n, "method": r.Method})
}

func (a *app) hitCount(w http.ResponseWriter, r *http.Request) {
	key := r.PathValue("key")
	if !keyRE.MatchString(key) {
		a.errorJSON(w, http.StatusBadRequest, "invalid_key", "key must match [A-Za-z0-9._:-]{1,128}")
		return
	}
	a.mu.Lock()
	n := a.hits[key]
	a.mu.Unlock()
	a.writeJSON(w, http.StatusOK, map[string]any{"key": key, "count": n})
}
