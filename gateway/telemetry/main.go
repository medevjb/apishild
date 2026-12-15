// Command apishield-telemetry is the APIShield telemetry receiver: an Envoy
// gRPC Access Log Service server (envoy.service.accesslog.v3) on a unix
// socket that maps each HTTP access-log entry to an allow-listed
// request_logs row and writes batches to Postgres with COPY plus metric
// upserts, one transaction per batch (GATEWAY_CONTRACT §14, ADR-0017).
//
// Usage:
//
//	apishield-telemetry              serve (configuration from the environment)
//	apishield-telemetry healthcheck  Health/Check{service:""} over the ALS
//	                                 socket, 1 s deadline; exit 0 iff SERVING
//
// There is no TCP listener of any kind: gRPC on als.sock, Prometheus text on
// metrics.sock (reached only through Envoy's observability listener).
package main

import (
	"context"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"os"
	"os/signal"
	"syscall"
	"time"

	accesslogv3 "github.com/envoyproxy/go-control-plane/envoy/service/accesslog/v3"
	"google.golang.org/grpc"
	"google.golang.org/grpc/credentials/insecure"
	"google.golang.org/grpc/health"
	healthpb "google.golang.org/grpc/health/grpc_health_v1"
)

const (
	maxRecvMsgSize       = 4 << 20
	maxConcurrentStreams = 64
	summaryEvery         = 60 * time.Second
	stopTimeout          = 3 * time.Second
)

func main() {
	if len(os.Args) > 1 {
		switch os.Args[1] {
		case "healthcheck":
			os.Exit(healthcheck(os.LookupEnv, os.Stderr))
		default:
			fmt.Fprintln(os.Stderr, "usage: apishield-telemetry [healthcheck]")
			os.Exit(2)
		}
	}
	os.Exit(serve(os.LookupEnv, os.Stdout, nil))
}

func healthcheck(lookup func(string) (string, bool), stderr io.Writer) int {
	sock, err := alsSocketPath(lookup)
	if err != nil {
		fmt.Fprintln(stderr, "apishield-telemetry healthcheck:", err)
		return 1
	}
	conn, err := grpc.NewClient("unix://"+sock, grpc.WithTransportCredentials(insecure.NewCredentials()))
	if err != nil {
		fmt.Fprintln(stderr, "apishield-telemetry healthcheck:", err)
		return 1
	}
	defer conn.Close()
	ctx, cancel := context.WithTimeout(context.Background(), time.Second)
	defer cancel()
	resp, err := healthpb.NewHealthClient(conn).Check(ctx, &healthpb.HealthCheckRequest{Service: ""})
	if err != nil {
		fmt.Fprintln(stderr, "apishield-telemetry healthcheck:", err)
		return 1
	}
	if resp.GetStatus() != healthpb.HealthCheckResponse_SERVING {
		fmt.Fprintln(stderr, "apishield-telemetry healthcheck: status", resp.GetStatus().String())
		return 1
	}
	return 0
}

// listenUnix removes a stale socket (only if the path is a socket), listens,
// and makes the socket 0666 (access is restricted by the volume, §14.1).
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

// serve runs the receiver until SIGTERM/SIGINT (or until deps.stop is closed,
// in tests). deps.store replaces Postgres in tests; nil deps means production.
func serve(lookup func(string) (string, bool), stdout io.Writer, deps *serveDeps) int {
	log := &logger{w: stdout, level: levelInfo, now: time.Now}
	cfg, err := loadConfig(lookup)
	if err != nil {
		log.event(levelError, "invalid configuration", map[string]any{"error": err.Error()})
		return 1
	}
	log.level = cfg.logLevel
	if deps == nil {
		deps = &serveDeps{}
	}

	var st store
	if deps.store != nil {
		st = deps.store
	} else {
		pg, err := newPGStore(context.Background(), cfg)
		if err != nil {
			log.event(levelError, "database setup failed", map[string]any{"error": err.Error()})
			return 1
		}
		defer pg.close()
		st = pg
	}

	alsL, err := listenUnix(cfg.alsSocket)
	if err != nil {
		log.event(levelError, "listen failed", map[string]any{"socket": "als", "error": err.Error()})
		return 1
	}
	metL, err := listenUnix(cfg.metricsSocket)
	if err != nil {
		alsL.Close()
		log.event(levelError, "listen failed", map[string]any{"socket": "metrics", "error": err.Error()})
		return 1
	}

	cnt := &counters{}
	pipe := newPipeline(cfg, st, cnt, log, time.Now)
	shutdown := make(chan struct{})

	srv := grpc.NewServer(grpc.MaxRecvMsgSize(maxRecvMsgSize), grpc.MaxConcurrentStreams(maxConcurrentStreams))
	accesslogv3.RegisterAccessLogServiceServer(srv, &alsServer{
		logName:  cfg.expectedLogName,
		cnt:      cnt,
		pipe:     pipe,
		log:      log,
		now:      time.Now,
		shutdown: shutdown,
	})
	hs := health.NewServer()
	healthpb.RegisterHealthServer(srv, hs)

	msrv := &http.Server{
		Handler:           &metricsHandler{cnt: cnt, queue: func() int { return len(pipe.queue) }, capacity: cfg.queueCapacity},
		ReadHeaderTimeout: 5 * time.Second,
		ReadTimeout:       5 * time.Second,
		WriteTimeout:      5 * time.Second,
		MaxHeaderBytes:    16 << 10,
	}

	stopWriter := make(chan struct{})
	writerDone := make(chan struct{})
	go func() { pipe.run(stopWriter); close(writerDone) }()

	errc := make(chan error, 2)
	go func() { errc <- srv.Serve(alsL) }()
	go func() {
		if err := msrv.Serve(metL); err != nil && !errors.Is(err, http.ErrServerClosed) {
			errc <- err
		}
	}()
	// SERVING once both sockets listen and the configuration is valid. Health
	// does not depend on Postgres (§14.10.2).
	hs.SetServingStatus("", healthpb.HealthCheckResponse_SERVING)
	log.event(levelInfo, "start", cfg.startFields())

	sig := make(chan os.Signal, 1)
	signal.Notify(sig, syscall.SIGTERM, syscall.SIGINT)
	defer signal.Stop(sig)
	summary := time.NewTicker(summaryEvery)
	defer summary.Stop()

	rc := 0
loop:
	for {
		select {
		case err := <-errc:
			log.event(levelError, "server stopped", map[string]any{"error": err.Error()})
			rc = 1
			break loop
		case <-sig:
			break loop
		case <-deps.stop:
			break loop
		case <-summary.C:
			log.event(levelInfo, "summary", cnt.snapshot().fields())
		}
	}

	// Shutdown (§14.5 step 7): NOT_SERVING, end open streams with OK, stop
	// accepting, drain the queue for up to 5 s, final commit, exit.
	log.event(levelInfo, "shutting down", nil)
	hs.Shutdown()
	close(shutdown)
	stopped := make(chan struct{})
	go func() { srv.GracefulStop(); close(stopped) }()
	select {
	case <-stopped:
	case <-time.After(stopTimeout):
		srv.Stop()
	}
	sctx, cancel := context.WithTimeout(context.Background(), time.Second)
	_ = msrv.Shutdown(sctx)
	cancel()
	close(stopWriter)
	<-writerDone
	log.event(levelInfo, "summary", cnt.snapshot().fields())
	return rc
}

// serveDeps lets tests inject a store and a stop channel.
type serveDeps struct {
	store store
	stop  chan struct{}
}
