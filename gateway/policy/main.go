// Command apishield-policy is the APIShield policy service: an Envoy
// ext_authz gRPC server (envoy.service.auth.v3.Authorization) on a unix
// socket, deciding API key, webhook signature and rate-limit checks from Redis
// (GATEWAY_CONTRACT §13.5-§13.9, §16; ADR-0016, ADR-0019).
//
// Usage:
//
//	apishield-policy              serve (configuration from the environment)
//	apishield-policy healthcheck  Health/Check{service:""} over the socket, 1 s
//	                              deadline; exit 0 iff SERVING, else 1
//
// There is no TCP listener of any kind (no gRPC port, metrics or pprof).
package main

import (
	"context"
	"errors"
	"fmt"
	"io"
	"net"
	"os"
	"os/signal"
	"syscall"
	"time"

	authv3 "github.com/envoyproxy/go-control-plane/envoy/service/auth/v3"
	"google.golang.org/grpc"
	"google.golang.org/grpc/credentials/insecure"
	"google.golang.org/grpc/health"
	healthpb "google.golang.org/grpc/health/grpc_health_v1"
)

const drainTimeout = 5 * time.Second

// maxRecvMsgSize: a webhook route buffers up to 4 MiB of body into the Check
// (max_body_bytes ≤ 4194304), plus headers and context (GATEWAY_CONTRACT §16.1).
const maxRecvMsgSize = 4259840 // 4 MiB + 64 KiB

func newGRPCServer() *grpc.Server {
	return grpc.NewServer(grpc.MaxRecvMsgSize(maxRecvMsgSize))
}

func main() {
	if len(os.Args) > 1 {
		switch os.Args[1] {
		case "healthcheck":
			os.Exit(healthcheck(os.LookupEnv, os.Stderr))
		default:
			fmt.Fprintln(os.Stderr, "usage: apishield-policy [healthcheck]")
			os.Exit(2)
		}
	}
	os.Exit(serve(os.LookupEnv, os.Stdout))
}

func healthcheck(lookup func(string) (string, bool), stderr io.Writer) int {
	sock, err := socketPath(lookup)
	if err != nil {
		fmt.Fprintln(stderr, "apishield-policy healthcheck:", err)
		return 1
	}
	conn, err := grpc.NewClient("unix://"+sock, grpc.WithTransportCredentials(insecure.NewCredentials()))
	if err != nil {
		fmt.Fprintln(stderr, "apishield-policy healthcheck:", err)
		return 1
	}
	defer conn.Close()
	ctx, cancel := context.WithTimeout(context.Background(), time.Second)
	defer cancel()
	resp, err := healthpb.NewHealthClient(conn).Check(ctx, &healthpb.HealthCheckRequest{Service: ""})
	if err != nil {
		fmt.Fprintln(stderr, "apishield-policy healthcheck:", err)
		return 1
	}
	if resp.GetStatus() != healthpb.HealthCheckResponse_SERVING {
		fmt.Fprintln(stderr, "apishield-policy healthcheck: status", resp.GetStatus().String())
		return 1
	}
	return 0
}

// listenUnix removes a stale socket (only if the path is a socket), listens,
// and makes the socket 0666 (access is restricted by the volume, §13.1).
func listenUnix(path string) (net.Listener, error) {
	if fi, err := os.Lstat(path); err == nil {
		if fi.Mode()&os.ModeSocket == 0 {
			return nil, fmt.Errorf("%s exists and is not a socket; refusing to remove it", path)
		}
		if err := os.Remove(path); err != nil {
			return nil, err
		}
	} else if !errors.Is(err, os.ErrNotExist) {
		return nil, err
	}
	l, err := net.Listen("unix", path)
	if err != nil {
		return nil, err
	}
	if err := os.Chmod(path, 0o666); err != nil {
		l.Close()
		return nil, err
	}
	return l, nil
}

func serve(lookup func(string) (string, bool), stdout io.Writer) int {
	log := &logger{w: stdout, level: levelInfo, now: time.Now}
	cfg, err := loadConfig(lookup)
	if err != nil {
		log.msg(levelError, "invalid configuration", err)
		return 1
	}
	log.level = cfg.logLevel

	rdb := newRedisClient(cfg)
	defer rdb.Close()

	l, err := listenUnix(cfg.socket)
	if err != nil {
		log.msg(levelError, "listen failed", err)
		return 1
	}

	srv := newGRPCServer()
	authv3.RegisterAuthorizationServer(srv, &authorizer{
		store:        newRedisStore(rdb),
		pepper:       cfg.pepper,
		webhookKey:   cfg.webhookKey,
		redisTimeout: cfg.redisTimeout,
		now:          time.Now,
		log:          log,
	})
	hs := health.NewServer()
	healthpb.RegisterHealthServer(srv, hs)
	// SERVING once the listener is up and the configuration is valid. Health
	// does not depend on Redis (ADR-0016 §20).
	hs.SetServingStatus("", healthpb.HealthCheckResponse_SERVING)

	sig := make(chan os.Signal, 1)
	signal.Notify(sig, syscall.SIGTERM, syscall.SIGINT)
	errc := make(chan error, 1)
	go func() { errc <- srv.Serve(l) }()
	log.msg(levelInfo, "listening on unix socket", nil)

	select {
	case err := <-errc:
		log.msg(levelError, "server stopped", err)
		return 1
	case <-sig:
	}
	log.msg(levelInfo, "shutting down", nil)
	hs.Shutdown() // NOT_SERVING
	done := make(chan struct{})
	go func() { srv.GracefulStop(); close(done) }()
	select {
	case <-done:
	case <-time.After(drainTimeout):
		srv.Stop()
	}
	return 0
}
