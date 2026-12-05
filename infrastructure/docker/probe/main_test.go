package main

import (
	"bytes"
	"context"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

func runCapture(t *testing.T, ctx context.Context, args ...string) (int, string, string) {
	t.Helper()
	var out, errb bytes.Buffer
	code := run(ctx, args, &out, &errb)
	return code, out.String(), errb.String()
}

func TestUsageErrors(t *testing.T) {
	cases := [][]string{
		{},
		{"nope"},
		{"http"},
		{"http", "--url", "ftp://x/"},
		{"http", "--url", "/relative"},
		{"http", "--url", "http://x/", "--expect-status", "42"},
		{"http", "--url", "http://x/", "--header", "novalue"},
		{"http", "--url", "http://x/", "extra"},
		{"tcp"},
		{"tcp", "--addr", "no-port"},
		{"idle", "x"},
	}
	for _, args := range cases {
		if code, _, _ := runCapture(t, context.Background(), args...); code != exitUsage {
			t.Errorf("args %v: exit %d, want %d", args, code, exitUsage)
		}
	}
}

func TestHTTPStatusMatchAndMismatch(t *testing.T) {
	var gotHost, gotHeader string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		gotHost, gotHeader = r.Host, r.Header.Get("X-Test")
		if r.URL.Path == "/ready" {
			w.WriteHeader(http.StatusOK)
			return
		}
		w.WriteHeader(http.StatusServiceUnavailable)
	}))
	defer srv.Close()

	code, out, _ := runCapture(t, context.Background(), "http", "--url", srv.URL+"/ready",
		"--header", "Host: example.localhost", "--header", "X-Test: 1")
	if code != exitOK || !strings.Contains(out, "ok 200") {
		t.Fatalf("exit %d out %q", code, out)
	}
	if gotHost != "example.localhost" || gotHeader != "1" {
		t.Fatalf("host %q header %q", gotHost, gotHeader)
	}

	if code, _, errs := runCapture(t, context.Background(), "http", "--url", srv.URL+"/other"); code != exitFail || !strings.Contains(errs, "503") {
		t.Fatalf("exit %d stderr %q", code, errs)
	}
	if code, _, _ := runCapture(t, context.Background(), "http", "--url", srv.URL+"/other", "--expect-status", "503"); code != exitOK {
		t.Fatalf("expected 503 match, exit %d", code)
	}
}

func TestHTTPDoesNotFollowRedirects(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		http.Redirect(w, r, "/elsewhere", http.StatusFound)
	}))
	defer srv.Close()
	if code, _, _ := runCapture(t, context.Background(), "http", "--url", srv.URL, "--expect-status", "302"); code != exitOK {
		t.Fatalf("exit %d", code)
	}
}

func TestHTTPTimeout(t *testing.T) {
	block := make(chan struct{})
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		select {
		case <-block:
		case <-r.Context().Done():
		}
	}))
	defer srv.Close()
	defer close(block)
	start := time.Now()
	code, _, _ := runCapture(t, context.Background(), "http", "--url", srv.URL, "--timeout", "200ms")
	if code != exitFail {
		t.Fatalf("exit %d", code)
	}
	if time.Since(start) > 2*time.Second {
		t.Fatal("timeout not honoured")
	}
}

func TestHTTPUnixSocket(t *testing.T) {
	// Short path: unix socket paths are limited to ~104 bytes on macOS.
	dir, err := os.MkdirTemp("", "probe")
	if err != nil {
		t.Fatal(err)
	}
	defer os.RemoveAll(dir)
	sock := filepath.Join(dir, "a.sock")
	ln, err := net.Listen("unix", sock)
	if err != nil {
		t.Fatal(err)
	}
	srv := &http.Server{Handler: http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/ready" && r.Host == "envoy" {
			_, _ = w.Write([]byte("LIVE\n"))
			return
		}
		http.NotFound(w, r)
	})}
	go func() { _ = srv.Serve(ln) }()
	defer srv.Close()

	if code, _, errs := runCapture(t, context.Background(), "http", "--unix-socket", sock, "--url", "http://envoy/ready"); code != exitOK {
		t.Fatalf("exit %d stderr %q", code, errs)
	}
	if code, _, _ := runCapture(t, context.Background(), "http", "--unix-socket", filepath.Join(dir, "missing.sock"), "--url", "http://envoy/ready"); code != exitFail {
		t.Fatalf("missing socket: exit %d", code)
	}
}

func TestTCP(t *testing.T) {
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	addr := ln.Addr().String()
	go func() {
		for {
			c, err := ln.Accept()
			if err != nil {
				return
			}
			c.Close()
		}
	}()
	if code, _, _ := runCapture(t, context.Background(), "tcp", "--addr", addr); code != exitOK {
		t.Fatalf("exit %d", code)
	}
	ln.Close()
	if code, _, _ := runCapture(t, context.Background(), "tcp", "--addr", addr, "--timeout", "500ms"); code != exitFail {
		t.Fatalf("closed port: exit %d", code)
	}
}

func TestIdleReturnsOnCancel(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan int, 1)
	go func() {
		code, _, _ := runCapture(t, ctx, "idle")
		done <- code
	}()
	select {
	case <-done:
		t.Fatal("idle returned before cancel")
	case <-time.After(50 * time.Millisecond):
	}
	cancel()
	select {
	case code := <-done:
		if code != exitOK {
			t.Fatalf("exit %d", code)
		}
	case <-time.After(2 * time.Second):
		t.Fatal("idle did not return after cancel")
	}
}
