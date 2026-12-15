package main

import (
	"bytes"
	"context"
	"encoding/hex"
	"strings"
	"testing"
	"time"

	authv3 "github.com/envoyproxy/go-control-plane/envoy/service/auth/v3"
)

// PS-01: one test per GATEWAY_CONTRACT §13.9 decision-table row, against a
// fault-injecting store. Each asserts the HTTP status Envoy will send and the
// logged reason (the row identifier).

func assertRow(t *testing.T, s Store, ce map[string]string, opts []reqOpt, status int, reason string) {
	t.Helper()
	resp, d, _ := run(t, s, checkReq(ce, opts...))
	if got := httpStatus(t, resp); got != status {
		t.Fatalf("status %d, want %d (reason %q)", got, status, d.Reason)
	}
	if d.Reason != reason || d.Status != status {
		t.Fatalf("logged reason/status %q/%d, want %q/%d", d.Reason, d.Status, reason, status)
	}
	if status != 200 && d.Decision != "deny" {
		t.Fatalf("decision %q for status %d", d.Decision, status)
	}
	assertConsumerMetadata(t, resp, status == 200 && ce["auth"] == "api_key")
}

// assertConsumerMetadata (§14.13): an allowed api_key check carries exactly
// {"consumer_id": <the validated consumer>}; every other response carries no
// dynamic metadata at all.
func assertConsumerMetadata(t *testing.T, resp *authv3.CheckResponse, want bool) {
	t.Helper()
	md := resp.GetDynamicMetadata()
	if !want {
		if md != nil {
			t.Fatalf("unexpected dynamic metadata %v", md)
		}
		return
	}
	if len(md.GetFields()) != 1 || md.GetFields()["consumer_id"].GetStringValue() != tConsumer {
		t.Fatalf("dynamic metadata %v, want {consumer_id: %s}", md, tConsumer)
	}
	if resp.GetOkResponse().GetDynamicMetadata() != nil {
		t.Fatal("deprecated OkHttpResponse.dynamic_metadata must not be used")
	}
}

// PS-01 §14.13 row: consumer_id metadata on an api_key allow (with and
// without rate limiting), never on other auth modes or on any deny.
func TestPS01ConsumerMetadata(t *testing.T) {
	assertRow(t, storeWithValidRecord(t), ctxAPIKey(), key(), 200, "ok")
	assertRow(t, storeWithValidRecord(t), withRL(ctxAPIKey(), "5", "60", "consumer"), key(), 200, "ok")
	ip := withRL(map[string]string{"env": tEnv, "route": tRoute, "auth": "none"}, "5", "60", "ip")
	assertRow(t, newFakeStore(), ip, []reqOpt{withSource("10.1.2.3")}, 200, "ok")
	jwt := []reqOpt{withJWT(t, map[string]any{"iss": "https://idp.example.com/", "sub": "u1"})}
	assertRow(t, newFakeStore(), ctxJWTConsumer(), jwt, 200, "ok")
	// Denies: 401 (no key), 429, 503 (store down, invalid context).
	assertRow(t, newFakeStore(), ctxAPIKey(), nil, 401, "key_missing")
	s := storeWithValidRecord(t)
	s.pttl = 1_000
	ce := withRL(ctxAPIKey(), "1", "60", "consumer")
	assertRow(t, s, ce, key(), 200, "ok")
	resp, _, _ := run(t, s, checkReq(ce, key()...))
	if httpStatus(t, resp) != 429 {
		t.Fatalf("want 429, got %d", httpStatus(t, resp))
	}
	assertConsumerMetadata(t, resp, false)
	down := storeWithValidRecord(t)
	down.getErr = errInjected
	assertRow(t, down, ctxAPIKey(), key(), 503, "redis_unavailable")
	assertRow(t, newFakeStore(), map[string]string{}, nil, 503, "context_invalid")
}

func storeWithValidRecord(t *testing.T) *fakeStore {
	s := newFakeStore()
	s.records[recordKey(tEnv, tPrefix)] = record(t, nil)
	return s
}

func key() []reqOpt { return []reqOpt{withHeaders(map[string]string{"x-api-key": tKey})} }

// Row 1 (and PS-06): invalid context_extensions → 503 context_invalid.
func TestRow01ContextInvalid(t *testing.T) {
	cases := map[string]map[string]string{
		"empty":                   {},
		"missing env":             {"route": tRoute, "auth": "api_key"},
		"missing route":           {"env": tEnv, "auth": "api_key"},
		"missing auth":            {"env": tEnv, "route": tRoute},
		"unknown key":             {"env": tEnv, "route": tRoute, "auth": "api_key", "tenant": "x"},
		"bad env uuid":            {"env": strings.ToUpper(tEnv), "route": tRoute, "auth": "api_key"},
		"bad route uuid":          {"env": tEnv, "route": "c010", "auth": "api_key"},
		"bad auth":                {"env": tEnv, "route": tRoute, "auth": "basic"},
		"auth none without rl":    {"env": tEnv, "route": tRoute, "auth": "none"},
		"partial rl":              {"env": tEnv, "route": tRoute, "auth": "api_key", "rl_limit": "10"},
		"three of four rl":        {"env": tEnv, "route": tRoute, "auth": "api_key", "rl_policy": tPolicy, "rl_limit": "10", "rl_window_s": "60"},
		"consumer with auth none": withRL(map[string]string{"env": tEnv, "route": tRoute, "auth": "none"}, "10", "60", "consumer"),
		"bad key_by":              withRL(ctxAPIKey(), "10", "60", "header"),
		"limit leading zero":      withRL(ctxAPIKey(), "010", "60", "consumer"),
		"limit zero":              withRL(ctxAPIKey(), "0", "60", "consumer"),
		"limit too big":           withRL(ctxAPIKey(), "100001", "60", "consumer"),
		"window too big":          withRL(ctxAPIKey(), "10", "86401", "consumer"),
		"window negative":         withRL(ctxAPIKey(), "10", "-1", "consumer"),
		"bad policy uuid": func() map[string]string {
			c := withRL(ctxAPIKey(), "10", "60", "consumer")
			c["rl_policy"] = "x"
			return c
		}(),
	}
	for name, ce := range cases {
		t.Run(name, func(t *testing.T) {
			s := storeWithValidRecord(t)
			assertRow(t, s, ce, key(), 503, "context_invalid")
			if s.gets != 0 || s.hits != 0 {
				t.Fatal("redis touched for an invalid context")
			}
		})
	}
	// Boundaries that are valid.
	for _, ce := range []map[string]string{
		withRL(ctxAPIKey(), "100000", "86400", "consumer"),
		withRL(map[string]string{"env": tEnv, "route": tRoute, "auth": "none"}, "1", "1", "ip"),
	} {
		resp, d, _ := run(t, storeWithValidRecord(t), checkReq(ce, append(key(), withSource("10.1.2.3"))...))
		if httpStatus(t, resp) != 200 {
			t.Fatalf("valid boundary context denied: %+v", d)
		}
	}
}

// Row 2: x-api-key absent or empty → 401 key_missing.
func TestRow02KeyMissing(t *testing.T) {
	assertRow(t, storeWithValidRecord(t), ctxAPIKey(), nil, 401, "key_missing")
	assertRow(t, storeWithValidRecord(t), ctxAPIKey(), []reqOpt{withHeaders(map[string]string{"x-api-key": ""})}, 401, "key_missing")
}

// Row 3: grammar violations → 401 key_malformed (never touches Redis).
func TestRow03KeyMalformed(t *testing.T) {
	for name, k := range map[string]string{
		"comma-joined duplicate": tKey + ", " + tKey,
		"leading space":          " " + tKey,
		"trailing newline":       tKey + "\n",
		"short secret":           tKey[:64],
		"long secret":            tKey + "a",
		"upper env tag":          "ask_0000A003_" + tPrefix + "_" + tSecret,
		"bad scheme":             "key_0000a003_" + tPrefix + "_" + tSecret,
		"symbol in prefix":       "ask_0000a003_Pfx1234-_" + tSecret,
		"bearer":                 "Bearer " + tKey,
	} {
		t.Run(name, func(t *testing.T) {
			s := storeWithValidRecord(t)
			assertRow(t, s, ctxAPIKey(), []reqOpt{withHeaders(map[string]string{"x-api-key": k})}, 401, "key_malformed")
			if s.gets != 0 {
				t.Fatal("redis touched for a malformed key")
			}
		})
	}
}

// Row 4: env_tag ≠ last 8 hex of the context env → 401 key_wrong_environment.
func TestRow04WrongEnvironment(t *testing.T) {
	s := storeWithValidRecord(t)
	ce := ctxAPIKey()
	ce["env"] = tEnvB
	assertRow(t, s, ce, key(), 401, "key_wrong_environment")
	if s.gets != 0 {
		t.Fatal("redis touched before the env_tag check")
	}
}

// Row 5: Redis GET error or timeout → 503 redis_unavailable.
func TestRow05RedisUnavailable(t *testing.T) {
	s := storeWithValidRecord(t)
	s.getErr = errInjected
	assertRow(t, s, ctxAPIKey(), key(), 503, "redis_unavailable")

	s = storeWithValidRecord(t)
	s.block = true
	start := time.Now()
	assertRow(t, s, ctxAPIKey(), key(), 503, "redis_unavailable")
	if el := time.Since(start); el > time.Second {
		t.Fatalf("redis timeout not honoured: %s", el)
	}
}

// The Redis call honours the gRPC deadline when it is shorter than the
// configured timeout.
func TestRow05HonoursGRPCDeadline(t *testing.T) {
	s := storeWithValidRecord(t)
	s.block = true
	a := newTestAuthorizer(s, new(bytes.Buffer))
	a.redisTimeout = 10 * time.Second
	ctx, cancel := context.WithTimeout(context.Background(), 30*time.Millisecond)
	defer cancel()
	start := time.Now()
	resp, err := a.Check(ctx, checkReq(ctxAPIKey(), key()...))
	if err != nil || httpStatus(t, resp) != 503 {
		t.Fatalf("want 503, got %v %v", resp, err)
	}
	if el := time.Since(start); el > 2*time.Second {
		t.Fatalf("gRPC deadline not honoured: %s", el)
	}
}

// Row 6: record absent → 401 key_unknown.
func TestRow06KeyUnknown(t *testing.T) {
	assertRow(t, newFakeStore(), ctxAPIKey(), key(), 401, "key_unknown")
}

// Row 7: malformed record or wrong v/revoked/env/pepper_version → 401 key_record_invalid.
func TestRow07RecordInvalid(t *testing.T) {
	cases := map[string]string{
		"not json":           "not json",
		"array":              "[]",
		"null":               "null",
		"trailing data":      record(t, nil) + "x",
		"extra member":       record(t, func(m map[string]any) { m["admin"] = true }),
		"missing expires_at": record(t, func(m map[string]any) { delete(m, "expires_at") }),
		"v=2":                record(t, func(m map[string]any) { m["v"] = 2 }),
		"v string":           record(t, func(m map[string]any) { m["v"] = "1" }),
		"v float":            strings.Replace(record(t, nil), `"v":1`, `"v":1.0`, 1),
		"revoked true":       record(t, func(m map[string]any) { m["revoked"] = true }),
		"revoked string":     record(t, func(m map[string]any) { m["revoked"] = "false" }),
		"other env":          record(t, func(m map[string]any) { m["env"] = tEnvB }),
		"pepper_version 2":   record(t, func(m map[string]any) { m["pepper_version"] = 2 }),
		"digest upper":       record(t, func(m map[string]any) { m["digest"] = strings.ToUpper(m["digest"].(string)) }),
		"digest short":       record(t, func(m map[string]any) { m["digest"] = m["digest"].(string)[:62] }),
		"consumer not uuid":  record(t, func(m map[string]any) { m["consumer_id"] = "x\r\nx-evil: 1" }),
		"expires float":      record(t, func(m map[string]any) { m["expires_at"] = 1.5 }),
		"expires string":     record(t, func(m map[string]any) { m["expires_at"] = "1900000000" }),
		"expires exponent":   strings.Replace(record(t, nil), `"expires_at":null`, `"expires_at":1e10`, 1),
	}
	for name, rec := range cases {
		t.Run(name, func(t *testing.T) {
			s := newFakeStore()
			s.records[recordKey(tEnv, tPrefix)] = rec
			assertRow(t, s, ctxAPIKey(), key(), 401, "key_record_invalid")
		})
	}
}

// Row 8: HMAC mismatch → 401 key_digest_mismatch.
func TestRow08DigestMismatch(t *testing.T) {
	s := newFakeStore()
	s.records[recordKey(tEnv, tPrefix)] = record(t, func(m map[string]any) {
		m["digest"] = strings.Repeat("0", 64)
	})
	assertRow(t, s, ctxAPIKey(), key(), 401, "key_digest_mismatch")

	// Same prefix, different secret.
	other := "ask_0000a003_" + tPrefix + "_" + strings.Repeat("Z", 43)
	assertRow(t, storeWithValidRecord(t), ctxAPIKey(), []reqOpt{withHeaders(map[string]string{"x-api-key": other})}, 401, "key_digest_mismatch")

	// A record digest computed with a different pepper.
	s = newFakeStore()
	s.records[recordKey(tEnv, tPrefix)] = record(t, func(m map[string]any) {
		m["digest"] = hex.EncodeToString(keyDigest([]byte("another-pepper-another-pepper-xx"), tKey))
	})
	assertRow(t, s, ctxAPIKey(), key(), 401, "key_digest_mismatch")
}

// Row 9: expires_at ≤ now → 401 key_expired (boundary included).
func TestRow09Expired(t *testing.T) {
	for name, exp := range map[string]int64{"past": tNowUnix - 1, "exactly now": tNowUnix} {
		t.Run(name, func(t *testing.T) {
			s := newFakeStore()
			s.records[recordKey(tEnv, tPrefix)] = record(t, func(m map[string]any) { m["expires_at"] = exp })
			assertRow(t, s, ctxAPIKey(), key(), 401, "key_expired")
		})
	}
	s := newFakeStore()
	s.records[recordKey(tEnv, tPrefix)] = record(t, func(m map[string]any) { m["expires_at"] = tNowUnix + 1 })
	assertRow(t, s, ctxAPIKey(), key(), 200, "ok")
}

func ctxJWTConsumer() map[string]string {
	return withRL(map[string]string{"env": tEnv, "route": tRoute, "auth": "jwt"}, "5", "60", "consumer")
}

// Row 10: auth=jwt, rl_key_by=consumer, payload missing → 503 jwt_metadata_missing.
func TestRow10JWTMetadataMissing(t *testing.T) {
	assertRow(t, newFakeStore(), ctxJWTConsumer(), nil, 503, "jwt_metadata_missing")
}

// Row 11: iss/sub missing, empty or not a string → 401 jwt_identity_missing.
func TestRow11JWTIdentityMissing(t *testing.T) {
	for name, p := range map[string]map[string]any{
		"no sub":     {"iss": "https://idp.example.com/"},
		"no iss":     {"sub": "u1"},
		"empty sub":  {"iss": "https://idp.example.com/", "sub": ""},
		"number sub": {"iss": "https://idp.example.com/", "sub": 42},
		"list iss":   {"iss": []any{"a"}, "sub": "u1"},
	} {
		t.Run(name, func(t *testing.T) {
			s := newFakeStore()
			assertRow(t, s, ctxJWTConsumer(), []reqOpt{withJWT(t, p)}, 401, "jwt_identity_missing")
			if s.hits != 0 {
				t.Fatal("counted an unauthenticated request")
			}
		})
	}
}

// Row 12: auth=api_key, no rl_* → allow with the consumer header.
func TestRow12AllowNoRateLimit(t *testing.T) {
	s := storeWithValidRecord(t)
	assertRow(t, s, ctxAPIKey(), key(), 200, "ok")
	if s.hits != 0 {
		t.Fatal("rate limiter called without rl_*")
	}
}

// Row 13: rl_key_by=ip and the source does not parse → 503 context_invalid.
func TestRow13BadSource(t *testing.T) {
	ce := withRL(map[string]string{"env": tEnv, "route": tRoute, "auth": "none"}, "5", "60", "ip")
	assertRow(t, newFakeStore(), ce, nil, 503, "context_invalid")
	assertRow(t, newFakeStore(), ce, []reqOpt{withSource("not-an-ip")}, 503, "context_invalid")
}

// Row 14: script error or timeout (incl. OOM) → 503 redis_unavailable.
func TestRow14ScriptError(t *testing.T) {
	s := storeWithValidRecord(t)
	s.hitErr = errInjected
	assertRow(t, s, withRL(ctxAPIKey(), "5", "60", "consumer"), key(), 503, "redis_unavailable")
}

// Row 15: c > rl_limit → 429 rate_limited with Retry-After.
func TestRow15RateLimited(t *testing.T) {
	s := storeWithValidRecord(t)
	s.pttl = 4_001
	ce := withRL(ctxAPIKey(), "2", "60", "consumer")
	for i := 0; i < 2; i++ {
		assertRow(t, s, ce, key(), 200, "ok")
	}
	resp, d, _ := run(t, s, checkReq(ce, key()...))
	if httpStatus(t, resp) != 429 || d.Reason != "rate_limited" {
		t.Fatalf("want 429 rate_limited, got %d %q", httpStatus(t, resp), d.Reason)
	}
	ra := ""
	for _, h := range resp.GetDeniedResponse().GetHeaders() {
		if h.GetHeader().GetKey() == "retry-after" {
			ra = h.GetHeader().GetValue()
		}
	}
	if ra != "5" {
		t.Fatalf("retry-after %q, want 5 (ceil(4001 ms))", ra)
	}
}

// Row 16: under the limit → allow; the counter key is the RL-U-01 key of
// this env/route/policy/identity/window.
func TestRow16Allow(t *testing.T) {
	s := storeWithValidRecord(t)
	assertRow(t, s, withRL(ctxAPIKey(), "5", "60", "consumer"), key(), 200, "ok")
	start, ttl := window(tNow.UnixMilli(), 60)
	if want := rlKey(tEnv, tRoute, tPolicy, "consumer", tConsumer, start); s.hitKeys[0] != want {
		t.Fatalf("hit key %q, want %q", s.hitKeys[0], want)
	}
	if s.hitTTLs[0] != ttl || ttl != 30_000 {
		t.Fatalf("ttl %d (window ttl %d), want 30000", s.hitTTLs[0], ttl)
	}
}

// Last row: a panic anywhere → 503 internal_error, never allow.
func TestRowPanic(t *testing.T) {
	s := storeWithValidRecord(t)
	s.panicGet = true
	assertRow(t, s, ctxAPIKey(), key(), 503, "internal_error")
}

// Rows 2–9 all produce the same response (GW-KEY-02, T-PS-04).
func TestUnauthenticatedResponsesIdentical(t *testing.T) {
	var bodies []string
	add := func(s Store, opts []reqOpt) {
		resp, _, _ := run(t, s, checkReq(ctxAPIKey(), opts...))
		bodies = append(bodies, resp.String())
	}
	add(newFakeStore(), nil)
	add(newFakeStore(), []reqOpt{withHeaders(map[string]string{"x-api-key": "nope"})})
	add(newFakeStore(), key())
	s := newFakeStore()
	s.records[recordKey(tEnv, tPrefix)] = "{}"
	add(s, key())
	s = newFakeStore()
	s.records[recordKey(tEnv, tPrefix)] = record(t, func(m map[string]any) { m["expires_at"] = int64(1) })
	add(s, key())
	for _, b := range bodies[1:] {
		if b != bodies[0] {
			t.Fatalf("401 responses differ:\n%s\n%s", bodies[0], b)
		}
	}
}

// IP identity: an IPv4-mapped IPv6 peer counts as its IPv4 address.
func TestIPIdentityUnmapped(t *testing.T) {
	ce := withRL(map[string]string{"env": tEnv, "route": tRoute, "auth": "none"}, "5", "60", "ip")
	s := newFakeStore()
	run(t, s, checkReq(ce, withSource("::ffff:10.1.2.3")))
	run(t, s, checkReq(ce, withSource("10.1.2.3")))
	if s.hitKeys[0] != s.hitKeys[1] {
		t.Fatalf("mapped and plain IPv4 got different buckets: %v", s.hitKeys)
	}
	run(t, s, checkReq(ce, withSource("fd00:a5:6::10")))
	if s.hitKeys[2] == s.hitKeys[0] {
		t.Fatal("IPv6 and IPv4 share a bucket")
	}
}

// JWT identity is (iss, sub) and keyed separately per sub (GW-RL-09 logic).
func TestJWTIdentityBuckets(t *testing.T) {
	s := newFakeStore()
	run(t, s, checkReq(ctxJWTConsumer(), withJWT(t, map[string]any{"iss": "https://i/", "sub": "a"})))
	run(t, s, checkReq(ctxJWTConsumer(), withJWT(t, map[string]any{"iss": "https://i/", "sub": "b"})))
	run(t, s, checkReq(ctxJWTConsumer(), withJWT(t, map[string]any{"iss": "https://i/", "sub": "a"}), withHeaders(map[string]string{"x-apishield-jwt-sub": "b"})))
	if s.hitKeys[0] == s.hitKeys[1] || s.hitKeys[0] != s.hitKeys[2] {
		t.Fatalf("jwt buckets wrong: %v", s.hitKeys)
	}
}
