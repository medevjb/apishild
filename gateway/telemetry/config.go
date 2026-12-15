package main

import (
	"errors"
	"fmt"
	"regexp"
	"strconv"
	"strings"
	"time"
)

// Configuration (GATEWAY_CONTRACT §14.10.1). Every invalid value is a startup
// error. Error messages never contain the database password.

const (
	defaultALSSocket     = "/var/run/apishield-telemetry/als.sock"
	defaultMetricsSocket = "/var/run/apishield-telemetry/metrics.sock"
	defaultDBHost        = "postgres"
	defaultDBPort        = 5432
	defaultDBUser        = "apishield_telemetry"
	defaultLogName       = "apishield_http"
)

var (
	hostRE    = regexp.MustCompile(`^[A-Za-z0-9]([A-Za-z0-9.-]{0,252})$`)
	identRE   = regexp.MustCompile(`^[A-Za-z_][A-Za-z0-9_$-]{0,62}$`)
	logNameRE = regexp.MustCompile(`^[A-Za-z0-9._-]{1,128}$`)
)

type logLevel int

const (
	levelDebug logLevel = iota
	levelInfo
	levelWarn
	levelError
)

var logLevels = map[string]logLevel{"debug": levelDebug, "info": levelInfo, "warn": levelWarn, "error": levelError}

type config struct {
	alsSocket       string
	metricsSocket   string
	dbHost          string
	dbPort          int
	dbName          string
	dbUser          string
	dbPassword      string
	expectedLogName string
	queueCapacity   int
	batchMaxEntries int
	batchMaxWait    time.Duration
	dbRetries       int
	routeCacheSize  int
	logLevel        logLevel
}

// socketPath validates one socket path (absolute, fits in sun_path).
func socketPath(lookup func(string) (string, bool), key, def string) (string, error) {
	s, ok := lookup(key)
	if !ok || s == "" {
		s = def
	}
	if !strings.HasPrefix(s, "/") || len(s) > 100 || strings.ContainsRune(s, 0) {
		return "", fmt.Errorf("%s must be an absolute path of at most 100 bytes", key)
	}
	return s, nil
}

// alsSocketPath is all the healthcheck CLI needs (no DB password required).
func alsSocketPath(lookup func(string) (string, bool)) (string, error) {
	return socketPath(lookup, "APISHIELD_TELEMETRY_ALS_SOCKET", defaultALSSocket)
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
	if c.alsSocket, err = alsSocketPath(lookup); err != nil {
		return nil, err
	}
	if c.metricsSocket, err = socketPath(lookup, "APISHIELD_TELEMETRY_METRICS_SOCKET", defaultMetricsSocket); err != nil {
		return nil, err
	}
	if c.alsSocket == c.metricsSocket {
		return nil, errors.New("APISHIELD_TELEMETRY_ALS_SOCKET and APISHIELD_TELEMETRY_METRICS_SOCKET must differ")
	}

	c.dbHost = get("APISHIELD_TELEMETRY_DB_HOST", defaultDBHost)
	if !hostRE.MatchString(c.dbHost) {
		return nil, errors.New("APISHIELD_TELEMETRY_DB_HOST must be a host name or IPv4 address")
	}
	if c.dbPort, err = intIn(get("APISHIELD_TELEMETRY_DB_PORT", strconv.Itoa(defaultDBPort)), 1, 65535); err != nil {
		return nil, fmt.Errorf("APISHIELD_TELEMETRY_DB_PORT: %w", err)
	}
	c.dbName = get("APISHIELD_TELEMETRY_DB_NAME", "")
	if !identRE.MatchString(c.dbName) {
		return nil, errors.New("APISHIELD_TELEMETRY_DB_NAME is required (1-63 characters: letters, digits, _ $ -)")
	}
	c.dbUser = get("APISHIELD_TELEMETRY_DB_USER", defaultDBUser)
	if !identRE.MatchString(c.dbUser) {
		return nil, errors.New("APISHIELD_TELEMETRY_DB_USER must be 1-63 characters: letters, digits, _ $ -")
	}
	c.dbPassword = get("APISHIELD_TELEMETRY_DB_PASSWORD", "")
	if c.dbPassword == "" {
		return nil, errors.New("APISHIELD_TELEMETRY_DB_PASSWORD is required (refusing to start)")
	}
	if strings.ContainsRune(c.dbPassword, 0) {
		return nil, errors.New("APISHIELD_TELEMETRY_DB_PASSWORD must not contain NUL")
	}

	c.expectedLogName = get("APISHIELD_TELEMETRY_EXPECTED_LOG_NAME", defaultLogName)
	if !logNameRE.MatchString(c.expectedLogName) {
		return nil, errors.New("APISHIELD_TELEMETRY_EXPECTED_LOG_NAME must match [A-Za-z0-9._-]{1,128}")
	}

	ranges := []struct {
		key    string
		def    int
		lo, hi int
		dst    *int
	}{
		{"APISHIELD_TELEMETRY_QUEUE_CAPACITY", 10000, 100, 100000, &c.queueCapacity},
		{"APISHIELD_TELEMETRY_BATCH_MAX_ENTRIES", 1000, 1, 5000, &c.batchMaxEntries},
		{"APISHIELD_TELEMETRY_DB_RETRIES", 3, 0, 5, &c.dbRetries},
		{"APISHIELD_TELEMETRY_ROUTE_CACHE_SIZE", 10000, 100, 100000, &c.routeCacheSize},
	}
	for _, r := range ranges {
		if *r.dst, err = intIn(get(r.key, strconv.Itoa(r.def)), r.lo, r.hi); err != nil {
			return nil, fmt.Errorf("%s: %w", r.key, err)
		}
	}
	ms, err := intIn(get("APISHIELD_TELEMETRY_BATCH_MAX_WAIT_MS", "1000"), 100, 10000)
	if err != nil {
		return nil, fmt.Errorf("APISHIELD_TELEMETRY_BATCH_MAX_WAIT_MS: %w", err)
	}
	c.batchMaxWait = time.Duration(ms) * time.Millisecond

	lv, ok := logLevels[get("APISHIELD_TELEMETRY_LOG_LEVEL", "info")]
	if !ok {
		return nil, errors.New("APISHIELD_TELEMETRY_LOG_LEVEL must be debug, info, warn or error")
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

// startFields is the configuration as logged by the `start` event: never the
// password (§14.10.3).
func (c *config) startFields() map[string]any {
	return map[string]any{
		"als_socket":        c.alsSocket,
		"metrics_socket":    c.metricsSocket,
		"db_host":           c.dbHost,
		"db_port":           c.dbPort,
		"db_name":           c.dbName,
		"db_user":           c.dbUser,
		"expected_log_name": c.expectedLogName,
		"queue_capacity":    c.queueCapacity,
		"batch_max_entries": c.batchMaxEntries,
		"batch_max_wait_ms": c.batchMaxWait.Milliseconds(),
		"db_retries":        c.dbRetries,
		"route_cache_size":  c.routeCacheSize,
	}
}
