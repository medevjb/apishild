package main

import (
	"bufio"
	"bytes"
	"context"
	"encoding/hex"
	"encoding/json"
	"strings"
	"testing"
)

// PS-05: the logs never contain the raw key, header values, the digest, the
// pepper, JWT claims, client IPs or the Redis record body. Every decision path
// runs at debug level (the most verbose) with canary values.
func TestPS05LogCanary(t *testing.T) {
	var out bytes.Buffer
	canaryHeaders := map[string]string{
		"x-api-key":     tKey,
		"cookie":        "session=CANARY-cookie-value",
		"authorization": "Bearer CANARY-authorization-value",
		"x-custom":      "CANARY-custom-value",
	}
	claims := map[string]any{"iss": "https://CANARY-issuer.example/", "sub": "CANARY-subject", "email": "CANARY@example.com"}
	srcIP := "203.0.113.77"
	digestHex := hex.EncodeToString(keyDigest(tPepper, tKey))

	s := storeWithValidRecord(t)
	a := newTestAuthorizer(s, &out)
	reqs := []map[string]string{
		ctxAPIKey(),
		withRL(ctxAPIKey(), "1", "60", "consumer"),
		withRL(ctxAPIKey(), "1", "60", "consumer"), // 429
		withRL(map[string]string{"env": tEnv, "route": tRoute, "auth": "jwt"}, "5", "60", "consumer"),
		withRL(map[string]string{"env": tEnv, "route": tRoute, "auth": "none"}, "5", "60", "ip"),
		{"env": tEnv, "route": tRoute, "auth": "api_key", "evil": tKey}, // invalid context carrying the key
		{"env": tKey, "route": tRoute, "auth": "api_key"},
	}
	for _, ce := range reqs {
		r := checkReq(ce, withHeaders(canaryHeaders), withSource(srcIP), withJWT(t, claims))
		if _, err := a.Check(context.Background(), r); err != nil {
			t.Fatal(err)
		}
	}
	// Failure paths with records that contain canaries.
	for _, rec := range []string{
		record(t, func(m map[string]any) { m["revoked"] = true }),
		`{"CANARY-record":"` + digestHex + `"}`,
		record(t, func(m map[string]any) { m["digest"] = strings.Repeat("a", 64) }),
	} {
		s.records[recordKey(tEnv, tPrefix)] = rec
		if _, err := a.Check(context.Background(), checkReq(ctxAPIKey(), withHeaders(canaryHeaders))); err != nil {
			t.Fatal(err)
		}
	}
	s.getErr = errInjected
	_, _ = a.Check(context.Background(), checkReq(ctxAPIKey(), withHeaders(canaryHeaders)))

	logs := out.String()
	if logs == "" {
		t.Fatal("no logs written")
	}
	for _, c := range []string{
		tKey, tSecret, "CANARY", digestHex, hex.EncodeToString(tPepper), srcIP, "203.0.113",
		"session=", "Bearer", "@example.com", errInjected.Error(),
	} {
		if strings.Contains(logs, c) {
			t.Fatalf("log contains canary %q:\n%s", c, logs)
		}
	}
	// key_prefix is the 8-char prefix and nothing more.
	sc := bufio.NewScanner(strings.NewReader(logs))
	for sc.Scan() {
		var m map[string]any
		if err := json.Unmarshal(sc.Bytes(), &m); err != nil {
			t.Fatalf("non-JSON log line %q", sc.Text())
		}
		if p, ok := m["key_prefix"]; ok && p != tPrefix {
			t.Fatalf("key_prefix %v", p)
		}
		if m["msg"] == "decision" {
			for k := range m {
				if !decisionFields[k] {
					t.Fatalf("unexpected decision log field %q", k)
				}
			}
		}
	}
}

var decisionFields = map[string]bool{
	"ts": true, "level": true, "msg": true, "request_id": true, "env": true, "route": true,
	"decision": true, "status": true, "reason": true, "auth": true, "key_prefix": true,
	"consumer_id": true, "identity_kind": true, "duration_us": true,
}

// Allows are logged at debug only; denies at info.
func TestLogLevels(t *testing.T) {
	var out bytes.Buffer
	a := newTestAuthorizer(storeWithValidRecord(t), &out)
	a.log.level = levelInfo
	_, _ = a.Check(context.Background(), checkReq(ctxAPIKey(), key()...))
	if out.Len() != 0 {
		t.Fatalf("allow logged at info: %s", out.String())
	}
	_, _ = a.Check(context.Background(), checkReq(ctxAPIKey()))
	d := lastDecision(t, &out)
	if d.Level != "info" || d.Decision != "deny" || d.Reason != "key_missing" || d.Env != tEnv || d.Route != tRoute || d.Auth != "api_key" {
		t.Fatalf("deny line %+v", d)
	}
	if strings.Contains(out.String(), "check_request") {
		t.Fatal("check_request diagnostic emitted above debug")
	}
}

// GW-KEY-09 diagnostic: at debug, header NAMES (never values) are logged.
func TestCheckRequestDiagnostic(t *testing.T) {
	var out bytes.Buffer
	a := newTestAuthorizer(storeWithValidRecord(t), &out)
	_, _ = a.Check(context.Background(), checkReq(ctxAPIKey(), withHeaders(map[string]string{"x-api-key": tKey, ":path": "/p"}), withSource("10.0.0.1")))
	var line checkRequestLine
	for _, l := range strings.Split(strings.TrimSpace(out.String()), "\n") {
		if strings.Contains(l, `"check_request"`) {
			if err := json.Unmarshal([]byte(l), &line); err != nil {
				t.Fatal(err)
			}
		}
	}
	if strings.Join(line.HeaderNames, ",") != ":path,x-api-key" || !line.SourcePresent || line.RequestID == "" {
		t.Fatalf("diagnostic %+v", line)
	}
	if strings.Contains(out.String(), tKey) || strings.Contains(out.String(), "10.0.0.1") {
		t.Fatal("diagnostic leaked a value")
	}
}
