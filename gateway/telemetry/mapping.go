package main

import (
	"encoding/hex"
	"math"
	"regexp"
	"sort"
	"strings"
	"time"
	"unicode/utf8"

	datav3 "github.com/envoyproxy/go-control-plane/envoy/data/accesslog/v3"
	"google.golang.org/protobuf/types/known/structpb"
	"google.golang.org/protobuf/types/known/wrapperspb"
)

// Entry -> request_logs row, field by field (GATEWAY_CONTRACT §14.6).
//
// Redaction by construction (ADR-0017 §4, T-TEL-01): mapEntry copies only the
// allow-listed fields below into a fresh row. Nothing else from the entry
// (addresses, referer, forwarded-for, authority, query strings, other
// headers, other metadata namespaces, other JWT claims, other filter state
// objects, custom tags) is ever read. The original message is dropped by the
// caller right after mapping.
//
// Client path: Envoy rewrites :path in place (prefix_rewrite) and, with
// suppress_envoy_headers: true, never sets x-envoy-original-path, so
// HTTPRequestProperties.path is the REWRITTEN path and original_path is empty.
// The bootstrap therefore captures the client path before the router with
// envoy.filters.http.set_filter_state (%PATH(NQ:PATH)%, factory envoy.string)
// under clientPathKey and logs it via filter_state_objects_to_log; it arrives
// as an Any wrapping google.protobuf.StringValue.

const (
	extAuthzNS     = "envoy.filters.http.ext_authz"
	jwtAuthnNS     = "envoy.filters.http.jwt_authn"
	jwtPayloadKey  = "jwt_payload"
	consumerKey    = "consumer_id"
	clientPathKey  = "apishield.client_path"
	maxPathChars   = 1024
	maxUAChars     = 256
	maxCTChars     = 128
	maxSubChars    = 256
	maxDurationUS  = math.MaxInt32
	maxAttempts    = 100
	pastWindow     = 24 * time.Hour
	futureWindow   = 5 * time.Minute
	unrecognized   = "unrecognized"
	methodOther    = "OTHER"
	invalidPrefix  = "invalid_"
	noRouteOutcome = "unattributed"
)

var (
	routeNameRE = regexp.MustCompile(`^rt_[0-9a-f]{32}$`)
	clusterRE   = regexp.MustCompile(`^svc_[0-9a-f]{32}$`)
	consumerRE  = regexp.MustCompile(`^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$`)
	requestIDRE = regexp.MustCompile(`^[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}$`)
	detailsRE   = regexp.MustCompile(`^[A-Za-z0-9_.{}\[\]:,-]{1,128}$`)
	methods     = map[string]bool{
		"GET":     true,
		"HEAD":    true,
		"POST":    true,
		"PUT":     true,
		"DELETE":  true,
		"CONNECT": true,
		"OPTIONS": true,
		"TRACE":   true,
		"PATCH":   true,
	}
)

type uuid16 [16]byte

func (u uuid16) String() string {
	var b [36]byte
	hex.Encode(b[0:8], u[0:4])
	b[8] = '-'
	hex.Encode(b[9:13], u[4:6])
	b[13] = '-'
	hex.Encode(b[14:18], u[6:8])
	b[18] = '-'
	hex.Encode(b[19:23], u[8:10])
	b[23] = '-'
	hex.Encode(b[24:36], u[10:16])
	return string(b[:])
}

// parseUUID accepts the canonical 8-4-4-4-12 form (any case).
func parseUUID(s string) (uuid16, bool) {
	var u uuid16
	if !requestIDRE.MatchString(s) {
		return u, false
	}
	h := strings.ReplaceAll(s, "-", "")
	if _, err := hex.Decode(u[:], []byte(h)); err != nil {
		return u, false
	}
	return u, true
}

// hex32 decodes the 32 lower-case hex digits after a fixed prefix.
func hex32(s string) uuid16 {
	var u uuid16
	_, _ = hex.Decode(u[:], []byte(s))
	return u
}

type optString struct {
	v  string
	ok bool
}

type optUUID struct {
	v  uuid16
	ok bool
}

// row is one request_logs row before attribution (environment and
// organization come from the routes lookup in the writer).
type row struct {
	routeID          uuid16
	serviceID        optUUID
	consumerID       optUUID
	jwtSub           optString
	occurredAt       time.Time
	requestID        uuid16
	method           string
	path             string
	pathTruncated    bool
	hasQuery         bool
	status           int16
	statusClass      int16
	durationUS       int32
	requestBytes     int64
	responseBytes    int64
	upstreamAttempts int16 // 0 = NULL
	responseFlags    string
	details          optString
	userAgent        optString
	reqContentType   optString
	respContentType  optString
}

type outcome int

const (
	outcomeOK outcome = iota
	outcomeUnattributed
	outcomeInvalid
)

// mapEntry is a pure function of (entry, now). On outcomeInvalid / Unattributed
// the returned row is meaningless. reason names the failed rule (for tests and
// debug counters only; never logged with a value).
func mapEntry(e *datav3.HTTPAccessLogEntry, now time.Time) (row, outcome, string) {
	var r row
	c := e.GetCommonProperties()
	q := e.GetRequest()
	resp := e.GetResponse()

	// route_id: empty or malformed route name -> unattributed (TEL-07).
	rn := c.GetRouteName()
	if !routeNameRE.MatchString(rn) {
		return r, outcomeUnattributed, noRouteOutcome
	}
	r.routeID = hex32(rn[3:])

	if uc := c.GetUpstreamCluster(); clusterRE.MatchString(uc) {
		r.serviceID = optUUID{hex32(uc[4:]), true}
	}

	// Identity: dynamic metadata only (never request headers).
	fm := c.GetMetadata().GetFilterMetadata()
	if s, ok := stringValue(fm[extAuthzNS], consumerKey); ok && consumerRE.MatchString(s) {
		u, _ := parseUUID(s)
		r.consumerID = optUUID{u, true}
	}
	if p := fm[jwtAuthnNS].GetFields()[jwtPayloadKey].GetStructValue(); p != nil {
		if sub, ok := stringValue(p, "sub"); ok && sub != "" {
			r.jwtSub = optString{truncateRunes(clean(sub), maxSubChars), true}
		}
	}

	st := c.GetStartTime()
	if st == nil || st.CheckValid() != nil {
		return r, outcomeInvalid, invalidPrefix + "start_time"
	}
	r.occurredAt = st.AsTime().UTC().Truncate(time.Microsecond)
	if r.occurredAt.Before(now.Add(-pastWindow)) || r.occurredAt.After(now.Add(futureWindow)) {
		return r, outcomeInvalid, invalidPrefix + "start_time_window"
	}

	rid, ok := parseUUID(q.GetRequestId())
	if !ok {
		return r, outcomeInvalid, invalidPrefix + "request_id"
	}
	r.requestID = rid

	r.method = q.GetRequestMethod().String()
	if !methods[r.method] {
		r.method = methodOther
	}

	// Path: the client path from filter state, else original_path, else
	// path. The query is cut BEFORE any other processing (ADR-0017 §17).
	// The filter-state value is captured without its query (%PATH(NQ)%), so
	// has_query then comes from the logged :path (a rewrite keeps the query).
	p := q.GetOriginalPath()
	if p == "" {
		p = q.GetPath()
	}
	if cp, ok := clientPath(c); ok {
		if strings.IndexByte(p, '?') >= 0 {
			r.hasQuery = true
		}
		p = cp
	}
	if i := strings.IndexByte(p, '?'); i >= 0 {
		p = p[:i]
		r.hasQuery = true
	}
	if !strings.HasPrefix(p, "/") {
		return r, outcomeInvalid, invalidPrefix + "path"
	}
	p = clean(p)
	r.path = truncateRunes(p, maxPathChars)
	r.pathTruncated = len(r.path) != len(p)

	if code := resp.GetResponseCode(); code != nil && code.GetValue() != 0 {
		v := code.GetValue()
		if v < 100 || v > 599 {
			return r, outcomeInvalid, invalidPrefix + "status"
		}
		r.status, r.statusClass = int16(v), int16(v/100)
	}

	d := c.GetDuration()
	if d == nil {
		d = c.GetTimeToLastDownstreamTxByte()
	}
	if d != nil {
		us := d.AsDuration().Microseconds()
		switch {
		case us < 0:
			us = 0
		case us > maxDurationUS:
			us = maxDurationUS
		}
		r.durationUS = int32(us)
	}

	r.requestBytes = satInt64(q.GetRequestBodyBytes())
	r.responseBytes = satInt64(resp.GetResponseBodyBytes())

	if n := c.GetUpstreamRequestAttemptCount(); n > 0 {
		if n > maxAttempts {
			n = maxAttempts
		}
		r.upstreamAttempts = int16(n)
	}

	r.responseFlags = flagCodes(c.GetResponseFlags())

	if det := resp.GetResponseCodeDetails(); det != "" {
		if detailsRE.MatchString(det) {
			r.details = optString{det, true}
		} else {
			r.details = optString{unrecognized, true}
		}
	}
	r.userAgent = optText(q.GetUserAgent(), maxUAChars)
	r.reqContentType = optText(q.GetRequestHeaders()["content-type"], maxCTChars)
	r.respContentType = optText(resp.GetResponseHeaders()["content-type"], maxCTChars)
	return r, outcomeOK, ""
}

// clientPath returns the filter-state client path if present and usable: an
// Any holding a google.protobuf.StringValue whose value starts with "/".
// Anything else (absent, "-", another type, undecodable bytes) is ignored and
// the caller falls back to original_path / path.
func clientPath(c *datav3.AccessLogCommon) (string, bool) {
	a := c.GetFilterStateObjects()[clientPathKey]
	if a == nil {
		return "", false
	}
	var sv wrapperspb.StringValue
	if err := a.UnmarshalTo(&sv); err != nil {
		return "", false
	}
	v := sv.GetValue()
	if !strings.HasPrefix(v, "/") {
		return "", false
	}
	return v, true
}

func stringValue(s *structpb.Struct, key string) (string, bool) {
	v, ok := s.GetFields()[key]
	if !ok {
		return "", false
	}
	sv, ok := v.GetKind().(*structpb.Value_StringValue)
	if !ok {
		return "", false
	}
	return sv.StringValue, true
}

func optText(s string, n int) optString {
	if s == "" {
		return optString{}
	}
	return optString{truncateRunes(clean(s), n), true}
}

// clean replaces NUL (Postgres text cannot hold it) and any invalid UTF-8
// (defence in depth; proto3 strings are already valid UTF-8) with U+FFFD.
func clean(s string) string {
	if !strings.ContainsRune(s, 0) && utf8.ValidString(s) {
		return s
	}
	var b strings.Builder
	b.Grow(len(s))
	for _, r := range s {
		if r == 0 || r == utf8.RuneError {
			b.WriteRune(utf8.RuneError)
			continue
		}
		b.WriteRune(r)
	}
	return b.String()
}

// truncateRunes cuts s at a rune boundary to at most n characters.
func truncateRunes(s string, n int) string {
	if len(s) <= n {
		return s
	}
	i := 0
	for pos := range s {
		if i == n {
			return s[:pos]
		}
		i++
	}
	return s
}

func satInt64(v uint64) int64 {
	if v > math.MaxInt64 {
		return math.MaxInt64
	}
	return int64(v)
}

// flagCodes maps ResponseFlags to Envoy's short codes, sorted and comma-joined.
func flagCodes(f *datav3.ResponseFlags) string {
	if f == nil {
		return ""
	}
	set := []struct {
		on   bool
		code string
	}{
		{f.GetFailedLocalHealthcheck(), "LH"},
		{f.GetNoHealthyUpstream(), "UH"},
		{f.GetUpstreamRequestTimeout(), "UT"},
		{f.GetLocalReset(), "LR"},
		{f.GetUpstreamRemoteReset(), "UR"},
		{f.GetUpstreamConnectionFailure(), "UF"},
		{f.GetUpstreamConnectionTermination(), "UC"},
		{f.GetUpstreamOverflow(), "UO"},
		{f.GetNoRouteFound(), "NR"},
		{f.GetDelayInjected(), "DI"},
		{f.GetFaultInjected(), "FI"},
		{f.GetRateLimited(), "RL"},
		{f.GetUnauthorizedDetails() != nil, "UAEX"},
		{f.GetRateLimitServiceError(), "RLSE"},
		{f.GetDownstreamConnectionTermination(), "DC"},
		{f.GetUpstreamRetryLimitExceeded(), "URX"},
		{f.GetStreamIdleTimeout(), "SI"},
		{f.GetInvalidEnvoyRequestHeaders(), "IH"},
		{f.GetDownstreamProtocolError(), "DPE"},
		{f.GetUpstreamMaxStreamDurationReached(), "UMSDR"},
		{f.GetResponseFromCacheFilter(), "RFCF"},
		{f.GetNoFilterConfigFound(), "NFCF"},
		{f.GetDurationTimeout(), "DT"},
		{f.GetUpstreamProtocolError(), "UPE"},
		{f.GetNoClusterFound(), "NC"},
		{f.GetOverloadManager(), "OM"},
		{f.GetDnsResolutionFailure(), "DF"},
		{f.GetDownstreamRemoteReset(), "DR"},
	}
	var codes []string
	for _, s := range set {
		if s.on {
			codes = append(codes, s.code)
		}
	}
	sort.Strings(codes)
	return strings.Join(codes, ",")
}
