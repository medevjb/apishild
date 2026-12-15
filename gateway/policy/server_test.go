package main

import (
	"bytes"
	"context"
	"net"
	"os"
	"path/filepath"
	"testing"
	"time"

	authv3 "github.com/envoyproxy/go-control-plane/envoy/service/auth/v3"
	"google.golang.org/grpc"
	"google.golang.org/grpc/codes"
	"google.golang.org/grpc/credentials/insecure"
	"google.golang.org/grpc/health"
	healthpb "google.golang.org/grpc/health/grpc_health_v1"
	"google.golang.org/grpc/status"
)

// shortDir returns a short temp dir (unix socket paths are limited to 108 bytes).
func shortDir(t *testing.T) string {
	d, err := os.MkdirTemp("/tmp", "ps")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { os.RemoveAll(d) })
	return d
}

func TestListenUnix(t *testing.T) {
	dir := shortDir(t)
	p := filepath.Join(dir, "policy.sock")
	l, err := listenUnix(p)
	if err != nil {
		t.Fatal(err)
	}
	fi, err := os.Stat(p)
	if err != nil || fi.Mode()&os.ModeSocket == 0 || fi.Mode().Perm() != 0o666 {
		t.Fatalf("socket mode %v %v", fi.Mode(), err)
	}
	// A stale socket left behind by a crash: close without unlinking.
	l.(*net.UnixListener).SetUnlinkOnClose(false)
	l.Close()
	if _, err := os.Lstat(p); err != nil {
		t.Fatal("stale socket file not left behind")
	}
	l2, err := listenUnix(p)
	if err != nil {
		t.Fatalf("relisten over existing path: %v", err)
	}
	l2.Close()
	// A regular file is never removed.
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

// End to end over a real unix socket: Envoy's view of the service, plus the
// healthcheck CLI mode (PS-07).
func TestGRPCOverUnixSocketAndHealthcheck(t *testing.T) {
	dir := shortDir(t)
	p := filepath.Join(dir, "policy.sock")
	lookup := env(map[string]string{"APISHIELD_POLICY_SOCKET": p})

	var stderr bytes.Buffer
	if code := healthcheck(lookup, &stderr); code != 1 {
		t.Fatalf("healthcheck with no server exited %d", code)
	}

	l, err := listenUnix(p)
	if err != nil {
		t.Fatal(err)
	}
	srv := newGRPCServer()
	var logs bytes.Buffer
	authv3.RegisterAuthorizationServer(srv, newTestAuthorizer(storeWithValidRecord(t), &logs))
	hs := health.NewServer()
	healthpb.RegisterHealthServer(srv, hs)
	hs.SetServingStatus("", healthpb.HealthCheckResponse_SERVING)
	go func() { _ = srv.Serve(l) }()
	defer srv.Stop()

	conn, err := grpc.NewClient("unix://"+p, grpc.WithTransportCredentials(insecure.NewCredentials()))
	if err != nil {
		t.Fatal(err)
	}
	defer conn.Close()
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	resp, err := authv3.NewAuthorizationClient(conn).Check(ctx, checkReq(ctxAPIKey(), key()...))
	if err != nil {
		t.Fatal(err)
	}
	if httpStatus(t, resp) != 200 || resp.GetOkResponse().GetHeaders()[0].GetHeader().GetValue() != tConsumer {
		t.Fatalf("allow over the wire: %v", resp)
	}
	resp, err = authv3.NewAuthorizationClient(conn).Check(ctx, checkReq(ctxAPIKey()))
	if err != nil || httpStatus(t, resp) != 401 {
		t.Fatalf("deny over the wire: %v %v", resp, err)
	}

	if code := healthcheck(lookup, &stderr); code != 0 {
		t.Fatalf("healthcheck SERVING exited %d: %s", code, stderr.String())
	}
	hs.Shutdown()
	if code := healthcheck(lookup, &stderr); code != 1 {
		t.Fatalf("healthcheck NOT_SERVING exited %d", code)
	}
}

// §16.1: the server accepts a Check carrying a 4 MiB raw_body (the largest
// max_body_bytes) and refuses one above MaxRecvMsgSize = 4 259 840.
func TestGRPCMaxRecvMsgSize(t *testing.T) {
	dir := shortDir(t)
	p := filepath.Join(dir, "policy.sock")
	l, err := listenUnix(p)
	if err != nil {
		t.Fatal(err)
	}
	srv := newGRPCServer()
	var logs bytes.Buffer
	authv3.RegisterAuthorizationServer(srv, newTestAuthorizer(newFakeStore(), &logs))
	go func() { _ = srv.Serve(l) }()
	defer srv.Stop()
	conn, err := grpc.NewClient("unix://"+p, grpc.WithTransportCredentials(insecure.NewCredentials()))
	if err != nil {
		t.Fatal(err)
	}
	defer conn.Close()
	ctx, cancel := context.WithTimeout(context.Background(), 20*time.Second)
	defer cancel()
	c := authv3.NewAuthorizationClient(conn)
	req := checkReq(ctxWebhook(providerGitHub, "none"), withBody(make([]byte, 4194304)))
	resp, err := c.Check(ctx, req)
	if err != nil || httpStatus(t, resp) != 401 {
		t.Fatalf("4 MiB raw_body: %v %v", resp, err)
	}
	if lastDecision(t, &logs).Reason != "wh_signature_missing" {
		t.Fatalf("decision %+v", lastDecision(t, &logs))
	}
	_, err = c.Check(ctx, checkReq(ctxWebhook(providerGitHub, "none"), withBody(make([]byte, maxRecvMsgSize))))
	if status.Code(err) != codes.ResourceExhausted {
		t.Fatalf("message above MaxRecvMsgSize: %v (want ResourceExhausted)", err)
	}
}
