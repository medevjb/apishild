package main

import (
	"io"
	"os"
	"path/filepath"
	"reflect"
	"testing"
	"time"
)

func env(m map[string]string) func(string) (string, bool) {
	return func(k string) (string, bool) { v, ok := m[k]; return v, ok }
}

func TestDefaults(t *testing.T) {
	p, err := buildPlan(env(nil), nil)
	if err != nil {
		t.Fatal(err)
	}
	want := []string{"/usr/local/bin/envoy", "--config-path", "/etc/apishield/envoy/bootstrap.json",
		"--service-node", "apishield-gateway-1", "--service-cluster", "apishield-gateway", "--log-level", "info"}
	if !reflect.DeepEqual(p.argv, want) {
		t.Fatalf("argv %q", p.argv)
	}
	wantFiles := []string{"/var/lib/apishield/envoy-config/cds.json", "/var/lib/apishield/envoy-config/rds.json",
		"/var/lib/apishield/envoy-config/jwt.json"}
	if !reflect.DeepEqual(p.waitFiles, wantFiles) || p.wait != 60*time.Second {
		t.Fatalf("wait %v %v", p.waitFiles, p.wait)
	}
}

func TestOverridesAndExtraArgs(t *testing.T) {
	p, err := buildPlan(env(map[string]string{
		"ENVOY_NODE_ID": "gw-2", "ENVOY_CLUSTER": "c.1", "ENVOY_LOG_LEVEL": "DEBUG",
		"ENVOY_WAIT_FOR_FILES": "", "ENVOY_WAIT_TIMEOUT_SECONDS": "0",
	}), []string{"--mode", "validate"})
	if err != nil {
		t.Fatal(err)
	}
	want := []string{"/usr/local/bin/envoy", "--config-path", "/etc/apishield/envoy/bootstrap.json",
		"--service-node", "gw-2", "--service-cluster", "c.1", "--log-level", "debug", "--mode", "validate"}
	if !reflect.DeepEqual(p.argv, want) {
		t.Fatalf("argv %q", p.argv)
	}
	if len(p.waitFiles) != 0 || p.wait != 0 {
		t.Fatalf("explicit empty ENVOY_WAIT_FOR_FILES must disable waiting: %v %v", p.waitFiles, p.wait)
	}
}

func TestEmptyValuesFallBackToDefaults(t *testing.T) {
	p, err := buildPlan(env(map[string]string{"ENVOY_NODE_ID": "", "ENVOY_LOG_LEVEL": ""}), nil)
	if err != nil {
		t.Fatal(err)
	}
	if p.argv[4] != defaultNodeID || p.argv[8] != defaultLogLevel {
		t.Fatalf("argv %q", p.argv)
	}
}

func TestRejectsInvalid(t *testing.T) {
	for _, m := range []map[string]string{
		{"ENVOY_NODE_ID": "bad id"},
		{"ENVOY_NODE_ID": "-leading"},
		{"ENVOY_CLUSTER": "a/b"},
		{"ENVOY_LOG_LEVEL": "verbose"},
		{"ENVOY_WAIT_TIMEOUT_SECONDS": "-1"},
		{"ENVOY_WAIT_TIMEOUT_SECONDS": "9999"},
		{"ENVOY_WAIT_TIMEOUT_SECONDS": "abc"},
		{"ENVOY_BIN": "envoy"},
		{"ENVOY_BOOTSTRAP": "bootstrap.json"},
	} {
		if _, err := buildPlan(env(m), nil); err == nil {
			t.Errorf("%v: expected error", m)
		}
	}
}

func TestWaitForFiles(t *testing.T) {
	dir := t.TempDir()
	a, b := filepath.Join(dir, "cds.json"), filepath.Join(dir, "rds.json")
	if err := waitForFiles([]string{a, b}, 0, time.Millisecond, io.Discard); err == nil {
		t.Fatal("expected error for missing files with zero wait")
	}
	go func() {
		time.Sleep(30 * time.Millisecond)
		_ = os.WriteFile(a, []byte("{}"), 0o644)
		_ = os.WriteFile(b, []byte("{}"), 0o644)
	}()
	if err := waitForFiles([]string{a, b}, 2*time.Second, 5*time.Millisecond, io.Discard); err != nil {
		t.Fatal(err)
	}
}
