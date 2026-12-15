//go:build redisintegration

// Real-Redis tests (RL-U-02, PS-08, WH replay marker). Not compiled by the plain `go test`
// (build tag), so they are never skipped: the gateway smoke builds this test
// binary into the `redistest` image target and runs it on the smoke stack's
// `cache` network against the real Redis with the contract ACL
// (gateway/envoy/ci/smoke.sh). Configuration comes from:
//
//	APISHIELD_TEST_REDIS_ADDR            host:port
//	APISHIELD_TEST_REDIS_POLICY_PASSWORD password of apishield_policy (contract ACL line, §16.6)
//	APISHIELD_TEST_REDIS_MIN_PASSWORD    password of apishield_policy_min (same line minus +hello +client|setinfo)
//	APISHIELD_TEST_REDIS_ADMIN_USER      admin user (plays Laravel's runtime connection)
//	APISHIELD_TEST_REDIS_ADMIN_PASSWORD
package main

import (
	"context"
	"fmt"
	"os"
	"sort"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/redis/go-redis/v9"
)

func mustEnv(t *testing.T, k string) string {
	t.Helper()
	v := os.Getenv(k)
	if v == "" {
		t.Fatalf("%s is required for the redisintegration tests", k)
	}
	return v
}

func policyClient(t *testing.T, user, pass string, timeout time.Duration, pool int) *redis.Client {
	c := newRedisClient(&config{
		redisAddr: mustEnv(t, "APISHIELD_TEST_REDIS_ADDR"), redisUser: user, redisPass: pass,
		redisTimeout: timeout, poolSize: pool,
	})
	t.Cleanup(func() { c.Close() })
	return c
}

func adminClient(t *testing.T) *redis.Client {
	c := redis.NewClient(&redis.Options{
		Addr:     mustEnv(t, "APISHIELD_TEST_REDIS_ADDR"),
		Username: mustEnv(t, "APISHIELD_TEST_REDIS_ADMIN_USER"),
		Password: mustEnv(t, "APISHIELD_TEST_REDIS_ADMIN_PASSWORD"),
	})
	t.Cleanup(func() { c.Close() })
	return c
}

func uniqueKey(name string) string {
	return fmt.Sprintf("rl:v1:test:%s:%d", name, time.Now().UnixNano())
}

// RL-U-02 (1): first hit sets PTTL ≈ ttl_ms.
func TestRLU02FirstHitSetsTTL(t *testing.T) {
	s := newRedisStore(policyClient(t, "apishield_policy", mustEnv(t, "APISHIELD_TEST_REDIS_POLICY_PASSWORD"), time.Second, 8))
	k := uniqueKey("ttl")
	c, pttl, err := s.Hit(context.Background(), k, 30_000)
	if err != nil {
		t.Fatal(err)
	}
	if c != 1 || pttl < 29_000 || pttl > 30_000 {
		t.Fatalf("first hit count=%d pttl=%d, want 1 and ~30000", c, pttl)
	}
	c, pttl2, err := s.Hit(context.Background(), k, 99_000) // later hits never extend the TTL
	if err != nil || c != 2 || pttl2 > pttl {
		t.Fatalf("second hit count=%d pttl=%d err=%v", c, pttl2, err)
	}
}

// RL-U-02 (2): a counter whose TTL was removed is repaired.
func TestRLU02RepairsLostTTL(t *testing.T) {
	s := newRedisStore(policyClient(t, "apishield_policy", mustEnv(t, "APISHIELD_TEST_REDIS_POLICY_PASSWORD"), time.Second, 8))
	admin := adminClient(t)
	k := uniqueKey("repair")
	ctx := context.Background()
	if err := admin.Set(ctx, k, 5, 0).Err(); err != nil { // counter with no TTL
		t.Fatal(err)
	}
	c, pttl, err := s.Hit(ctx, k, 20_000)
	if err != nil {
		t.Fatal(err)
	}
	if c != 6 || pttl != 20_000 {
		t.Fatalf("repair: count=%d pttl=%d, want 6 and 20000", c, pttl)
	}
	if got := admin.PTTL(ctx, k).Val(); got <= 0 || got > 20*time.Second {
		t.Fatalf("TTL not restored: %v", got)
	}
}

// RL-U-02 (3): 1,000 concurrent EVALSHA on one key return 1..1000 exactly once.
func TestRLU02ConcurrentExactCounts(t *testing.T) {
	s := newRedisStore(policyClient(t, "apishield_policy", mustEnv(t, "APISHIELD_TEST_REDIS_POLICY_PASSWORD"), time.Second, 64))
	k := uniqueKey("concurrent")
	const n = 1000
	counts := make([]int64, n)
	errs := make([]error, n)
	var wg sync.WaitGroup
	for i := 0; i < n; i++ {
		wg.Add(1)
		go func(i int) {
			defer wg.Done()
			counts[i], _, errs[i] = s.Hit(context.Background(), k, 60_000)
		}(i)
	}
	wg.Wait()
	for _, e := range errs {
		if e != nil {
			t.Fatal(e)
		}
	}
	sort.Slice(counts, func(a, b int) bool { return counts[a] < counts[b] })
	for i, c := range counts {
		if c != int64(i+1) {
			t.Fatalf("counts not exactly 1..%d: position %d has %d", n, i, c)
		}
	}
}

// RL-U-02 (4): NOSCRIPT falls back to EVAL.
func TestRLU02NoScriptFallback(t *testing.T) {
	s := newRedisStore(policyClient(t, "apishield_policy", mustEnv(t, "APISHIELD_TEST_REDIS_POLICY_PASSWORD"), time.Second, 8))
	admin := adminClient(t)
	ctx := context.Background()
	if err := admin.ScriptFlush(ctx).Err(); err != nil {
		t.Fatal(err)
	}
	if ok, _ := admin.ScriptExists(ctx, s.script.Hash()).Result(); len(ok) != 1 || ok[0] {
		t.Fatalf("script still cached after SCRIPT FLUSH: %v", ok)
	}
	c, _, err := s.Hit(ctx, uniqueKey("noscript"), 10_000)
	if err != nil || c != 1 {
		t.Fatalf("hit after SCRIPT FLUSH: c=%d err=%v", c, err)
	}
	if ok, _ := admin.ScriptExists(ctx, s.script.Hash()).Result(); len(ok) != 1 || !ok[0] {
		t.Fatal("EVAL fallback did not load the script")
	}
}

// PS-08: the contract ACL allows exactly what the service needs.
func TestPS08ACL(t *testing.T) {
	ctx := context.Background()
	c := policyClient(t, "apishield_policy", mustEnv(t, "APISHIELD_TEST_REDIS_POLICY_PASSWORD"), time.Second, 4)
	admin := adminClient(t)
	if err := admin.Set(ctx, "apikey:acltest:x", "v", time.Minute).Err(); err != nil {
		t.Fatal(err)
	}
	if err := admin.Set(ctx, "whsec:acltest:x", "w", time.Minute).Err(); err != nil {
		t.Fatal(err)
	}
	if v, err := c.Get(ctx, "whsec:acltest:x").Result(); err != nil || v != "w" {
		t.Fatalf("GET whsec:* as apishield_policy: %q %v", v, err)
	}
	// §16.6: the replay marker is the one write the policy user may do with SET.
	wr := fmt.Sprintf("whreplay:acltest:%d", time.Now().UnixNano())
	if v, err := c.Do(ctx, "set", wr, "1", "NX", "PX", 1000).Result(); err != nil || v != "OK" {
		t.Fatalf("SET whreplay:x 1 NX PX 1000 as apishield_policy: %v %v", v, err)
	}
	if v, err := c.Get(ctx, "apikey:acltest:x").Result(); err != nil || v != "v" {
		t.Fatalf("GET apikey:* as apishield_policy: %q %v", v, err)
	}
	if err := c.Ping(ctx).Err(); err != nil {
		t.Fatalf("PING: %v", err)
	}
	if _, _, err := newRedisStore(c).Hit(ctx, uniqueKey("acl"), 1000); err != nil {
		t.Fatalf("rate-limit script under the ACL: %v", err)
	}
	forbidden := map[string]func() error{
		"SET apikey:x": func() error { return c.Set(ctx, "apikey:acltest:x", "evil", 0).Err() },
		"DEL apikey:x": func() error { return c.Del(ctx, "apikey:acltest:x").Err() },
		"KEYS *":       func() error { return c.Keys(ctx, "*").Err() },
		"CONFIG GET":   func() error { return c.ConfigGet(ctx, "maxmemory").Err() },
		"FLUSHALL":     func() error { return c.FlushAll(ctx).Err() },
		"GET other:x":  func() error { return c.Get(ctx, "other:x").Err() },
		"SET other:x":  func() error { return c.Set(ctx, "other:x", "1", 0).Err() },
		"SET whsec:x":  func() error { return c.Set(ctx, "whsec:acltest:x", "evil", 0).Err() },
		"DEL whsec:x":  func() error { return c.Del(ctx, "whsec:acltest:x").Err() },
		"DEL whreplay": func() error { return c.Del(ctx, wr).Err() },
		"EVAL write apikey": func() error {
			return c.Eval(ctx, "return redis.call('SET', KEYS[1], 'evil')", []string{"apikey:acltest:x"}).Err()
		},
		"INCR apikey:x": func() error { return c.Incr(ctx, "apikey:acltest:x").Err() },
		"SET rl:x": func() error {
			return c.Set(ctx, uniqueKey("aclset"), "1", time.Second).Err()
		},
	}
	names := make([]string, 0, len(forbidden))
	for n := range forbidden {
		names = append(names, n)
	}
	sort.Strings(names)
	for _, n := range names {
		err := forbidden[n]()
		if err == nil || !strings.Contains(err.Error(), "NOPERM") {
			t.Errorf("%s as apishield_policy: want NOPERM, got %v", n, err)
		}
	}
	if v := admin.Get(ctx, "apikey:acltest:x").Val(); v != "v" {
		t.Fatalf("record modified through the policy user: %q", v)
	}
	if v := admin.Get(ctx, "whsec:acltest:x").Val(); v != "w" {
		t.Fatalf("webhook record modified through the policy user: %q", v)
	}
	fmt.Println("RESULT ps08-acl: GET apikey:*, GET whsec:*, PING, the rate-limit script (EVALSHA/EVAL with INCR/PEXPIRE/PTTL) and SET whreplay:x 1 NX PX 1000 work; " +
		strings.Join(names, ", ") + " -> NOPERM")
}

// PS-08 [CI]: are +hello / +client|setinfo needed? The same ACL minus those
// two permissions, used through the production client options.
func TestPS08HelloSetinfoNeeded(t *testing.T) {
	ctx := context.Background()
	c := policyClient(t, "apishield_policy_min", mustEnv(t, "APISHIELD_TEST_REDIS_MIN_PASSWORD"), time.Second, 2)
	pingErr := c.Ping(ctx).Err()
	_, _, hitErr := newRedisStore(c).Hit(ctx, uniqueKey("min"), 1000)
	getErr := c.Get(ctx, "apikey:acltest:none").Err()
	if getErr == redis.Nil {
		getErr = nil
	}
	verdict := "NOT needed (client works without them)"
	if pingErr != nil || hitErr != nil || getErr != nil {
		verdict = fmt.Sprintf("NEEDED (without them: ping=%v hit=%v get=%v)", pingErr, hitErr, getErr)
	}
	fmt.Println("RESULT ps08-hello-setinfo: +hello/+client|setinfo " + verdict)
}

// §16.7 W10/W11 against the real Redis through the production store: the
// first SET NX PX wins, a second one returns "existed", and PX is applied.
func TestWHReplaySetNX(t *testing.T) {
	ctx := context.Background()
	s := newRedisStore(policyClient(t, "apishield_policy", mustEnv(t, "APISHIELD_TEST_REDIS_POLICY_PASSWORD"), time.Second, 4))
	admin := adminClient(t)
	k := fmt.Sprintf("whreplay:v1:test:%d", time.Now().UnixNano())
	set, err := s.SetNX(ctx, k, 60_000)
	if err != nil || !set {
		t.Fatalf("first SET NX: set=%v err=%v", set, err)
	}
	set, err = s.SetNX(ctx, k, 60_000)
	if err != nil || set {
		t.Fatalf("second SET NX: set=%v err=%v (want existed)", set, err)
	}
	if pttl := admin.PTTL(ctx, k).Val(); pttl <= 59*time.Second || pttl > 60*time.Second {
		t.Fatalf("PTTL %v, want ~60 s", pttl)
	}
	if v := admin.Get(ctx, k).Val(); v != "1" {
		t.Fatalf("value %q", v)
	}
	fmt.Println("RESULT wh-replay-setnx: SET whreplay:… 1 NX PX 60000 -> OK, repeat -> nil (existed), PTTL ~60 s")
}
