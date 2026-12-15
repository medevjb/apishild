// Command apishield-envoy-launcher is the ENTRYPOINT of the APIShield Envoy
// image. The distroless base has no shell, so environment variables cannot be
// expanded into Envoy's command line by `sh -c`. This launcher:
//
//  1. reads ENVOY_NODE_ID, ENVOY_CLUSTER and ENVOY_LOG_LEVEL (validated);
//  2. optionally waits (bounded) until the dynamic config files exist, because
//     Envoy refuses to load a path_config_source whose path is missing;
//  3. replaces itself with Envoy via execve(2), so Envoy is PID 1 (or the
//     child of `init: true`) and receives SIGTERM directly.
//
// Extra arguments given to the launcher are appended to Envoy's arguments.
//
// Environment (defaults in parentheses):
//
//	ENVOY_BIN                    (/usr/local/bin/envoy)
//	ENVOY_BOOTSTRAP              (/etc/apishield/envoy/bootstrap.json)
//	ENVOY_NODE_ID                (apishield-gateway-1)
//	ENVOY_CLUSTER                (apishield-gateway)
//	ENVOY_LOG_LEVEL              (info)  trace|debug|info|warning|warn|error|critical|off
//	ENVOY_WAIT_FOR_FILES         (/var/lib/apishield/envoy-config/{cds,rds,jwt}.json, colon-separated full paths;
//	                             jwt.json is the Phase 3 ECDS file, GATEWAY_CONTRACT §13.1)
//	                             colon-separated; empty string disables waiting
//	ENVOY_WAIT_TIMEOUT_SECONDS   (60) 0 = check once, do not wait
package main

import (
	"errors"
	"fmt"
	"io"
	"os"
	"regexp"
	"strconv"
	"strings"
	"syscall"
	"time"
)

const (
	defaultBin       = "/usr/local/bin/envoy"
	defaultBootstrap = "/etc/apishield/envoy/bootstrap.json"
	defaultNodeID    = "apishield-gateway-1"
	defaultCluster   = "apishield-gateway"
	defaultLogLevel  = "info"
	defaultWaitFiles = "/var/lib/apishield/envoy-config/cds.json:/var/lib/apishield/envoy-config/rds.json:/var/lib/apishield/envoy-config/jwt.json"
	defaultWaitSecs  = 60
	maxWaitSecs      = 600
)

// nameRE restricts node id / cluster to a conservative charset. They end up in
// gateway_nodes.node_id and in /server_info; there is no shell, so this is
// about data hygiene, not injection.
var nameRE = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._-]{0,62}$`)

var logLevels = map[string]bool{
	"trace": true, "debug": true, "info": true, "warning": true, "warn": true,
	"error": true, "critical": true, "off": true,
}

type plan struct {
	bin       string
	argv      []string
	waitFiles []string
	wait      time.Duration
}

func buildPlan(lookupEnv func(string) (string, bool), extra []string) (*plan, error) {
	// Unset or empty means "use the default", except ENVOY_WAIT_FOR_FILES,
	// where an explicitly empty value disables waiting.
	get := func(k, def string) string {
		v, ok := lookupEnv(k)
		if !ok || (v == "" && k != "ENVOY_WAIT_FOR_FILES") {
			return def
		}
		return v
	}
	bin := get("ENVOY_BIN", defaultBin)
	bootstrap := get("ENVOY_BOOTSTRAP", defaultBootstrap)
	node := get("ENVOY_NODE_ID", defaultNodeID)
	cluster := get("ENVOY_CLUSTER", defaultCluster)
	level := strings.ToLower(get("ENVOY_LOG_LEVEL", defaultLogLevel))

	if !strings.HasPrefix(bin, "/") || !strings.HasPrefix(bootstrap, "/") {
		return nil, errors.New("ENVOY_BIN and ENVOY_BOOTSTRAP must be absolute paths")
	}
	if !nameRE.MatchString(node) {
		return nil, fmt.Errorf("invalid ENVOY_NODE_ID %q", node)
	}
	if !nameRE.MatchString(cluster) {
		return nil, fmt.Errorf("invalid ENVOY_CLUSTER %q", cluster)
	}
	if !logLevels[level] {
		return nil, fmt.Errorf("invalid ENVOY_LOG_LEVEL %q", level)
	}

	secs := defaultWaitSecs
	if v := get("ENVOY_WAIT_TIMEOUT_SECONDS", ""); v != "" {
		n, err := strconv.Atoi(v)
		if err != nil || n < 0 || n > maxWaitSecs {
			return nil, fmt.Errorf("ENVOY_WAIT_TIMEOUT_SECONDS must be 0..%d, got %q", maxWaitSecs, v)
		}
		secs = n
	}
	var files []string
	for _, f := range strings.Split(get("ENVOY_WAIT_FOR_FILES", defaultWaitFiles), ":") {
		if f = strings.TrimSpace(f); f != "" {
			files = append(files, f)
		}
	}

	argv := []string{
		bin,
		"--config-path", bootstrap,
		"--service-node", node,
		"--service-cluster", cluster,
		"--log-level", level,
	}
	argv = append(argv, extra...)
	return &plan{bin: bin, argv: argv, waitFiles: files, wait: time.Duration(secs) * time.Second}, nil
}

// waitForFiles polls until every file exists or the deadline passes.
func waitForFiles(files []string, wait, every time.Duration, log io.Writer) error {
	deadline := time.Now().Add(wait)
	logged := false
	for {
		var missing []string
		for _, f := range files {
			if _, err := os.Stat(f); err != nil {
				missing = append(missing, f)
			}
		}
		if len(missing) == 0 {
			return nil
		}
		if !time.Now().Before(deadline) {
			return fmt.Errorf("config files still missing after %s: %s", wait, strings.Join(missing, ", "))
		}
		if !logged {
			fmt.Fprintf(log, "apishield-envoy-launcher: waiting up to %s for %s\n", wait, strings.Join(missing, ", "))
			logged = true
		}
		time.Sleep(every)
	}
}

func main() {
	p, err := buildPlan(os.LookupEnv, os.Args[1:])
	if err != nil {
		fmt.Fprintln(os.Stderr, "apishield-envoy-launcher:", err)
		os.Exit(2)
	}
	if len(p.waitFiles) > 0 {
		if err := waitForFiles(p.waitFiles, p.wait, 500*time.Millisecond, os.Stderr); err != nil {
			// Exit non-zero; the restart policy retries. Starting Envoy anyway
			// would fail with a less obvious error.
			fmt.Fprintln(os.Stderr, "apishield-envoy-launcher:", err)
			os.Exit(1)
		}
	}
	if err := syscall.Exec(p.bin, p.argv, os.Environ()); err != nil {
		fmt.Fprintln(os.Stderr, "apishield-envoy-launcher: exec envoy:", err)
		os.Exit(1)
	}
}
