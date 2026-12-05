// Command upstream is the APIShield sample upstream (docs/LOCAL_STARTUP.md §2.2).
// One stdlib-only binary; UPSTREAM_MODE selects rest | graphql | webhook.
//
// Environment:
//
//	UPSTREAM_MODE      rest | graphql | webhook (required)
//	UPSTREAM_INSTANCE  label echoed in every response (default: the mode)
//	UPSTREAM_ADDR      listen address (default :8080)
//
// Every response carries the instance and mode, in the JSON body (graphql: in
// "extensions") and in the X-Upstream-Instance / X-Upstream-Mode headers.
// Request bodies are capped at 1 MiB. SIGTERM/SIGINT trigger a graceful
// shutdown (in-flight requests get up to 10 s).
package main

import (
	"context"
	"errors"
	"fmt"
	"log"
	"net"
	"net/http"
	"os"
	"os/signal"
	"regexp"
	"syscall"
	"time"
)

const (
	maxBodyBytes    = 1 << 20
	shutdownTimeout = 10 * time.Second
)

var instanceRE = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._-]{0,62}$`)

type config struct {
	mode     string
	instance string
	addr     string
}

func loadConfig(getenv func(string) string) (config, error) {
	c := config{mode: getenv("UPSTREAM_MODE"), instance: getenv("UPSTREAM_INSTANCE"), addr: getenv("UPSTREAM_ADDR")}
	switch c.mode {
	case "rest", "graphql", "webhook":
	default:
		return c, fmt.Errorf("UPSTREAM_MODE must be rest, graphql or webhook, got %q", c.mode)
	}
	if c.instance == "" {
		c.instance = c.mode
	}
	if !instanceRE.MatchString(c.instance) {
		return c, fmt.Errorf("invalid UPSTREAM_INSTANCE %q", c.instance)
	}
	if c.addr == "" {
		c.addr = ":8080"
	}
	if _, _, err := net.SplitHostPort(c.addr); err != nil {
		return c, fmt.Errorf("invalid UPSTREAM_ADDR %q: %v", c.addr, err)
	}
	return c, nil
}

func newServer(c config) *http.Server {
	return &http.Server{
		Addr:              c.addr,
		Handler:           newHandler(c),
		ReadHeaderTimeout: 5 * time.Second,
		ReadTimeout:       30 * time.Second,
		WriteTimeout:      30 * time.Second, // > maxDelay
		IdleTimeout:       60 * time.Second,
		MaxHeaderBytes:    64 << 10,
	}
}

func main() {
	log.SetFlags(0)
	log.SetPrefix("upstream: ")
	c, err := loadConfig(os.Getenv)
	if err != nil {
		log.Print(err)
		os.Exit(2)
	}
	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGTERM, syscall.SIGINT)
	defer stop()

	srv := newServer(c)
	errc := make(chan error, 1)
	go func() { errc <- srv.ListenAndServe() }()
	log.Printf("mode=%s instance=%s listening on %s", c.mode, c.instance, c.addr)

	select {
	case err := <-errc:
		log.Print(err)
		os.Exit(1)
	case <-ctx.Done():
	}
	log.Print("shutting down")
	sctx, cancel := context.WithTimeout(context.Background(), shutdownTimeout)
	defer cancel()
	if err := srv.Shutdown(sctx); err != nil {
		log.Printf("shutdown: %v", err)
		os.Exit(1)
	}
	if err := <-errc; err != nil && !errors.Is(err, http.ErrServerClosed) {
		log.Print(err)
		os.Exit(1)
	}
}
