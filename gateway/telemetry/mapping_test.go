package main

import (
	"fmt"
	"regexp"
	"strings"
	"testing"
	"time"
	"unicode/utf8"

	corev3 "github.com/envoyproxy/go-control-plane/envoy/config/core/v3"
	datav3 "github.com/envoyproxy/go-control-plane/envoy/data/accesslog/v3"
	"google.golang.org/protobuf/types/known/anypb"
	"google.golang.org/protobuf/types/known/durationpb"
	"google.golang.org/protobuf/types/known/structpb"
	"google.golang.org/protobuf/types/known/timestamppb"
	"google.golang.org/protobuf/types/known/wrapperspb"
)

// TEL-18 (field-by-field mapping, GATEWAY_CONTRACT §14.6), TEL-01 (row content),
// TEL-02/03 (redaction canaries), TEL-04 (CRLF/ANSI/JSON paths), TEL-07 (no route).

func mapOK(t *testing.T, e *datav3.HTTPAccessLogEntry, now time.Time) row {
	t.Helper()
	r, oc, why := mapEntry(e, now)
	if oc != outcomeOK {
		t.Fatalf("outcome %d (%s), want OK", oc, why)
	}
	return r
}

func mapOutcome(t *testing.T, e *datav3.HTTPAccessLogEntry, now time.Time, want outcome) {
	t.Helper()
	if _, oc, why := mapEntry(e, now); oc != want {
		t.Fatalf("outcome %d (%s), want %d", oc, why, want)
	}
}

func TestTEL01MapsAllowListedFields(t *testing.T) {
	now := time.Now()
	e := entry(t, now)
	r := mapOK(t, e, now)
	if r.routeID.String() != tRoute || !r.serviceID.ok || r.serviceID.v.String() != tService {
		t.Fatalf("route/service %s %v", r.routeID, r.serviceID)
	}
	if !r.consumerID.ok || r.consumerID.v.String() != tConsumer {
		t.Fatalf("consumer %v", r.consumerID)
	}
	if !r.jwtSub.ok || r.jwtSub.v != "user-1" {
		t.Fatalf("jwt_sub %v", r.jwtSub)
	}
	if !r.occurredAt.Equal(e.GetCommonProperties().GetStartTime().AsTime().Truncate(time.Microsecond)) || r.occurredAt.Location() != time.UTC {
		t.Fatalf("occurred_at %v", r.occurredAt)
	}
	if r.requestID.String() != tRequestID || r.method != "GET" {
		t.Fatalf("request id / method %s %s", r.requestID, r.method)
	}
	if r.path != "/v1/echo" || !r.hasQuery || r.pathTruncated {
		t.Fatalf("path %q has_query %v truncated %v", r.path, r.hasQuery, r.pathTruncated)
	}
	if r.status != 200 || r.statusClass != 2 || r.durationUS != 1500 || r.responseBytes != 42 || r.requestBytes != 0 {
		t.Fatalf("status/duration/bytes %+v", r)
	}
	if r.upstreamAttempts != 1 || r.responseFlags != "" || r.details != (optString{"via_upstream", true}) {
		t.Fatalf("attempts/flags/details %d %q %v", r.upstreamAttempts, r.responseFlags, r.details)
	}
	if r.userAgent != (optString{"curl/8.11.1", true}) || r.reqContentType != (optString{"application/json", true}) ||
		r.respContentType != (optString{"application/json", true}) {
		t.Fatalf("headers %v %v %v", r.userAgent, r.reqContentType, r.respContentType)
	}
}

// TEL-02 / TEL-03 / T-TEL-01: canaries in the query, authority, referer,
// headers (Authorization, Cookie, X-API-Key, Set-Cookie), custom tags, other
// metadata namespaces and other JWT claims never reach the row or the COPY
// values. Bodies are not part of an ALS entry at all.
func TestTEL02RedactionCanaries(t *testing.T) {
	now := time.Now()
	r := mapOK(t, entry(t, now), now)
	ar := attributedRow{row: r, owner: routeOwner{mustUUID(t, tEnv), mustUUID(t, tOrg)}}
	dump := fmt.Sprintf("%#v %v", r, copyValues(&ar))
	for _, leak := range []string{canary, "203.0.113.77", "203.0.113.78", "198.51.100.9", "10.9.8.7", "0000000fffff"} {
		if strings.Contains(dump, leak) {
			t.Fatalf("row contains %q: %s", leak, dump)
		}
	}
	if len(copyValues(&ar)) != len(copyColumns) || len(copyColumns) != 23 {
		t.Fatalf("COPY has %d values for %d columns", len(copyValues(&ar)), len(copyColumns))
	}
}

func TestTEL07NoRouteIsUnattributed(t *testing.T) {
	now := time.Now()
	for _, rn := range []string{"", "rt_", "rt_" + strings.ToUpper(tRouteHex), "rt_" + tRouteHex + "0", "obs_envoy_stats", "svc_" + tRouteHex, " rt_" + tRouteHex} {
		e := entry(t, now)
		e.CommonProperties.RouteName = rn
		mapOutcome(t, e, now, outcomeUnattributed)
	}
	// Unattributed wins over invalid: an unknown-Host 404 with an odd field is
	// still counted as unattributed (TEL-07).
	e := entry(t, now)
	e.CommonProperties.RouteName = ""
	e.Request.RequestId = "not-a-uuid"
	mapOutcome(t, e, now, outcomeUnattributed)
}

func clientPathAny(t *testing.T, v string) *anypb.Any {
	t.Helper()
	a, err := anypb.New(wrapperspb.String(v))
	if err != nil {
		t.Fatal(err)
	}
	return a
}

// TEL-04 / §14.6 client path: prefix_rewrite mutates :path and, with
// suppress_envoy_headers, original_path stays empty, so the filter-state
// client path (set_filter_state, %PATH(NQ:PATH)%) wins; then original_path,
// then path. The query is always cut first and never stored.
func TestTEL04ClientPathFromFilterState(t *testing.T) {
	now := time.Now()
	cases := map[string]struct {
		fs       *anypb.Any // nil: no filter-state object
		path     string
		orig     string
		want     string
		hasQuery bool
	}{
		"rewritten-no-query":   {fs: clientPathAny(t, "/p4/v1/echo"), path: "/v1/echo", want: "/p4/v1/echo"},
		"rewritten-with-query": {fs: clientPathAny(t, "/p4/v1/echo"), path: "/v1/echo?api_key=" + canary + "&q=1", want: "/p4/v1/echo", hasQuery: true},
		"canary-in-fs-query":   {fs: clientPathAny(t, "/p4/v1/echo?api_key="+canary), path: "/v1/echo", want: "/p4/v1/echo", hasQuery: true},
		"fs-beats-original":    {fs: clientPathAny(t, "/client"), path: "/up", orig: "/orig", want: "/client"},
		"fs-dash":              {fs: clientPathAny(t, "-"), path: "/v1/echo?x", want: "/v1/echo", hasQuery: true},
		"fs-empty":             {fs: clientPathAny(t, ""), path: "/v1/echo", want: "/v1/echo"},
		"fs-wrong-type":        {fs: mustAny(t, wrapperspb.UInt32(7)), path: "/v1/echo", want: "/v1/echo"},
		"fs-undecodable":       {fs: &anypb.Any{TypeUrl: "type.googleapis.com/google.protobuf.StringValue", Value: []byte{0x0a, 0x02, 0xff, 0xfe}}, path: "/v1/echo", want: "/v1/echo"},
		"no-fs-original":       {path: "/v1/echo", orig: "/p4/v1/echo", want: "/p4/v1/echo"},
		"no-fs-path":           {path: "/v1/echo?" + canary, want: "/v1/echo", hasQuery: true},
		"fs-long":              {fs: clientPathAny(t, "/"+strings.Repeat("c", 2000)), path: "/x", want: "/" + strings.Repeat("c", 1023)},
	}
	for name, c := range cases {
		e := entry(t, now)
		e.Request.Path, e.Request.OriginalPath = c.path, c.orig
		if c.fs != nil {
			e.CommonProperties.FilterStateObjects = map[string]*anypb.Any{clientPathKey: c.fs}
		}
		r := mapOK(t, e, now)
		if r.path != c.want || r.hasQuery != c.hasQuery {
			t.Fatalf("%s: path %q has_query %v, want %q %v", name, r.path, r.hasQuery, c.want, c.hasQuery)
		}
		if strings.Contains(r.path, canary) {
			t.Fatalf("%s: canary from a query reached the stored path", name)
		}
		if name == "fs-long" && !r.pathTruncated {
			t.Fatalf("%s: path_truncated not set", name)
		}
	}
	// Other filter-state keys are never read, even when they look like a path.
	e := entry(t, now)
	e.Request.Path = "/v1/echo"
	e.CommonProperties.FilterStateObjects = map[string]*anypb.Any{"other.key": clientPathAny(t, "/"+canary)}
	if r := mapOK(t, e, now); r.path != "/v1/echo" {
		t.Fatalf("foreign filter-state key used: %q", r.path)
	}
	// No route / local reply without a route: still unattributed, filter state
	// or not (TEL-07).
	e = entry(t, now)
	e.CommonProperties.RouteName = ""
	e.CommonProperties.FilterStateObjects = map[string]*anypb.Any{clientPathKey: clientPathAny(t, "/v1/echo")}
	mapOutcome(t, e, now, outcomeUnattributed)
	// A local reply on a route (e.g. 401 from ext_authz, no upstream) maps.
	e = entry(t, now)
	e.CommonProperties.UpstreamCluster = ""
	e.CommonProperties.FilterStateObjects = map[string]*anypb.Any{clientPathKey: clientPathAny(t, "/p4/key")}
	e.Request.Path = "/p4/key"
	e.Response.ResponseCode = wrapperspb.UInt32(401)
	e.Response.ResponseCodeDetails = "ext_authz_denied"
	if r := mapOK(t, e, now); r.path != "/p4/key" || r.status != 401 || r.serviceID.ok {
		t.Fatalf("local reply row: %+v", r)
	}
}

func mustAny(t *testing.T, m *wrapperspb.UInt32Value) *anypb.Any {
	t.Helper()
	a, err := anypb.New(m)
	if err != nil {
		t.Fatal(err)
	}
	return a
}

func TestTEL18ServiceAndIdentity(t *testing.T) {
	now := time.Now()
	e := entry(t, now)
	e.CommonProperties.UpstreamCluster = "apishield_policy"
	if r := mapOK(t, e, now); r.serviceID.ok {
		t.Fatal("non-svc cluster must be NULL")
	}
	e.CommonProperties.UpstreamCluster = ""
	if r := mapOK(t, e, now); r.serviceID.ok {
		t.Fatal("empty cluster must be NULL")
	}

	cases := map[string]*structpb.Struct{
		"upper-case":   mustStruct(t, map[string]any{consumerKey: strings.ToUpper(tConsumer)}),
		"number":       mustStruct(t, map[string]any{consumerKey: 42}),
		"not-uuid":     mustStruct(t, map[string]any{consumerKey: "x\r\nset-cookie: a=b"}),
		"wrong-key":    mustStruct(t, map[string]any{"consumer": tConsumer}),
		"empty-struct": mustStruct(t, map[string]any{}),
	}
	for name, s := range cases {
		e := entry(t, now)
		e.CommonProperties.Metadata.FilterMetadata[extAuthzNS] = s
		if r := mapOK(t, e, now); r.consumerID.ok {
			t.Fatalf("%s: consumer must be NULL", name)
		}
	}
	// Only the ext_authz namespace counts; a client header never does.
	e = entry(t, now)
	delete(e.CommonProperties.Metadata.FilterMetadata, extAuthzNS)
	e.CommonProperties.Metadata.FilterMetadata["envoy.filters.http.other"] = mustStruct(t, map[string]any{consumerKey: tConsumer})
	if r := mapOK(t, e, now); r.consumerID.ok {
		t.Fatal("consumer from another namespace or a header")
	}
	e.CommonProperties.Metadata = nil
	if r := mapOK(t, e, now); r.consumerID.ok || r.jwtSub.ok {
		t.Fatal("no metadata must give NULL identity")
	}

	subs := []struct {
		in   string
		want optString
	}{
		{"user-1", optString{"user-1", true}},
		{"", optString{}},
		{"a\x00b", optString{"a\uFFFDb", true}},
		{strings.Repeat("ü", 300), optString{strings.Repeat("ü", 256), true}},
	}
	for _, c := range subs {
		e := entry(t, now)
		e.CommonProperties.Metadata.FilterMetadata[jwtAuthnNS] = mustStruct(t, map[string]any{jwtPayloadKey: map[string]any{"sub": c.in}})
		if r := mapOK(t, e, now); r.jwtSub != c.want {
			t.Fatalf("sub %q -> %v, want %v", c.in, r.jwtSub, c.want)
		}
	}
	e = entry(t, now)
	e.CommonProperties.Metadata.FilterMetadata[jwtAuthnNS] = mustStruct(t, map[string]any{jwtPayloadKey: map[string]any{"sub": 7}})
	if r := mapOK(t, e, now); r.jwtSub.ok {
		t.Fatal("non-string sub must be NULL")
	}
	e.CommonProperties.Metadata.FilterMetadata[jwtAuthnNS] = mustStruct(t, map[string]any{"sub": "top-level"})
	if r := mapOK(t, e, now); r.jwtSub.ok {
		t.Fatal("sub outside jwt_payload must be NULL")
	}
}

func TestTEL18TimeAndRequestID(t *testing.T) {
	now := time.Date(2026, 12, 6, 12, 0, 0, 0, time.UTC)
	e := entry(t, now)
	e.CommonProperties.StartTime = timestamppb.New(now.Add(-time.Second + 1234567*time.Nanosecond))
	if r := mapOK(t, e, now); r.occurredAt.Nanosecond()%1000 != 0 {
		t.Fatal("occurred_at not truncated to microseconds")
	}
	for name, ts := range map[string]*timestamppb.Timestamp{
		"missing": nil,
		"too-old": timestamppb.New(now.Add(-25 * time.Hour)),
		"future":  timestamppb.New(now.Add(6 * time.Minute)),
		"invalid": {Seconds: 1, Nanos: -5},
	} {
		e := entry(t, now)
		e.CommonProperties.StartTime = ts
		if _, oc, _ := mapEntry(e, now); oc != outcomeInvalid {
			t.Fatalf("%s start_time accepted", name)
		}
	}
	e = entry(t, now)
	e.CommonProperties.StartTime = timestamppb.New(now.Add(4 * time.Minute))
	mapOK(t, e, now)

	e.Request.RequestId = strings.ToUpper(tRequestID)
	if r := mapOK(t, e, now); r.requestID.String() != tRequestID {
		t.Fatalf("request id not lower-cased: %s", r.requestID)
	}
	for _, bad := range []string{"", "client-supplied", tRequestID + "0", "{" + tRequestID + "}", strings.ReplaceAll(tRequestID, "-", "")} {
		e.Request.RequestId = bad
		mapOutcome(t, e, now, outcomeInvalid)
	}
}

func TestTEL18Method(t *testing.T) {
	now := time.Now()
	cases := []struct {
		in   corev3.RequestMethod
		want string
	}{
		{corev3.RequestMethod_METHOD_UNSPECIFIED, "OTHER"},
		{corev3.RequestMethod_GET, "GET"},
		{corev3.RequestMethod_HEAD, "HEAD"},
		{corev3.RequestMethod_POST, "POST"},
		{corev3.RequestMethod_PUT, "PUT"},
		{corev3.RequestMethod_DELETE, "DELETE"},
		{corev3.RequestMethod_CONNECT, "CONNECT"},
		{corev3.RequestMethod_OPTIONS, "OPTIONS"},
		{corev3.RequestMethod_TRACE, "TRACE"},
		{corev3.RequestMethod_PATCH, "PATCH"},
		{corev3.RequestMethod(99), "OTHER"},
	}
	for _, c := range cases {
		e := entry(t, now)
		e.Request.RequestMethod = c.in
		if r := mapOK(t, e, now); r.method != c.want {
			t.Fatalf("%v -> %s, want %s", c.in, r.method, c.want)
		}
	}
}

// TEL-04: control characters, ANSI escapes and JSON fragments are stored as
// literal text (they arrive as protobuf fields, never as log lines).
func TestTEL04PathsStoredLiterally(t *testing.T) {
	now := time.Now()
	cases := map[string]struct {
		path      string
		orig      string
		want      string
		hasQuery  bool
		truncated bool
	}{
		"encoded-crlf":    {path: "/v1/a%0d%0aSet-Cookie:%20x", want: "/v1/a%0d%0aSet-Cookie:%20x"},
		"raw-crlf":        {path: "/v1/a\r\nX-Injected: 1", want: "/v1/a\r\nX-Injected: 1"},
		"ansi":            {path: "/v1/\x1b[31mred\x1b[0m", want: "/v1/\x1b[31mred\x1b[0m"},
		"json":            {path: `/v1/"},{"x":"y`, want: `/v1/"},{"x":"y`},
		"nul":             {path: "/v1/a\x00b", want: "/v1/a\uFFFDb"},
		"query-first":     {path: "/v1/a?x=\x00" + canary, want: "/v1/a", hasQuery: true},
		"empty-query":     {path: "/v1/a?", want: "/v1/a", hasQuery: true},
		"root":            {path: "/", want: "/"},
		"original-wins":   {path: "/v1/echo?x", orig: "/p4/v1/echo?" + canary, want: "/p4/v1/echo", hasQuery: true},
		"original-noq":    {path: "/v1/echo?x=1", orig: "/p4/v1/echo", want: "/p4/v1/echo"},
		"long":            {path: "/" + strings.Repeat("a", 4095), want: "/" + strings.Repeat("a", 1023), truncated: true},
		"exact-1024":      {path: "/" + strings.Repeat("b", 1023), want: "/" + strings.Repeat("b", 1023)},
		"multibyte-trunc": {path: "/" + strings.Repeat("é", 2000), want: "/" + strings.Repeat("é", 1023), truncated: true},
	}
	for name, c := range cases {
		e := entry(t, now)
		e.Request.Path, e.Request.OriginalPath = c.path, c.orig
		r := mapOK(t, e, now)
		if r.path != c.want || r.hasQuery != c.hasQuery || r.pathTruncated != c.truncated {
			t.Fatalf("%s: path %q has_query %v truncated %v", name, r.path, r.hasQuery, r.pathTruncated)
		}
		if n := utf8.RuneCountInString(r.path); n < 1 || n > maxPathChars || !utf8.ValidString(r.path) || strings.ContainsRune(r.path, 0) {
			t.Fatalf("%s: stored path violates request_logs_path_length (%d chars)", name, n)
		}
		if strings.Contains(r.path, canary) {
			t.Fatalf("%s: query leaked into path", name)
		}
	}
	for _, bad := range []string{"", "*", "example.com:443", "?x=1", "v1/echo"} {
		e := entry(t, now)
		e.Request.Path = bad
		mapOutcome(t, e, now, outcomeInvalid)
	}
}

func TestTEL18StatusDurationBytesAttempts(t *testing.T) {
	now := time.Now()
	statuses := map[string]struct {
		code        *wrapperspb.UInt32Value
		status, cls int16
		wantInvalid bool
		nilResponse bool
	}{
		"absent":   {nilResponse: true},
		"nil-code": {},
		"zero":     {code: wrapperspb.UInt32(0)},
		"100":      {code: wrapperspb.UInt32(100), status: 100, cls: 1},
		"413":      {code: wrapperspb.UInt32(413), status: 413, cls: 4},
		"599":      {code: wrapperspb.UInt32(599), status: 599, cls: 5},
		"99":       {code: wrapperspb.UInt32(99), wantInvalid: true},
		"600":      {code: wrapperspb.UInt32(600), wantInvalid: true},
	}
	for name, c := range statuses {
		e := entry(t, now)
		if c.nilResponse {
			e.Response = nil
		} else {
			e.Response.ResponseCode = c.code
		}
		r, oc, _ := mapEntry(e, now)
		if c.wantInvalid {
			if oc != outcomeInvalid {
				t.Fatalf("%s accepted", name)
			}
			continue
		}
		if oc != outcomeOK || r.status != c.status || r.statusClass != c.cls {
			t.Fatalf("%s -> %d/%d (%d)", name, r.status, r.statusClass, oc)
		}
	}

	durs := map[string]struct {
		d, ttl *durationpb.Duration
		want   int32
	}{
		"duration":  {d: durationpb.New(2500 * time.Microsecond), want: 2500},
		"fallback":  {ttl: durationpb.New(7 * time.Millisecond), want: 7000},
		"preferred": {d: durationpb.New(time.Millisecond), ttl: durationpb.New(time.Second), want: 1000},
		"none":      {want: 0},
		"saturated": {d: durationpb.New(3 * time.Hour), want: 2147483647},
		"negative":  {d: durationpb.New(-time.Second), want: 0},
		"sub-us":    {d: durationpb.New(999 * time.Nanosecond), want: 0},
	}
	for name, c := range durs {
		e := entry(t, now)
		e.CommonProperties.Duration, e.CommonProperties.TimeToLastDownstreamTxByte = c.d, c.ttl
		if r := mapOK(t, e, now); r.durationUS != c.want {
			t.Fatalf("%s duration %d, want %d", name, r.durationUS, c.want)
		}
	}

	e := entry(t, now)
	e.Request.RequestBodyBytes = 1<<20 + 1
	e.Response.ResponseBodyBytes = 1 << 63
	r := mapOK(t, e, now)
	if r.requestBytes != 1048577 || r.responseBytes != 1<<63-1 {
		t.Fatalf("bytes %d %d", r.requestBytes, r.responseBytes)
	}

	for in, want := range map[uint32]int16{0: 0, 1: 1, 3: 3, 100: 100, 101: 100, 4000000000: 100} {
		e := entry(t, now)
		e.CommonProperties.UpstreamRequestAttemptCount = in
		if r := mapOK(t, e, now); r.upstreamAttempts != want {
			t.Fatalf("attempts %d -> %d, want %d", in, r.upstreamAttempts, want)
		}
	}
}

var flagsFormat = regexp.MustCompile(`^([A-Z]{2,5}(,[A-Z]{2,5})*)?$`)

func TestTEL18ResponseFlags(t *testing.T) {
	if got := flagCodes(nil); got != "" {
		t.Fatalf("nil flags %q", got)
	}
	f := &datav3.ResponseFlags{NoHealthyUpstream: true, UpstreamRequestTimeout: true,
		UnauthorizedDetails: &datav3.ResponseFlags_Unauthorized{}}
	if got := flagCodes(f); got != "UAEX,UH,UT" {
		t.Fatalf("flags %q", got)
	}
	all := &datav3.ResponseFlags{
		FailedLocalHealthcheck:           true,
		NoHealthyUpstream:                true,
		UpstreamRequestTimeout:           true,
		LocalReset:                       true,
		UpstreamRemoteReset:              true,
		UpstreamConnectionFailure:        true,
		UpstreamConnectionTermination:    true,
		UpstreamOverflow:                 true,
		NoRouteFound:                     true,
		DelayInjected:                    true,
		FaultInjected:                    true,
		RateLimited:                      true,
		UnauthorizedDetails:              &datav3.ResponseFlags_Unauthorized{},
		RateLimitServiceError:            true,
		DownstreamConnectionTermination:  true,
		UpstreamRetryLimitExceeded:       true,
		StreamIdleTimeout:                true,
		InvalidEnvoyRequestHeaders:       true,
		DownstreamProtocolError:          true,
		UpstreamMaxStreamDurationReached: true,
		ResponseFromCacheFilter:          true,
		NoFilterConfigFound:              true,
		DurationTimeout:                  true,
		UpstreamProtocolError:            true,
		NoClusterFound:                   true,
		OverloadManager:                  true,
		DnsResolutionFailure:             true,
		DownstreamRemoteReset:            true,
	}
	got := flagCodes(all)
	want := "DC,DF,DI,DPE,DR,DT,FI,IH,LH,LR,NC,NFCF,NR,OM,RFCF,RL,RLSE,SI,UAEX,UC,UF,UH,UMSDR,UO,UPE,UR,URX,UT"
	if got != want || !flagsFormat.MatchString(got) || len(got) > 128 {
		t.Fatalf("all flags %q", got)
	}
}

func TestTEL18DetailsAndHeaders(t *testing.T) {
	now := time.Now()
	details := []struct {
		in   string
		want optString
	}{
		{"", optString{}},
		{"via_upstream", optString{"via_upstream", true}},
		{"ext_authz_denied", optString{"ext_authz_denied", true}},
		{"upstream_reset_before_response_started{connection_failure}", optString{"upstream_reset_before_response_started{connection_failure}", true}},
		{"has space", optString{unrecognized, true}},
		{"crlf\r\n", optString{unrecognized, true}},
		{strings.Repeat("a", 129), optString{unrecognized, true}},
	}
	for _, c := range details {
		e := entry(t, now)
		e.Response.ResponseCodeDetails = c.in
		if r := mapOK(t, e, now); r.details != c.want {
			t.Fatalf("details %q -> %v", c.in, r.details)
		}
	}
	e := entry(t, now)
	e.Request.UserAgent = strings.Repeat("u", 300)
	e.Request.RequestHeaders = map[string]string{"content-type": strings.Repeat("c", 200)}
	e.Response.ResponseHeaders = nil
	r := mapOK(t, e, now)
	if len(r.userAgent.v) != 256 || len(r.reqContentType.v) != 128 || r.respContentType.ok {
		t.Fatalf("truncation %d %d %v", len(r.userAgent.v), len(r.reqContentType.v), r.respContentType)
	}
	e.Request.UserAgent = ""
	if r := mapOK(t, e, now); r.userAgent.ok {
		t.Fatal("empty user agent must be NULL")
	}
}

func TestTruncateRunesAndClean(t *testing.T) {
	if truncateRunes("héllo", 2) != "hé" || truncateRunes("abc", 3) != "abc" || truncateRunes("", 5) != "" {
		t.Fatal("truncateRunes")
	}
	if clean("ok") != "ok" || clean("a\x00") != "a\uFFFD" || clean(string([]byte{'a', 0xff})) != "a\uFFFD" {
		t.Fatal("clean")
	}
}

func TestUUIDRoundTrip(t *testing.T) {
	u := mustUUID(t, "01938F4E-1A00-7000-8000-00000000C012")
	if u.String() != tRoute || hex32(tRouteHex) != u {
		t.Fatalf("uuid %s", u)
	}
	if _, ok := parseUUID("01938f4e1a007000800000000000c012"); ok {
		t.Fatal("hex without dashes accepted")
	}
}
