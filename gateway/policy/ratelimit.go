package main

import (
	"crypto/sha256"
	"encoding/hex"
	"strconv"
)

// Fixed-window rate limiting (GATEWAY_CONTRACT §13.8).

// rateLimitScript runs atomically in Redis: KEYS[1] = counter key,
// ARGV[1] = ttl_ms. Returns {count, pttl}. The t < 0 branch repairs a counter
// that lost its TTL (RL-U-02). Byte-identical to the contract.
const rateLimitScript = `local c = redis.call('INCR', KEYS[1])
if c == 1 then redis.call('PEXPIRE', KEYS[1], ARGV[1]) end
local t = redis.call('PTTL', KEYS[1])
if t < 0 then
  redis.call('PEXPIRE', KEYS[1], ARGV[1])
  t = tonumber(ARGV[1])
end
return {c, t}
`

// window returns the epoch-aligned window start (ms) and the remaining TTL
// (ms, >= 1) for nowMs and a window of windowS seconds.
func window(nowMs, windowS int64) (start, ttlMs int64) {
	w := windowS * 1000
	start = nowMs / w * w
	ttlMs = start + w - nowMs
	return start, ttlMs
}

// rlKey (RL-U-01): rl:v1:{env}:{route}:{policy}:{kind}:{hex(sha256(raw))}:{window_start}.
// env, route and policy are validated UUIDs, kind is an enum, the identity is
// hashed to 64 hex and the window start is decimal: no component can contain
// ':' so the key is collision-proof without escaping.
func rlKey(env, route, policy, kind, rawIdentity string, windowStart int64) string {
	h := sha256.Sum256([]byte(rawIdentity))
	return "rl:v1:" + env + ":" + route + ":" + policy + ":" + kind + ":" +
		hex.EncodeToString(h[:]) + ":" + strconv.FormatInt(windowStart, 10)
}

// jwtIdentity is length-prefixed so no (iss, sub) pair collides with another.
func jwtIdentity(iss, sub string) string { return strconv.Itoa(len(iss)) + ":" + iss + sub }

// retryAfter = max(1, ceil(pttl / 1000)).
func retryAfter(pttlMs int64) int64 {
	s := (pttlMs + 999) / 1000
	if s < 1 {
		return 1
	}
	return s
}
