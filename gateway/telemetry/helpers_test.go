package main

import (
	"bytes"
	"context"
	"errors"
	"io"
	"os"
	"sync"
	"testing"
	"time"

	corev3 "github.com/envoyproxy/go-control-plane/envoy/config/core/v3"
	datav3 "github.com/envoyproxy/go-control-plane/envoy/data/accesslog/v3"
	"google.golang.org/protobuf/types/known/durationpb"
	"google.golang.org/protobuf/types/known/structpb"
	"google.golang.org/protobuf/types/known/timestamppb"
	"google.golang.org/protobuf/types/known/wrapperspb"
)

// Canary marker (TEST_MATRIX §1.3). Any appearance in a row, a log line or the
// metrics output is a leak.
const canary = "CANARY7f3a"

const (
	tRouteHex   = "01938f4e1a007000800000000000c012"
	tRoute      = "01938f4e-1a00-7000-8000-00000000c012"
	tServiceHex = "01938f4e1a007000800000000000b003"
	tService    = "01938f4e-1a00-7000-8000-00000000b003"
	tEnv        = "01938f4e-1a00-7000-8000-00000000a003"
	tOrg        = "01938f4e-1a00-7000-8000-00000000f001"
	tConsumer   = "01938f4e-1a00-7000-8000-0000000f0001"
	tRequestID  = "5b8c7a3e-2f0d-4c1a-9e6b-0d4f3a2b1c00"
)

var errInjected = errors.New("injected failure")

func mustUUID(t testing.TB, s string) uuid16 {
	t.Helper()
	u, ok := parseUUID(s)
	if !ok {
		t.Fatalf("bad uuid %q", s)
	}
	return u
}

func env(m map[string]string) func(string) (string, bool) {
	return func(k string) (string, bool) {
		v, ok := m[k]
		return v, ok
	}
}

func mustStruct(t testing.TB, m map[string]any) *structpb.Struct {
	t.Helper()
	s, err := structpb.NewStruct(m)
	if err != nil {
		t.Fatal(err)
	}
	return s
}

func sockAddr(ip string) *corev3.Address {
	return &corev3.Address{Address: &corev3.Address_SocketAddress{SocketAddress: &corev3.SocketAddress{
		Address: ip, PortSpecifier: &corev3.SocketAddress_PortValue{PortValue: 51234},
	}}}
}

// entry returns a fully populated entry for an api_key route, with canaries in
// every field the receiver must discard.
func entry(t testing.TB, now time.Time) *datav3.HTTPAccessLogEntry {
	t.Helper()
	return &datav3.HTTPAccessLogEntry{
		CommonProperties: &datav3.AccessLogCommon{
			StartTime:                     timestamppb.New(now.Add(-time.Second)),
			RouteName:                     "rt_" + tRouteHex,
			UpstreamCluster:               "svc_" + tServiceHex,
			Duration:                      durationpb.New(1500 * time.Microsecond),
			UpstreamRequestAttemptCount:   1,
			DownstreamRemoteAddress:       sockAddr("203.0.113.77"),
			DownstreamDirectRemoteAddress: sockAddr("203.0.113.78"),
			UpstreamRemoteAddress:         sockAddr("10.9.8.7"),
			CustomTags:                    map[string]string{"tag": canary + "-tag"},
			Metadata: &corev3.Metadata{FilterMetadata: map[string]*structpb.Struct{
				extAuthzNS: mustStruct(t, map[string]any{consumerKey: tConsumer, "other": canary + "-extauthz"}),
				jwtAuthnNS: mustStruct(t, map[string]any{jwtPayloadKey: map[string]any{
					"sub": "user-1", "email": canary + "@example.com", "iss": "https://" + canary + ".example/",
				}}),
				"envoy.filters.http.other": mustStruct(t, map[string]any{"secret": canary + "-other-ns"}),
			}},
		},
		Request: &datav3.HTTPRequestProperties{
			RequestMethod: corev3.RequestMethod_GET,
			Scheme:        "http",
			Authority:     canary + ".authority.example",
			Path:          "/v1/echo?api_key=" + canary + "&q=1",
			UserAgent:     "curl/8.11.1",
			Referer:       "https://" + canary + ".referer.example/",
			ForwardedFor:  "198.51.100." + "9",
			RequestId:     tRequestID,
			RequestHeaders: map[string]string{
				"content-type":            "application/json",
				"authorization":           "Bearer " + canary + "-authorization",
				"cookie":                  "s=" + canary + "-cookie",
				"x-api-key":               canary + "-apikey",
				"x-apishield-consumer-id": "01938f4e-1a00-7000-8000-0000000fffff",
			},
		},
		Response: &datav3.HTTPResponseProperties{
			ResponseCode:        wrapperspb.UInt32(200),
			ResponseBodyBytes:   42,
			ResponseHeaders:     map[string]string{"content-type": "application/json", "set-cookie": canary + "-setcookie"},
			ResponseCodeDetails: "via_upstream",
		},
	}
}

// fakeStore plays Postgres for the pipeline (store interface).
type fakeStore struct {
	mu        sync.Mutex
	routes    map[uuid16]routeOwner
	lookupErr []error
	writeErr  []error
	block     chan struct{}
	lookups   int
	writes    int
	committed []*txBatch
}

func newFakeStore(t testing.TB) *fakeStore {
	return &fakeStore{routes: map[uuid16]routeOwner{
		mustUUID(t, tRoute): {environmentID: mustUUID(t, tEnv), organizationID: mustUUID(t, tOrg)},
	}}
}

func pop(errs *[]error) error {
	if len(*errs) == 0 {
		return nil
	}
	e := (*errs)[0]
	*errs = (*errs)[1:]
	return e
}

func (f *fakeStore) lookupRoutes(ctx context.Context, ids []uuid16) (map[uuid16]routeOwner, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.lookups++
	if err := pop(&f.lookupErr); err != nil {
		return nil, err
	}
	out := map[uuid16]routeOwner{}
	for _, id := range ids {
		if o, ok := f.routes[id]; ok {
			out[id] = o
		}
	}
	return out, nil
}

func (f *fakeStore) writeBatch(ctx context.Context, b *txBatch) error {
	if f.block != nil {
		<-f.block
	}
	f.mu.Lock()
	defer f.mu.Unlock()
	f.writes++
	if err := pop(&f.writeErr); err != nil {
		return err
	}
	f.committed = append(f.committed, b)
	return nil
}

// totals sums what the fake "database" holds.
func (f *fakeStore) totals() (rows int, aggCount int64, stats snapshot) {
	f.mu.Lock()
	defer f.mu.Unlock()
	for _, b := range f.committed {
		rows += len(b.rows)
		for _, a := range b.aggs {
			aggCount += a.requestCount
		}
		stats = stats.add(b.stats)
	}
	return rows, aggCount, stats
}

func testConfig() *config {
	return &config{
		queueCapacity:   10000,
		batchMaxEntries: 1000,
		batchMaxWait:    100 * time.Millisecond,
		dbRetries:       3,
		routeCacheSize:  100,
		expectedLogName: defaultLogName,
	}
}

// syncBuffer is a log sink that tests may read while goroutines write to it.
type syncBuffer struct {
	mu sync.Mutex
	b  bytes.Buffer
}

func (s *syncBuffer) Write(p []byte) (int, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.b.Write(p)
}

func (s *syncBuffer) String() string {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.b.String()
}

func testPipeline(t testing.TB, c *config, st store, out io.Writer) (*pipeline, *counters) {
	t.Helper()
	cnt := &counters{}
	log := &logger{w: out, level: levelDebug, now: time.Now}
	p := newPipeline(c, st, cnt, log, time.Now)
	p.sleep = func(context.Context, time.Duration) bool { return true }
	return p, cnt
}

// shortDir returns a short temp dir (unix socket paths are limited to 108 bytes).
func shortDir(t *testing.T) string {
	d, err := os.MkdirTemp("/tmp", "tel")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { os.RemoveAll(d) })
	return d
}

func entryList(e ...*datav3.HTTPAccessLogEntry) []*datav3.HTTPAccessLogEntry { return e }

func validRow(t testing.TB) row {
	t.Helper()
	r, oc, why := mapEntry(entry(t, time.Now()), time.Now())
	if oc != outcomeOK {
		t.Fatalf("base entry not OK: %s", why)
	}
	return r
}
