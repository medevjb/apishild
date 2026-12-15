package main

import (
	"net/url"
	"strings"
	"testing"
	"time"
)

func baseEnv() map[string]string {
	return map[string]string{
		"APISHIELD_TELEMETRY_DB_NAME":     "apishield",
		"APISHIELD_TELEMETRY_DB_PASSWORD": "p@ss:/word?#" + canary,
	}
}

func TestConfigDefaults(t *testing.T) {
	c, err := loadConfig(env(baseEnv()))
	if err != nil {
		t.Fatal(err)
	}
	if c.alsSocket != defaultALSSocket || c.metricsSocket != defaultMetricsSocket || c.dbHost != "postgres" || c.dbPort != 5432 ||
		c.dbUser != "apishield_telemetry" || c.expectedLogName != "apishield_http" || c.queueCapacity != 10000 ||
		c.batchMaxEntries != 1000 || c.batchMaxWait != time.Second || c.dbRetries != 3 || c.routeCacheSize != 10000 ||
		c.logLevel != levelInfo {
		t.Fatalf("defaults %+v", c)
	}
	for k, v := range c.startFields() {
		if strings.Contains(strings.ToLower(k), "password") || strings.Contains(toString(v), canary) {
			t.Fatalf("start event leaks the password via %s", k)
		}
	}
}

func toString(v any) string {
	if s, ok := v.(string); ok {
		return s
	}
	return ""
}

// Every invalid value refuses to start; errors never echo the password.
func TestConfigRejectsInvalid(t *testing.T) {
	bad := map[string]string{
		"APISHIELD_TELEMETRY_ALS_SOCKET":        "relative.sock",
		"APISHIELD_TELEMETRY_METRICS_SOCKET":    "/" + strings.Repeat("m", 120),
		"APISHIELD_TELEMETRY_DB_HOST":           "bad host",
		"APISHIELD_TELEMETRY_DB_PORT":           "0",
		"APISHIELD_TELEMETRY_DB_USER":           "user;drop",
		"APISHIELD_TELEMETRY_EXPECTED_LOG_NAME": "bad name",
		"APISHIELD_TELEMETRY_QUEUE_CAPACITY":    "99",
		"APISHIELD_TELEMETRY_BATCH_MAX_ENTRIES": "5001",
		"APISHIELD_TELEMETRY_BATCH_MAX_WAIT_MS": "99",
		"APISHIELD_TELEMETRY_DB_RETRIES":        "6",
		"APISHIELD_TELEMETRY_ROUTE_CACHE_SIZE":  "100001",
		"APISHIELD_TELEMETRY_LOG_LEVEL":         "trace",
	}
	for k, v := range bad {
		e := baseEnv()
		e[k] = v
		_, err := loadConfig(env(e))
		if err == nil {
			t.Fatalf("%s=%q accepted", k, v)
		}
		if strings.Contains(err.Error(), canary) {
			t.Fatalf("%s error echoes the password", k)
		}
	}
	for _, k := range []string{"APISHIELD_TELEMETRY_DB_NAME", "APISHIELD_TELEMETRY_DB_PASSWORD"} {
		e := baseEnv()
		delete(e, k)
		if _, err := loadConfig(env(e)); err == nil || !strings.Contains(err.Error(), k) {
			t.Fatalf("missing %s: %v", k, err)
		}
	}
	e := baseEnv()
	e["APISHIELD_TELEMETRY_METRICS_SOCKET"] = defaultALSSocket
	if _, err := loadConfig(env(e)); err == nil {
		t.Fatal("identical socket paths accepted")
	}
	for _, v := range []string{"010", "+5", " 5", "5.0"} {
		e := baseEnv()
		e["APISHIELD_TELEMETRY_DB_RETRIES"] = v
		if _, err := loadConfig(env(e)); err == nil {
			t.Fatalf("non-canonical integer %q accepted", v)
		}
	}
}

func TestConfigRanges(t *testing.T) {
	e := baseEnv()
	e["APISHIELD_TELEMETRY_QUEUE_CAPACITY"] = "100"
	e["APISHIELD_TELEMETRY_BATCH_MAX_ENTRIES"] = "5000"
	e["APISHIELD_TELEMETRY_BATCH_MAX_WAIT_MS"] = "10000"
	e["APISHIELD_TELEMETRY_DB_RETRIES"] = "0"
	e["APISHIELD_TELEMETRY_LOG_LEVEL"] = "debug"
	e["APISHIELD_TELEMETRY_DB_HOST"] = "10.0.0.5"
	c, err := loadConfig(env(e))
	if err != nil {
		t.Fatal(err)
	}
	if c.queueCapacity != 100 || c.batchMaxEntries != 5000 || c.batchMaxWait != 10*time.Second || c.dbRetries != 0 || c.logLevel != levelDebug {
		t.Fatalf("%+v", c)
	}
}

// The DSN escapes the password and pins the contract connection settings.
func TestDSN(t *testing.T) {
	c, err := loadConfig(env(baseEnv()))
	if err != nil {
		t.Fatal(err)
	}
	u, err := url.Parse(dsn(c))
	if err != nil {
		t.Fatal(err)
	}
	pw, _ := u.User.Password()
	if pw != "p@ss:/word?#"+canary || u.User.Username() != "apishield_telemetry" || u.Host != "postgres:5432" || u.Path != "/apishield" {
		t.Fatalf("dsn fields %v", u.Redacted())
	}
	q := u.Query()
	if q.Get("sslmode") != "disable" || q.Get("application_name") != "apishield-telemetry" || q.Get("connect_timeout") != "2" {
		t.Fatalf("dsn query %v", q)
	}
}
