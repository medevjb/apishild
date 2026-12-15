package main

import (
	"regexp"
	"strings"
	"testing"
)

// RL-U-01: the rate-limit key cannot collide through delimiter injection.

var rlKeyRE = regexp.MustCompile(`^rl:v1:[0-9a-f-]{36}:[0-9a-f-]{36}:[0-9a-f-]{36}:(consumer|jwt|ip):[0-9a-f]{64}:[0-9]+$`)

func TestRLU01KeyShape(t *testing.T) {
	k := rlKey(tEnv, tRoute, tPolicy, "consumer", tConsumer, 1_800_000_000_000)
	if !rlKeyRE.MatchString(k) {
		t.Fatalf("key %q does not match the RL-U-01 grammar", k)
	}
	if n := strings.Count(k, ":"); n != 7 {
		t.Fatalf("key has %d separators, want 7", n)
	}
	// Identity text containing ':' or newlines is hashed, never embedded.
	k2 := rlKey(tEnv, tRoute, tPolicy, "jwt", jwtIdentity("https://a:b/", "x:y\n"), 0)
	if !rlKeyRE.MatchString(k2) || strings.Count(k2, ":") != 7 {
		t.Fatalf("hostile identity leaked into key: %q", k2)
	}
}

func TestRLU01NoCollisions(t *testing.T) {
	type in struct{ env, route, policy, kind, id string }
	inputs := []in{
		{tEnv, tRoute, tPolicy, "consumer", tConsumer},
		{tEnvB, tRoute, tPolicy, "consumer", tConsumer},                                // other environment (GW-RL-07)
		{tEnv, "01938f4e-1a00-7000-8000-00000000c011", tPolicy, "consumer", tConsumer}, // other route
		{tEnv, tRoute, "01938f4e-1a00-7000-8000-00000000d002", "consumer", tConsumer},  // other policy
		{tEnv, tRoute, tPolicy, "ip", tConsumer},                                       // same raw text, other kind
		{tEnv, tRoute, tPolicy, "jwt", jwtIdentity("ab", "c")},
		{tEnv, tRoute, tPolicy, "jwt", jwtIdentity("a", "bc")},  // length prefix separates
		{tEnv, tRoute, tPolicy, "jwt", jwtIdentity("1:a", "b")}, // "3:1:ab" vs "1:a"+"b"...
		{tEnv, tRoute, tPolicy, "jwt", jwtIdentity("", "1:ab")},
	}
	seen := map[string]in{}
	for _, i := range inputs {
		k := rlKey(i.env, i.route, i.policy, i.kind, i.id, 60_000)
		if prev, dup := seen[k]; dup {
			t.Fatalf("collision: %+v and %+v -> %s", prev, i, k)
		}
		seen[k] = i
	}
	if jwtIdentity("ab", "c") == jwtIdentity("a", "bc") {
		t.Fatal("jwt identity not length-prefixed")
	}
}

func TestWindowMath(t *testing.T) {
	cases := []struct{ now, w, start, ttl int64 }{
		{0, 60, 0, 60_000},
		{59_999, 60, 0, 1},
		{60_000, 60, 60_000, 60_000},
		{1_800_000_030_500, 60, 1_800_000_000_000, 29_500},
		{12_345, 1, 12_000, 655},
		{86_400_000*3 + 1, 86400, 86_400_000 * 3, 86_400_000 - 1},
	}
	for _, c := range cases {
		s, ttl := window(c.now, c.w)
		if s != c.start || ttl != c.ttl || ttl < 1 {
			t.Fatalf("window(%d,%d) = %d,%d want %d,%d", c.now, c.w, s, ttl, c.start, c.ttl)
		}
	}
}

func TestRetryAfter(t *testing.T) {
	for pttl, want := range map[int64]int64{-2: 1, 0: 1, 1: 1, 999: 1, 1000: 1, 1001: 2, 59_999: 60, 60_000: 60} {
		if got := retryAfter(pttl); got != want {
			t.Fatalf("retryAfter(%d)=%d want %d", pttl, got, want)
		}
	}
}

// The script text is byte-identical to GATEWAY_CONTRACT §13.8.
func TestScriptMatchesContract(t *testing.T) {
	for _, line := range []string{
		"local c = redis.call('INCR', KEYS[1])",
		"if c == 1 then redis.call('PEXPIRE', KEYS[1], ARGV[1]) end",
		"local t = redis.call('PTTL', KEYS[1])",
		"if t < 0 then",
		"  redis.call('PEXPIRE', KEYS[1], ARGV[1])",
		"  t = tonumber(ARGV[1])",
		"end",
		"return {c, t}",
	} {
		if !strings.Contains(rateLimitScript, line+"\n") {
			t.Fatalf("script missing line %q", line)
		}
	}
}
