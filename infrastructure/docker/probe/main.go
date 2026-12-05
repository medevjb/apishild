// Command apishield-probe is a tiny, static, stdlib-only health probe for images
// that have no shell or curl (scratch Go images, distroless Envoy).
//
// Usage:
//
//	apishield-probe http --url URL [--expect-status N] [--unix-socket PATH]
//	                     [--timeout D] [--method M] [--header 'Name: value']...
//	apishield-probe tcp  --addr HOST:PORT [--timeout D]
//	apishield-probe idle
//
// Exit codes: 0 success, 1 check failed, 2 usage error.
//
// The http check never follows redirects, ignores proxy environment variables,
// and reads at most 64 KiB of the response body. With --unix-socket the URL's
// host is only used for the Host header; the connection goes to the socket
// (this is how the Envoy healthcheck reaches the admin /ready endpoint).
package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"os"
	"os/signal"
	"strings"
	"syscall"
	"time"
)

const (
	exitOK    = 0
	exitFail  = 1
	exitUsage = 2

	maxBodyRead = 64 << 10
)

func main() {
	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGTERM, syscall.SIGINT)
	code := run(ctx, os.Args[1:], os.Stdout, os.Stderr)
	stop()
	os.Exit(code)
}

func usage(w io.Writer) {
	fmt.Fprint(w, `usage:
  apishield-probe http --url URL [--expect-status N] [--unix-socket PATH] [--timeout D] [--method M] [--header 'Name: value']...
  apishield-probe tcp  --addr HOST:PORT [--timeout D]
  apishield-probe idle
`)
}

func run(ctx context.Context, args []string, stdout, stderr io.Writer) int {
	if len(args) == 0 {
		usage(stderr)
		return exitUsage
	}
	switch args[0] {
	case "http":
		return runHTTP(ctx, args[1:], stdout, stderr)
	case "tcp":
		return runTCP(ctx, args[1:], stdout, stderr)
	case "idle":
		if len(args) > 1 {
			fmt.Fprintln(stderr, "idle takes no arguments")
			return exitUsage
		}
		<-ctx.Done()
		return exitOK
	case "-h", "--help", "help":
		usage(stdout)
		return exitOK
	default:
		fmt.Fprintf(stderr, "unknown subcommand %q\n", args[0])
		usage(stderr)
		return exitUsage
	}
}

// headerList collects repeatable --header flags.
type headerList []string

func (h *headerList) String() string     { return strings.Join(*h, ", ") }
func (h *headerList) Set(v string) error { *h = append(*h, v); return nil }

type httpOpts struct {
	url          string
	expectStatus int
	unixSocket   string
	timeout      time.Duration
	method       string
	headers      headerList
}

func parseHTTP(args []string, stderr io.Writer) (*httpOpts, error) {
	o := &httpOpts{}
	fs := flag.NewFlagSet("http", flag.ContinueOnError)
	fs.SetOutput(stderr)
	fs.StringVar(&o.url, "url", "", "URL to request (required)")
	fs.IntVar(&o.expectStatus, "expect-status", 200, "expected HTTP status code")
	fs.StringVar(&o.unixSocket, "unix-socket", "", "connect to this unix socket instead of the URL host")
	fs.DurationVar(&o.timeout, "timeout", 2*time.Second, "overall timeout")
	fs.StringVar(&o.method, "method", http.MethodGet, "HTTP method")
	fs.Var(&o.headers, "header", "extra request header 'Name: value' (repeatable; 'Host: x' sets the Host)")
	if err := fs.Parse(args); err != nil {
		return nil, err
	}
	if fs.NArg() != 0 {
		return nil, fmt.Errorf("unexpected arguments: %v", fs.Args())
	}
	if o.url == "" {
		return nil, errors.New("--url is required")
	}
	u, err := url.Parse(o.url)
	if err != nil || (u.Scheme != "http" && u.Scheme != "https") || u.Host == "" {
		return nil, fmt.Errorf("--url must be an absolute http(s) URL, got %q", o.url)
	}
	if o.expectStatus < 100 || o.expectStatus > 599 {
		return nil, fmt.Errorf("--expect-status must be 100..599, got %d", o.expectStatus)
	}
	if o.timeout <= 0 {
		return nil, errors.New("--timeout must be positive")
	}
	for _, h := range o.headers {
		name, _, ok := strings.Cut(h, ":")
		if !ok || strings.TrimSpace(name) == "" {
			return nil, fmt.Errorf("--header must be 'Name: value', got %q", h)
		}
	}
	return o, nil
}

func runHTTP(ctx context.Context, args []string, stdout, stderr io.Writer) int {
	o, err := parseHTTP(args, stderr)
	if err != nil {
		if !errors.Is(err, flag.ErrHelp) {
			fmt.Fprintln(stderr, "http:", err)
		}
		return exitUsage
	}
	status, err := doHTTP(ctx, o)
	if err != nil {
		fmt.Fprintln(stderr, "http: request failed:", err)
		return exitFail
	}
	if status != o.expectStatus {
		fmt.Fprintf(stderr, "http: got status %d, want %d\n", status, o.expectStatus)
		return exitFail
	}
	fmt.Fprintf(stdout, "ok %d\n", status)
	return exitOK
}

func doHTTP(ctx context.Context, o *httpOpts) (int, error) {
	ctx, cancel := context.WithTimeout(ctx, o.timeout)
	defer cancel()

	dialer := &net.Dialer{Timeout: o.timeout}
	tr := &http.Transport{
		Proxy:             nil, // never honour HTTP(S)_PROXY
		DisableKeepAlives: true,
		DialContext:       dialer.DialContext,
	}
	if o.unixSocket != "" {
		sock := o.unixSocket
		tr.DialContext = func(ctx context.Context, _, _ string) (net.Conn, error) {
			return dialer.DialContext(ctx, "unix", sock)
		}
	}
	client := &http.Client{
		Transport: tr,
		CheckRedirect: func(*http.Request, []*http.Request) error {
			return http.ErrUseLastResponse
		},
	}
	req, err := http.NewRequestWithContext(ctx, o.method, o.url, nil)
	if err != nil {
		return 0, err
	}
	req.Header.Set("User-Agent", "apishield-probe")
	for _, h := range o.headers {
		name, value, _ := strings.Cut(h, ":")
		name, value = strings.TrimSpace(name), strings.TrimSpace(value)
		if strings.EqualFold(name, "Host") {
			req.Host = value
			continue
		}
		req.Header.Add(name, value)
	}
	resp, err := client.Do(req)
	if err != nil {
		return 0, err
	}
	defer resp.Body.Close()
	_, _ = io.Copy(io.Discard, io.LimitReader(resp.Body, maxBodyRead))
	return resp.StatusCode, nil
}

func runTCP(ctx context.Context, args []string, stdout, stderr io.Writer) int {
	fs := flag.NewFlagSet("tcp", flag.ContinueOnError)
	fs.SetOutput(stderr)
	addr := fs.String("addr", "", "HOST:PORT to connect to (required)")
	timeout := fs.Duration("timeout", 2*time.Second, "connect timeout")
	if err := fs.Parse(args); err != nil {
		return exitUsage
	}
	if fs.NArg() != 0 || *addr == "" || *timeout <= 0 {
		fmt.Fprintln(stderr, "tcp: --addr HOST:PORT is required (and --timeout must be positive)")
		return exitUsage
	}
	if _, _, err := net.SplitHostPort(*addr); err != nil {
		fmt.Fprintln(stderr, "tcp: invalid --addr:", err)
		return exitUsage
	}
	ctx, cancel := context.WithTimeout(ctx, *timeout)
	defer cancel()
	var d net.Dialer
	conn, err := d.DialContext(ctx, "tcp", *addr)
	if err != nil {
		fmt.Fprintln(stderr, "tcp: connect failed:", err)
		return exitFail
	}
	_ = conn.Close()
	fmt.Fprintln(stdout, "ok")
	return exitOK
}
