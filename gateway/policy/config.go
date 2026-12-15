package main

import (
	"encoding/hex"
	"errors"
	"fmt"
	"net"
	"regexp"
	"strconv"
	"strings"
	"time"
)

// Configuration (GATEWAY_CONTRACT §13.6.1, §16.6). Every invalid value is a startup
// error: the service refuses to start rather than fall back to a default that
// could weaken a decision. Error messages never contain secret values.

const (
	defaultSocket       = "/var/run/apishield-policy/policy.sock"
	defaultRedisAddr    = "redis:6379"
	defaultRedisUser    = "apishield_policy"
	defaultRedisTimeout = 100
	defaultPoolSize     = 64
)

var pepperRE = regexp.MustCompile(`^[0-9a-f]{64}$`)

type logLevel int

const (
	levelDebug logLevel = iota
	levelInfo
	levelWarn
	levelError
)

var logLevels = map[string]logLevel{"debug": levelDebug, "info": levelInfo, "warn": levelWarn, "error": levelError}

type config struct {
	socket       string
	pepper       []byte
	webhookKey   []byte // APISHIELD_WEBHOOK_SECRET_KEY, 32 bytes (GATEWAY_CONTRACT §16.6)
	redisAddr    string
	redisUser    string
	redisPass    string
	redisTimeout time.Duration
	poolSize     int
	logLevel     logLevel
}

// socketPath returns the socket path only (used by the healthcheck CLI mode,
// which must work without the pepper or the Redis password).
func socketPath(lookup func(string) (string, bool)) (string, error) {
	s, ok := lookup("APISHIELD_POLICY_SOCKET")
	if !ok || s == "" {
		s = defaultSocket
	}
	if !strings.HasPrefix(s, "/") || len(s) > 100 {
		return "", errors.New("APISHIELD_POLICY_SOCKET must be an absolute path of at most 100 bytes")
	}
	return s, nil
}

func loadConfig(lookup func(string) (string, bool)) (*config, error) {
	get := func(k, def string) string {
		if v, ok := lookup(k); ok && v != "" {
			return v
		}
		return def
	}
	c := &config{}
	var err error
	if c.socket, err = socketPath(lookup); err != nil {
		return nil, err
	}

	p := get("APISHIELD_API_KEY_PEPPER", "")
	if !pepperRE.MatchString(p) {
		return nil, errors.New("APISHIELD_API_KEY_PEPPER must be exactly 64 lower-case hex characters (refusing to start)")
	}
	c.pepper, _ = hex.DecodeString(p)

	c.redisAddr = get("APISHIELD_POLICY_REDIS_ADDR", defaultRedisAddr)
	host, port, err := net.SplitHostPort(c.redisAddr)
	if err != nil || host == "" {
		return nil, errors.New("APISHIELD_POLICY_REDIS_ADDR must be host:port")
	}
	if n, err := strconv.Atoi(port); err != nil || n < 1 || n > 65535 {
		return nil, errors.New("APISHIELD_POLICY_REDIS_ADDR port must be 1..65535")
	}

	c.redisUser = get("APISHIELD_POLICY_REDIS_USERNAME", defaultRedisUser)
	c.redisPass = get("APISHIELD_POLICY_REDIS_PASSWORD", "")
	if c.redisPass == "" {
		return nil, errors.New("APISHIELD_POLICY_REDIS_PASSWORD is required (refusing to start)")
	}

	// §16.6: the AES-256-GCM key of the whsec:* records. Same format as the
	// pepper (64 lower-case hex = 32 bytes). Checked after the Redis password
	// so the existing startup errors keep their order.
	wk := get("APISHIELD_WEBHOOK_SECRET_KEY", "")
	if !pepperRE.MatchString(wk) {
		return nil, errors.New("APISHIELD_WEBHOOK_SECRET_KEY must be exactly 64 lower-case hex characters (refusing to start)")
	}
	c.webhookKey, _ = hex.DecodeString(wk)

	ms, err := intIn(get("APISHIELD_POLICY_REDIS_TIMEOUT_MS", strconv.Itoa(defaultRedisTimeout)), 1, 1000)
	if err != nil {
		return nil, fmt.Errorf("APISHIELD_POLICY_REDIS_TIMEOUT_MS: %w", err)
	}
	c.redisTimeout = time.Duration(ms) * time.Millisecond

	if c.poolSize, err = intIn(get("APISHIELD_POLICY_REDIS_POOL_SIZE", strconv.Itoa(defaultPoolSize)), 1, 1024); err != nil {
		return nil, fmt.Errorf("APISHIELD_POLICY_REDIS_POOL_SIZE: %w", err)
	}

	lv, ok := logLevels[get("APISHIELD_POLICY_LOG_LEVEL", "info")]
	if !ok {
		return nil, errors.New("APISHIELD_POLICY_LOG_LEVEL must be debug, info, warn or error")
	}
	c.logLevel = lv
	return c, nil
}

func intIn(s string, lo, hi int) (int, error) {
	n, err := strconv.Atoi(s)
	if err != nil || n < lo || n > hi || strconv.Itoa(n) != s {
		return 0, fmt.Errorf("must be an integer %d..%d", lo, hi)
	}
	return n, nil
}
