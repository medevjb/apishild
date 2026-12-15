package main

import (
	"bufio"
	"context"
	"encoding/json"
	"io"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	accesslogv3 "github.com/envoyproxy/go-control-plane/envoy/service/accesslog/v3"
	"google.golang.org/grpc"
	"google.golang.org/grpc/credentials/insecure"
)

func TestListenUnix(t *testing.T) {
	dir := shortDir(t)
	p := filepath.Join(dir, "als.sock")
	l, err := listenUnix(p)
	if err != nil {
		t.Fatal(err)
	}
	fi, err := os.Stat(p)
	if err != nil || fi.Mode()&os.ModeSocket == 0 || fi.Mode().Perm() != 0o666 {
		t.Fatalf("socket mode %v %v", fi.Mode(), err)
	}
	l.(*net.UnixListener).SetUnlinkOnClose(false)
	l.Close()
	l2, err := listenUnix(p)
	if err != nil {
		t.Fatalf("relisten over a stale socket: %v", err)
	}
	l2.Close()
	f := filepath.Join(dir, "file")
	if err := os.WriteFile(f, []byte("x"), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, err := listenUnix(f); err == nil {
		t.Fatal("listened over a regular file")
	}
	if _, err := os.Stat(f); err != nil {
		t.Fatal("regular file was removed")
	}
}

// unixHTTP is an HTTP client that dials the metrics socket.
func unixHTTP(sock string) *http.Client {
	return &http.Client{Timeout: 2 * time.Second, Transport: &http.Transport{
		DialContext: func(ctx context.Context, _, _ string) (net.Conn, error) {
			return (&net.Dialer{}).DialContext(ctx, "unix", sock)
		},
	}}
}

// The whole process end to end with a fake store: both sockets, health and
// the healthcheck CLI, an Envoy-like stream, metrics, the summary/start logs
// and graceful shutdown (§14.10). No TCP listener is opened.
func TestServeEndToEnd(t *testing.T) {
	dir := shortDir(t)
	als := filepath.Join(dir, "als.sock")
	met := filepath.Join(dir, "metrics.sock")
	lookup := env(map[string]string{
		"APISHIELD_TELEMETRY_ALS_SOCKET":        als,
		"APISHIELD_TELEMETRY_METRICS_SOCKET":    met,
		"APISHIELD_TELEMETRY_DB_NAME":           "apishield",
		"APISHIELD_TELEMETRY_DB_PASSWORD":       canary + "-dbpassword",
		"APISHIELD_TELEMETRY_BATCH_MAX_WAIT_MS": "100",
	})
	var stderr strings.Builder
	if code := healthcheck(lookup, &stderr); code != 1 {
		t.Fatalf("healthcheck with no server exited %d", code)
	}

	st := newFakeStore(t)
	logs := &syncBuffer{}
	deps := &serveDeps{store: st, stop: make(chan struct{})}
	rc := make(chan int, 1)
	go func() { rc <- serve(lookup, logs, deps) }()
	waitFor(t, "healthcheck SERVING", func() bool { return healthcheck(lookup, io.Discard) == 0 })

	conn, err := grpc.NewClient("unix://"+als, grpc.WithTransportCredentials(insecure.NewCredentials()))
	if err != nil {
		t.Fatal(err)
	}
	defer conn.Close()
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	stream, err := accesslogv3.NewAccessLogServiceClient(conn).StreamAccessLogs(ctx)
	if err != nil {
		t.Fatal(err)
	}
	if err := stream.Send(httpMsg(identifier(defaultLogName, "apishield-gateway-1"), entry(t, time.Now()), entry(t, time.Now()))); err != nil {
		t.Fatal(err)
	}
	waitFor(t, "rows committed", func() bool { rows, _, _ := st.totals(); return rows == 2 })

	resp, err := unixHTTP(met).Get("http://telemetry" + metricsPath)
	if err != nil {
		t.Fatal(err)
	}
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if resp.StatusCode != 200 || resp.Header.Get("Content-Type") != "text/plain; version=0.0.4" {
		t.Fatalf("metrics %d %q", resp.StatusCode, resp.Header.Get("Content-Type"))
	}
	for _, want := range []string{"apishield_telemetry_entries_received_total 2", "apishield_telemetry_entries_written_total 2",
		"apishield_telemetry_streams_active 1", "apishield_telemetry_queue_capacity 10000"} {
		if !strings.Contains(string(body), want) {
			t.Fatalf("metrics missing %q:\n%s", want, body)
		}
	}
	for path, want := range map[string]int{"/telemetry/metrics/": 404, "/metrics": 404, "/": 404, "/telemetry/metrics?x=1": 200} {
		r, err := unixHTTP(met).Get("http://telemetry" + path)
		if err != nil {
			t.Fatal(err)
		}
		r.Body.Close()
		if r.StatusCode != want {
			t.Fatalf("%s -> %d, want %d", path, r.StatusCode, want)
		}
	}
	r, err := unixHTTP(met).Post("http://telemetry"+metricsPath, "text/plain", strings.NewReader("x"))
	if err != nil {
		t.Fatal(err)
	}
	r.Body.Close()
	if r.StatusCode != 404 {
		t.Fatalf("POST metrics -> %d", r.StatusCode)
	}

	close(deps.stop)
	select {
	case code := <-rc:
		if code != 0 {
			t.Fatalf("serve exited %d", code)
		}
	case <-time.After(15 * time.Second):
		t.Fatal("serve did not stop")
	}
	if code := healthcheck(lookup, io.Discard); code != 1 {
		t.Fatal("healthcheck after shutdown must fail")
	}

	// Logs: JSON lines, a start event without the password, stream events.
	sc := bufio.NewScanner(strings.NewReader(logs.String()))
	msgs := map[string]bool{}
	for sc.Scan() {
		var m map[string]any
		if err := json.Unmarshal(sc.Bytes(), &m); err != nil {
			t.Fatalf("non-JSON log line %q", sc.Text())
		}
		msgs[m["msg"].(string)] = true
	}
	for _, want := range []string{"start", "stream_opened", "stream_closed", "shutting down", "summary"} {
		if !msgs[want] {
			t.Fatalf("missing %s event in %s", want, logs.String())
		}
	}
	if strings.Contains(logs.String(), canary) {
		t.Fatal("password or entry data in logs")
	}
}

func TestServeRefusesInvalidConfig(t *testing.T) {
	logs := &syncBuffer{}
	if rc := serve(env(map[string]string{"APISHIELD_TELEMETRY_DB_NAME": "apishield"}), logs, &serveDeps{store: newFakeStore(t)}); rc != 1 {
		t.Fatalf("started without a password (rc %d)", rc)
	}
	if !strings.Contains(logs.String(), "APISHIELD_TELEMETRY_DB_PASSWORD") {
		t.Fatalf("error does not name the variable: %s", logs.String())
	}
}
