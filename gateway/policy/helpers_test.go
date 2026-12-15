package main

import (
	"bufio"
	"bytes"
	"context"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"strings"
	"sync"
	"testing"
	"time"

	corev3 "github.com/envoyproxy/go-control-plane/envoy/config/core/v3"
	authv3 "github.com/envoyproxy/go-control-plane/envoy/service/auth/v3"
	"google.golang.org/protobuf/types/known/structpb"
)

// Fixture values (GATEWAY_CONTRACT §13.11 IDs).
const (
	tEnv      = "01938f4e-1a00-7000-8000-00000000a003"
	tEnvB     = "01938f4e-1a00-7000-8000-00000000a0f2"
	tRoute    = "01938f4e-1a00-7000-8000-00000000c010"
	tPolicy   = "01938f4e-1a00-7000-8000-00000000d001"
	tConsumer = "01938f4e-1a00-7000-8000-0000000000f1"
	tPrefix   = "Pfx12345"
	tSecret   = "CANARYsecretCANARYsecretCANARYsecret1234567" // 43 chars
	tNowUnix  = int64(1_800_000_030)
)

var (
	tPepper     = bytes.Repeat([]byte{0x42}, 32)
	tWebhookKey = bytes.Repeat([]byte{0x5a}, 32)
	tKey        = "ask_0000a003_" + tPrefix + "_" + tSecret
	tNow        = time.Unix(tNowUnix, 0)
)

func init() {
	if len(tSecret) != 43 || len(tKey) != 65 {
		panic(fmt.Sprintf("bad fixture lengths %d %d", len(tSecret), len(tKey)))
	}
}

// fakeStore is a fault-injecting Store (PS-01).
type fakeStore struct {
	mu       sync.Mutex
	records  map[string]string
	counts   map[string]int64
	pttl     int64
	getErr   error
	hitErr   error
	block    bool // block until ctx is done, then return ctx.Err()
	panicGet bool
	gets     int
	hits     int
	hitKeys  []string
	hitTTLs  []int64
	// SetNX (webhook replay markers, §16.7 W10/W11)
	setErr   error
	setBlock bool
	setKeys  []string
	setTTLs  []int64
	setDone  map[string]bool
}

func newFakeStore() *fakeStore {
	return &fakeStore{records: map[string]string{}, counts: map[string]int64{}, pttl: 12_345, setDone: map[string]bool{}}
}

func (f *fakeStore) GetRecord(ctx context.Context, key string) (string, bool, error) {
	f.mu.Lock()
	f.gets++
	block, panicGet, err := f.block, f.panicGet, f.getErr
	v, ok := f.records[key]
	f.mu.Unlock()
	if panicGet {
		panic("injected panic")
	}
	if block {
		<-ctx.Done()
		return "", false, ctx.Err()
	}
	if err != nil {
		return "", false, err
	}
	return v, ok, nil
}

func (f *fakeStore) Hit(ctx context.Context, key string, ttl int64) (int64, int64, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.hits++
	f.hitKeys = append(f.hitKeys, key)
	f.hitTTLs = append(f.hitTTLs, ttl)
	if f.hitErr != nil {
		return 0, 0, f.hitErr
	}
	f.counts[key]++
	return f.counts[key], f.pttl, nil
}

func (f *fakeStore) SetNX(ctx context.Context, key string, ttl int64) (bool, error) {
	f.mu.Lock()
	f.setKeys = append(f.setKeys, key)
	f.setTTLs = append(f.setTTLs, ttl)
	block, err := f.setBlock, f.setErr
	f.mu.Unlock()
	if block {
		<-ctx.Done()
		return false, ctx.Err()
	}
	if err != nil {
		return false, err
	}
	f.mu.Lock()
	defer f.mu.Unlock()
	if f.setDone[key] {
		return false, nil
	}
	f.setDone[key] = true
	return true, nil
}

var errInjected = errors.New("injected redis failure")

func record(t *testing.T, mutate func(m map[string]any)) string {
	t.Helper()
	m := map[string]any{
		"consumer_id":    tConsumer,
		"digest":         hex.EncodeToString(keyDigest(tPepper, tKey)),
		"env":            tEnv,
		"expires_at":     nil,
		"pepper_version": 1,
		"revoked":        false,
		"v":              1,
	}
	if mutate != nil {
		mutate(m)
	}
	b, err := json.Marshal(m)
	if err != nil {
		t.Fatal(err)
	}
	return string(b)
}

func newTestAuthorizer(s Store, out *bytes.Buffer) *authorizer {
	return &authorizer{
		store:        s,
		pepper:       tPepper,
		webhookKey:   tWebhookKey,
		redisTimeout: 50 * time.Millisecond,
		now:          func() time.Time { return tNow },
		log:          &logger{w: out, level: levelDebug, now: func() time.Time { return tNow }},
	}
}

func ctxAPIKey() map[string]string {
	return map[string]string{"env": tEnv, "route": tRoute, "auth": "api_key"}
}

func withRL(ce map[string]string, limit, window, keyBy string) map[string]string {
	ce["rl_policy"], ce["rl_limit"], ce["rl_window_s"], ce["rl_key_by"] = tPolicy, limit, window, keyBy
	return ce
}

type reqOpt func(*authv3.CheckRequest)

func withHeaders(h map[string]string) reqOpt {
	return func(r *authv3.CheckRequest) { r.Attributes.Request.Http.Headers = h }
}

func withSource(addr string) reqOpt {
	return func(r *authv3.CheckRequest) {
		r.Attributes.Source = &authv3.AttributeContext_Peer{Address: &corev3.Address{
			Address: &corev3.Address_SocketAddress{SocketAddress: &corev3.SocketAddress{Address: addr}},
		}}
	}
}

func withJWT(t *testing.T, payload map[string]any) reqOpt {
	t.Helper()
	p, err := structpb.NewStruct(payload)
	if err != nil {
		t.Fatal(err)
	}
	ns := &structpb.Struct{Fields: map[string]*structpb.Value{jwtPayloadKey: structpb.NewStructValue(p)}}
	return func(r *authv3.CheckRequest) {
		r.Attributes.MetadataContext = &corev3.Metadata{FilterMetadata: map[string]*structpb.Struct{jwtMetadataNS: ns}}
	}
}

func checkReq(ce map[string]string, opts ...reqOpt) *authv3.CheckRequest {
	r := &authv3.CheckRequest{Attributes: &authv3.AttributeContext{
		ContextExtensions: ce,
		Request: &authv3.AttributeContext_Request{Http: &authv3.AttributeContext_HttpRequest{
			Id: "6f1b8a0e-0000-4000-8000-000000000001", Headers: map[string]string{":path": "/v1/items", ":method": "GET"},
		}},
	}}
	for _, o := range opts {
		o(r)
	}
	return r
}

// httpStatus maps a CheckResponse to the HTTP status Envoy will send.
func httpStatus(t *testing.T, r *authv3.CheckResponse) int {
	t.Helper()
	if r.GetStatus().GetCode() == 0 {
		if r.GetOkResponse() == nil {
			t.Fatal("OK status without ok_response")
		}
		return 200
	}
	dr := r.GetDeniedResponse()
	if dr == nil {
		t.Fatal("non-OK status without denied_response")
	}
	return int(dr.GetStatus().GetCode())
}

// lastDecision returns the last "decision" log line.
func lastDecision(t *testing.T, out *bytes.Buffer) decisionLine {
	t.Helper()
	var last *decisionLine
	sc := bufio.NewScanner(strings.NewReader(out.String()))
	for sc.Scan() {
		var d decisionLine
		if err := json.Unmarshal(sc.Bytes(), &d); err == nil && d.Msg == "decision" {
			last = &d
		}
	}
	if last == nil {
		t.Fatalf("no decision log line in %q", out.String())
	}
	return *last
}

func run(t *testing.T, s Store, req *authv3.CheckRequest) (*authv3.CheckResponse, decisionLine, string) {
	t.Helper()
	var out bytes.Buffer
	a := newTestAuthorizer(s, &out)
	resp, err := a.Check(context.Background(), req)
	if err != nil {
		t.Fatalf("Check returned a gRPC error (must always answer with a CheckResponse): %v", err)
	}
	return resp, lastDecision(t, &out), out.String()
}
