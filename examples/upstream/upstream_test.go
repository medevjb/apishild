package main

import (
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"net/url"
	"strings"
	"testing"
	"time"
)

func newTestServer(t *testing.T, mode string) *httptest.Server {
	t.Helper()
	srv := httptest.NewServer(newHandler(config{mode: mode, instance: mode + "-t", addr: ":0"}))
	t.Cleanup(srv.Close)
	return srv
}

type resp struct {
	status int
	header http.Header
	body   map[string]any
	raw    []byte
}

func do(t *testing.T, method, u string, body io.Reader, headers map[string]string) resp {
	t.Helper()
	req, err := http.NewRequest(method, u, body)
	if err != nil {
		t.Fatal(err)
	}
	for k, v := range headers {
		if strings.EqualFold(k, "Host") {
			req.Host = v
			continue
		}
		req.Header.Set(k, v)
	}
	res, err := http.DefaultClient.Do(req)
	if err != nil {
		t.Fatal(err)
	}
	defer res.Body.Close()
	raw, _ := io.ReadAll(res.Body)
	r := resp{status: res.StatusCode, header: res.Header, raw: raw}
	if len(raw) > 0 {
		if err := json.Unmarshal(raw, &r.body); err != nil {
			t.Fatalf("%s %s: non-JSON body %q", method, u, raw)
		}
	}
	return r
}

func assertIdentity(t *testing.T, r resp, mode string) {
	t.Helper()
	if r.header.Get("X-Upstream-Instance") != mode+"-t" || r.header.Get("X-Upstream-Mode") != mode {
		t.Fatalf("identity headers: %v", r.header)
	}
	if r.body == nil {
		return
	}
	src := r.body
	if ext, ok := r.body["extensions"].(map[string]any); ok && mode == "graphql" {
		src = ext // GraphQL responses carry identity in "extensions"
	}
	if src["instance"] != mode+"-t" || src["mode"] != mode {
		t.Fatalf("identity in body: %s", r.raw)
	}
}

func TestLoadConfig(t *testing.T) {
	env := func(m map[string]string) func(string) string { return func(k string) string { return m[k] } }
	c, err := loadConfig(env(map[string]string{"UPSTREAM_MODE": "rest"}))
	if err != nil || c.instance != "rest" || c.addr != ":8080" {
		t.Fatalf("%+v %v", c, err)
	}
	for _, m := range []map[string]string{
		{},
		{"UPSTREAM_MODE": "grpc"},
		{"UPSTREAM_MODE": "rest", "UPSTREAM_INSTANCE": "bad label"},
		{"UPSTREAM_MODE": "rest", "UPSTREAM_ADDR": "8080"},
	} {
		if _, err := loadConfig(env(m)); err == nil {
			t.Errorf("%v: expected error", m)
		}
	}
}

func TestHealthzAndNotFoundAllModes(t *testing.T) {
	for _, mode := range []string{"rest", "graphql", "webhook"} {
		srv := newTestServer(t, mode)
		r := do(t, "GET", srv.URL+"/healthz", nil, nil)
		if r.status != 200 || r.body["status"] != "ok" {
			t.Fatalf("%s healthz: %d %s", mode, r.status, r.raw)
		}
		assertIdentity(t, r, mode)
		r = do(t, "GET", srv.URL+"/nope", nil, nil)
		if r.status != 404 {
			t.Fatalf("%s 404: %d", mode, r.status)
		}
		if r.header.Get("X-Upstream-Instance") != mode+"-t" {
			t.Fatalf("%s 404 identity header missing", mode)
		}
	}
}

func TestRESTItems(t *testing.T) {
	srv := newTestServer(t, "rest")
	r := do(t, "GET", srv.URL+"/v1/items", nil, nil)
	if r.status != 200 || len(r.body["items"].([]any)) != 3 {
		t.Fatalf("%d %s", r.status, r.raw)
	}
	assertIdentity(t, r, "rest")
	r = do(t, "GET", srv.URL+"/v1/items/2", nil, nil)
	if r.status != 200 || r.body["item"].(map[string]any)["name"] != "bravo" {
		t.Fatalf("%d %s", r.status, r.raw)
	}
	if r = do(t, "GET", srv.URL+"/v1/items/99", nil, nil); r.status != 404 {
		t.Fatalf("missing item: %d", r.status)
	}
	r = do(t, "POST", srv.URL+"/v1/items", strings.NewReader(`{"name":"delta"}`), map[string]string{"Content-Type": "application/json"})
	if r.status != 201 || r.body["received"].(map[string]any)["name"] != "delta" || r.body["bytes"].(float64) != 16 {
		t.Fatalf("%d %s", r.status, r.raw)
	}
	if r = do(t, "POST", srv.URL+"/v1/items", strings.NewReader(`{bad`), nil); r.status != 400 {
		t.Fatalf("invalid json: %d", r.status)
	}
}

func TestBodyCap(t *testing.T) {
	srv := newTestServer(t, "rest")
	big := bytes.Repeat([]byte("a"), maxBodyBytes+1)
	r := do(t, "POST", srv.URL+"/v1/items", bytes.NewReader(big), nil)
	if r.status != 413 {
		t.Fatalf("got %d", r.status)
	}
	ok := append([]byte(`"`), append(bytes.Repeat([]byte("a"), maxBodyBytes-2), '"')...)
	if r = do(t, "POST", srv.URL+"/v1/items", bytes.NewReader(ok), nil); r.status != 201 {
		t.Fatalf("exactly 1 MiB: got %d", r.status)
	}
}

func TestRESTEcho(t *testing.T) {
	srv := newTestServer(t, "rest")
	r := do(t, "PUT", srv.URL+"/v1/echo/a%2Fb/c?x=1&y=2", strings.NewReader("hello"), map[string]string{
		"Host":                    "dev.payments.acme.localhost",
		"Authorization":           "Bearer secret-token",
		"X-Request-Id":            "rid-1",
		"X-Forwarded-For":         "203.0.113.9",
		"X-Apishield-Consumer-Id": "c-1",
		"X-Apishield-Tenant":      "forged",
		"X-Envoy-Retry-On":        "5xx",
		"Cookie":                  "session=abc",
		"X-Apishield-Jwt-Sub":     "user-1",
		"X-Api-Key":               "ask_secret_value",
	})
	if r.status != 200 {
		t.Fatalf("%d %s", r.status, r.raw)
	}
	assertIdentity(t, r, "rest")
	if r.body["method"] != "PUT" || r.body["path"] != "/v1/echo/a%2Fb/c" || r.body["query"] != "x=1&y=2" ||
		r.body["host"] != "dev.payments.acme.localhost" || r.body["body_bytes"].(float64) != 5 {
		t.Fatalf("echo fields: %s", r.raw)
	}
	if r.body["authorization_present"] != true {
		t.Fatal("authorization_present should be true")
	}
	if strings.Contains(string(r.raw), "secret-token") || strings.Contains(string(r.raw), "session=abc") ||
		strings.Contains(string(r.raw), "forged") || strings.Contains(string(r.raw), "5xx") {
		t.Fatalf("echo leaked a non-allowlisted header value: %s", r.raw)
	}
	h := r.body["headers"].(map[string]any)
	if h["x-request-id"] != "rid-1" || h["x-forwarded-for"] != "203.0.113.9" || h["x-apishield-consumer-id"] != "c-1" ||
		h["x-apishield-jwt-sub"] != "user-1" {
		t.Fatalf("allowlisted headers: %v", h)
	}
	if _, ok := h["cookie"]; ok {
		t.Fatal("cookie must not be echoed")
	}
	names := fmt.Sprint(r.body["reserved_header_names"])
	if r.body["api_key_present"] != true || strings.Contains(string(r.raw), "ask_secret_value") {
		t.Fatalf("x-api-key must be reported as present only: %s", r.raw)
	}
	if names != "[x-apishield-consumer-id x-apishield-jwt-sub x-apishield-tenant x-envoy-retry-on]" {
		t.Fatalf("reserved names: %s", names)
	}

	r = do(t, "GET", srv.URL+"/v1/echo", nil, nil)
	if r.body["authorization_present"] != false || r.body["api_key_present"] != false || fmt.Sprint(r.body["reserved_header_names"]) != "[]" {
		t.Fatalf("plain echo: %s", r.raw)
	}
}

func TestRESTStatus(t *testing.T) {
	srv := newTestServer(t, "rest")
	for _, c := range []int{200, 418, 503} {
		r := do(t, "GET", fmt.Sprintf("%s/v1/status/%d", srv.URL, c), nil, nil)
		if r.status != c || int(r.body["status"].(float64)) != c {
			t.Fatalf("status %d: %d %s", c, r.status, r.raw)
		}
	}
	if r := do(t, "GET", srv.URL+"/v1/status/204", nil, nil); r.status != 204 || len(r.raw) != 0 || r.header.Get("X-Upstream-Mode") != "rest" {
		t.Fatalf("204: %d %q", r.status, r.raw)
	}
	for _, bad := range []string{"99", "600", "abc", "100"} {
		if r := do(t, "GET", srv.URL+"/v1/status/"+bad, nil, nil); r.status != 400 {
			t.Fatalf("%s: %d", bad, r.status)
		}
	}
}

func TestRESTDelay(t *testing.T) {
	srv := newTestServer(t, "rest")
	start := time.Now()
	r := do(t, "GET", srv.URL+"/v1/delay/50", nil, nil)
	if r.status != 200 || time.Since(start) < 50*time.Millisecond || r.body["capped"] != false {
		t.Fatalf("%d %s", r.status, r.raw)
	}
	if r = do(t, "GET", srv.URL+"/v1/delay/-1", nil, nil); r.status != 400 {
		t.Fatalf("negative: %d", r.status)
	}
	// Capping: a huge value is clamped; cancel the request quickly to avoid waiting 10 s.
	ctx, cancel := context.WithTimeout(context.Background(), 100*time.Millisecond)
	defer cancel()
	req, _ := http.NewRequestWithContext(ctx, "GET", srv.URL+"/v1/delay/999999999", nil)
	if _, err := http.DefaultClient.Do(req); err == nil {
		t.Fatal("expected client timeout while delaying")
	}
}

func TestRESTMutationsAndFlaky(t *testing.T) {
	srv := newTestServer(t, "rest")
	h := map[string]string{"Idempotency-Key": "k-1"}
	if r := do(t, "POST", srv.URL+"/v1/mutations", nil, h); r.status != 201 || r.body["first"] != true {
		t.Fatalf("%d %s", r.status, r.raw)
	}
	if r := do(t, "POST", srv.URL+"/v1/mutations", nil, h); r.status != 200 || r.body["count"].(float64) != 2 {
		t.Fatalf("%d %s", r.status, r.raw)
	}
	if r := do(t, "GET", srv.URL+"/v1/mutations/k-1", nil, nil); r.body["count"].(float64) != 2 {
		t.Fatalf("%s", r.raw)
	}
	if r := do(t, "POST", srv.URL+"/v1/mutations", nil, nil); r.status != 400 {
		t.Fatalf("missing key: %d", r.status)
	}
	if r := do(t, "POST", srv.URL+"/v1/mutations?fail=1", nil, h); r.status != 503 || r.body["count"].(float64) != 3 {
		t.Fatalf("fail=1 must count then answer 503: %d %s", r.status, r.raw)
	}
	u := srv.URL + "/v1/flaky?key=f&fail_first=2"
	for i, want := range []int{503, 503, 200, 200} {
		if r := do(t, "GET", u, nil, nil); r.status != want {
			t.Fatalf("call %d: %d", i+1, r.status)
		}
	}
	if r := do(t, "GET", srv.URL+"/v1/flaky?key=f&fail_first=1000", nil, nil); r.status != 400 {
		t.Fatalf("bad fail_first: %d", r.status)
	}
}

func TestGraphQL(t *testing.T) {
	srv := newTestServer(t, "graphql")
	post := func(body string, ct string) resp {
		return do(t, "POST", srv.URL+"/graphql", strings.NewReader(body), map[string]string{"Content-Type": ct})
	}
	r := post(`{"query":"{__typename}"}`, "application/json; charset=utf-8")
	if r.status != 200 || r.body["data"].(map[string]any)["__typename"] != "Query" {
		t.Fatalf("%d %s", r.status, r.raw)
	}
	assertIdentity(t, r, "graphql")
	if _, ok := r.body["instance"]; ok {
		t.Fatal("graphql must not put instance at the top level")
	}

	r = post(`{"query":"query Items {\n  items {\n    id\n    name\n  }\n}","operationName":"Items"}`, "application/json")
	if r.status != 200 || len(r.body["data"].(map[string]any)["items"].([]any)) != 3 {
		t.Fatalf("%d %s", r.status, r.raw)
	}
	r = post(`{"query":"query Item($id: ID!) { item(id: $id) { id, name } }","variables":{"id":"3"}}`, "application/json")
	if r.status != 200 || r.body["data"].(map[string]any)["item"].(map[string]any)["name"] != "charlie" {
		t.Fatalf("%d %s", r.status, r.raw)
	}

	for _, c := range []struct {
		body, ct string
		want     int
	}{
		{`{"query":"{ users { password } }"}`, "application/json", 400},
		{`{"query":"query Items { items { id name } }","operationName":"Other"}`, "application/json", 400},
		{`{"query":"query Item($id: ID!) { item(id: $id) { id name } }","variables":{"id":1}}`, "application/json", 400},
		{`not json`, "application/json", 400},
		{`{"query":""}`, "application/json", 400},
		{`{"query":"{ __typename }"}`, "text/plain", 415},
	} {
		r := post(c.body, c.ct)
		if r.status != c.want {
			t.Fatalf("%s: %d %s", c.body, r.status, r.raw)
		}
		if errs, ok := r.body["errors"].([]any); !ok || len(errs) == 0 {
			t.Fatalf("%s: no errors array: %s", c.body, r.raw)
		}
		assertIdentity(t, r, "graphql")
	}

	r = do(t, "GET", srv.URL+"/graphql?query="+url.QueryEscape("{ __typename }"), nil, nil)
	if r.status != 200 {
		t.Fatalf("GET: %d %s", r.status, r.raw)
	}
	if r = do(t, "DELETE", srv.URL+"/graphql", nil, nil); r.status != 405 {
		t.Fatalf("DELETE: %d", r.status)
	}
}

func TestNormalizeQuery(t *testing.T) {
	cases := map[string]string{
		"{ __typename }":                                      "{__typename}",
		" query  Items {\n items { id name } }":               "query Items{items{id name}}",
		"query Item($id: ID!) { item(id: $id) { id, name } }": "query Item($id:ID!){item(id:$id){id name}}",
	}
	for in, want := range cases {
		if got := normalizeQuery(in); got != want {
			t.Errorf("normalizeQuery(%q) = %q, want %q", in, got, want)
		}
	}
}

func TestWebhook(t *testing.T) {
	srv := newTestServer(t, "webhook")
	payload := []byte("{\"event\":\"push\"}\r\n  raw bytes \x00\xff")
	sum := sha256.Sum256(payload)
	r := do(t, "POST", srv.URL+"/webhooks/github", bytes.NewReader(payload), map[string]string{
		"Content-Type": "application/json", "X-Hub-Signature-256": "sha256=deadbeef",
	})
	if r.status != 202 || r.body["sha256"] != hex.EncodeToString(sum[:]) || int(r.body["bytes"].(float64)) != len(payload) ||
		r.body["source"] != "github" || r.body["signature_header_present"] != true {
		t.Fatalf("%d %s", r.status, r.raw)
	}
	assertIdentity(t, r, "webhook")
	if strings.Contains(string(r.raw), "deadbeef") {
		t.Fatal("signature value leaked")
	}
	for _, bad := range []string{"_receipts", "UPPER", "-x"} {
		if r := do(t, "POST", srv.URL+"/webhooks/"+bad, strings.NewReader("x"), nil); r.status != 400 {
			t.Fatalf("source %q: %d", bad, r.status)
		}
	}
	for i := 0; i < maxReceipts+5; i++ {
		do(t, "POST", srv.URL+"/webhooks/stripe", strings.NewReader(fmt.Sprint(i)), nil)
	}
	r = do(t, "GET", srv.URL+"/webhooks/_receipts", nil, nil)
	list := r.body["receipts"].([]any)
	if r.status != 200 || len(list) != maxReceipts {
		t.Fatalf("receipts: %d len %d", r.status, len(list))
	}
	first := list[0].(map[string]any)
	last := list[len(list)-1].(map[string]any)
	// 1 github + 105 stripe = seq 106 newest; oldest kept = 7.
	if first["seq"].(float64) != 106 || last["seq"].(float64) != 7 {
		t.Fatalf("ring order: first %v last %v", first["seq"], last["seq"])
	}
	if r := do(t, "GET", srv.URL+"/webhooks/github", nil, nil); r.status != 404 {
		t.Fatalf("GET source: %d", r.status)
	}
}

func TestRingPartial(t *testing.T) {
	r := ring{max: 3}
	r.push(receipt{Seq: 1})
	r.push(receipt{Seq: 2})
	got := r.newestFirst()
	if len(got) != 2 || got[0].Seq != 2 || got[1].Seq != 1 {
		t.Fatalf("%v", got)
	}
}

// TestGracefulShutdown: an in-flight request completes after Shutdown starts.
func TestGracefulShutdown(t *testing.T) {
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	srv := newServer(config{mode: "rest", instance: "rest-t", addr: ln.Addr().String()})
	go func() { _ = srv.Serve(ln) }()

	done := make(chan int, 1)
	go func() {
		res, err := http.Get("http://" + ln.Addr().String() + "/v1/delay/300")
		if err != nil {
			done <- -1
			return
		}
		res.Body.Close()
		done <- res.StatusCode
	}()
	time.Sleep(100 * time.Millisecond)
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	if err := srv.Shutdown(ctx); err != nil {
		t.Fatal(err)
	}
	if code := <-done; code != 200 {
		t.Fatalf("in-flight request got %d", code)
	}
}

func TestRESTHits(t *testing.T) {
	srv := newTestServer(t, "rest")
	for i, m := range []string{"GET", "OPTIONS", "POST", "DELETE"} {
		r := do(t, m, srv.URL+"/v1/hits/h-1", nil, nil)
		if r.status != 200 || int(r.body["count"].(float64)) != i+1 || r.body["method"] != m {
			t.Fatalf("%s: %d %s", m, r.status, r.raw)
		}
	}
	if r := do(t, "GET", srv.URL+"/v1/hitcount/h-1", nil, nil); r.status != 200 || r.body["count"].(float64) != 4 {
		t.Fatalf("hitcount: %d %s", r.status, r.raw)
	}
	if r := do(t, "GET", srv.URL+"/v1/hitcount/never", nil, nil); r.body["count"].(float64) != 0 {
		t.Fatalf("unknown key: %s", r.raw)
	}
	if r := do(t, "GET", srv.URL+"/v1/hits/bad%20key", nil, nil); r.status != 400 {
		t.Fatalf("bad key: %d", r.status)
	}
}
