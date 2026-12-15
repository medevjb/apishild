package main

import (
	"context"
	"net/netip"
	"sort"
	"strconv"
	"time"

	authv3 "github.com/envoyproxy/go-control-plane/envoy/service/auth/v3"
	"google.golang.org/protobuf/types/known/structpb"
)

// Decision table (GATEWAY_CONTRACT §13.9), evaluated top to bottom; the first
// terminal row wins. Every path that is not an explicit allow is a deny or
// "unavailable" (503): there is no fail-open branch.

const (
	jwtMetadataNS  = "envoy.filters.http.jwt_authn"
	jwtPayloadKey  = "jwt_payload"
	apiKeyHeader   = "x-api-key"
	consumerHeader = "x-apishield-consumer-id"
)

type authorizer struct {
	authv3.UnimplementedAuthorizationServer

	store        Store
	pepper       []byte
	webhookKey   []byte
	redisTimeout time.Duration
	now          func() time.Time
	log          *logger
}

// result is filled in as the decision progresses, so a recovered panic still
// logs whatever validated context was known.
type result struct {
	status       int // 200, 401, 429, 503
	reason       string
	requestID    string
	env          string
	route        string
	auth         string
	keyPrefix    string
	consumerID   string
	identityKind string
	whProvider   string
	retryAfter   int64
}

func (r *result) set(status int, reason string) { r.status, r.reason = status, reason }

// Check implements envoy.service.auth.v3.Authorization.
func (a *authorizer) Check(ctx context.Context, req *authv3.CheckRequest) (resp *authv3.CheckResponse, err error) {
	start := time.Now()
	res := &result{}
	defer func() {
		if p := recover(); p != nil {
			res.set(503, "internal_error")
			res.consumerID = ""
			resp = buildResponse(res)
			err = nil
		}
		a.logDecision(res, time.Since(start))
	}()
	a.decide(ctx, req, res)
	return buildResponse(res), nil
}

func (a *authorizer) decide(ctx context.Context, req *authv3.CheckRequest, res *result) {
	attrs := req.GetAttributes()
	httpReq := attrs.GetRequest().GetHttp()
	// §13.6.4 (amended): attributes.request.http.id is Envoy's numeric stream id,
	// not x-request-id (seen in CI). The gateway-generated x-request-id
	// (generate_request_id, preserve_external_request_id=false) is sent via
	// allowed_headers for log correlation only; fall back to the stream id.
	res.requestID = safeRequestID(httpReq.GetHeaders()["x-request-id"])
	if res.requestID == "" {
		res.requestID = safeRequestID(httpReq.GetId())
	}
	a.logCheckRequest(req, res.requestID)

	ce := attrs.GetContextExtensions()
	// For the log only: keep env/route when they match the UUID grammar.
	if uuidRE.MatchString(ce["env"]) {
		res.env = ce["env"]
	}
	if uuidRE.MatchString(ce["route"]) {
		res.route = ce["route"]
	}
	c, ok := parseContext(ce)
	if !ok { // row 1
		res.set(503, "context_invalid")
		return
	}
	res.auth = c.auth
	if c.wh != nil {
		res.whProvider = c.wh.provider // logged on every decision of a webhook route (§16.7)
	}

	var kind, identity string
	if c.auth == "api_key" {
		key := httpReq.GetHeaders()[apiKeyHeader]
		if key == "" { // row 2
			res.set(401, "key_missing")
			return
		}
		if len(key) != keyLen || !keyRE.MatchString(key) { // row 3
			res.set(401, "key_malformed")
			return
		}
		envTag, prefix := keyParts(key)
		res.keyPrefix = prefix
		if envTag != envTagOf(c.env) { // row 4
			res.set(401, "key_wrong_environment")
			return
		}
		// The HMAC is computed before the lookup and compared on every path
		// below, so rows 6-8 differ only at Redis-lookup granularity.
		digest := keyDigest(a.pepper, key)
		rctx, cancel := context.WithTimeout(ctx, a.redisTimeout)
		raw, found, err := a.store.GetRecord(rctx, recordKey(c.env, prefix))
		cancel()
		if err != nil { // row 5
			res.set(503, "redis_unavailable")
			return
		}
		if !found { // row 6
			digestEqual(digest, zeroDigest)
			res.set(401, "key_unknown")
			return
		}
		rec, ok := parseRecord(raw, c.env)
		if !ok { // row 7
			digestEqual(digest, zeroDigest)
			res.set(401, "key_record_invalid")
			return
		}
		if !digestEqual(digest, rec.digest) { // row 8
			res.set(401, "key_digest_mismatch")
			return
		}
		if rec.expiresAt != nil && *rec.expiresAt <= a.now().Unix() { // row 9
			res.set(401, "key_expired")
			return
		}
		res.consumerID = rec.consumerID
		kind, identity = "consumer", rec.consumerID
	}

	if c.auth == "jwt" && c.rl != nil && c.rl.keyBy == "consumer" {
		payload := jwtPayload(attrs.GetMetadataContext().GetFilterMetadata())
		if payload == nil { // row 10
			res.set(503, "jwt_metadata_missing")
			return
		}
		iss, okI := stringField(payload, "iss")
		sub, okS := stringField(payload, "sub")
		if !okI || !okS { // row 11
			res.set(401, "jwt_identity_missing")
			return
		}
		kind, identity = "jwt", jwtIdentity(iss, sub)
	}

	if c.wh != nil { // rows W1-W11 (§16.7)
		// raw_body is read only on webhook routes and never logged (§16.3).
		if !a.verifyWebhook(ctx, c, httpReq.GetHeaders(), httpReq.GetRawBody(), res) {
			return
		}
	}

	if c.rl == nil { // row 12 (auth=api_key, auth=jwt or a webhook route without rl_*)
		res.identityKind = kind
		res.set(200, "ok")
		return
	}

	if c.rl.keyBy == "ip" {
		addr, err := netip.ParseAddr(attrs.GetSource().GetAddress().GetSocketAddress().GetAddress())
		if err != nil { // row 13
			res.set(503, "context_invalid")
			return
		}
		kind, identity = "ip", addr.WithZone("").Unmap().String()
	}
	res.identityKind = kind

	wStart, ttl := window(a.now().UnixMilli(), c.rl.windowS)
	rctx, cancel := context.WithTimeout(ctx, a.redisTimeout)
	count, pttl, err := a.store.Hit(rctx, rlKey(c.env, c.route, c.rl.policy, kind, identity, wStart), ttl)
	cancel()
	if err != nil { // row 14
		res.set(503, "redis_unavailable")
		return
	}
	if count > c.rl.limit { // row 15
		res.retryAfter = retryAfter(pttl)
		res.set(429, "rate_limited")
		return
	}
	res.set(200, "ok") // row 16
}

// jwtPayload returns the verified payload written by jwt_authn
// (payload_in_metadata = "jwt_payload"), or nil.
func jwtPayload(fm map[string]*structpb.Struct) *structpb.Struct {
	ns := fm[jwtMetadataNS]
	if ns == nil {
		return nil
	}
	v, ok := ns.GetFields()[jwtPayloadKey]
	if !ok {
		return nil
	}
	return v.GetStructValue()
}

// stringField returns a non-empty JSON string claim.
func stringField(s *structpb.Struct, name string) (string, bool) {
	v, ok := s.GetFields()[name]
	if !ok {
		return "", false
	}
	sv, ok := v.GetKind().(*structpb.Value_StringValue)
	if !ok || sv.StringValue == "" {
		return "", false
	}
	return sv.StringValue, true
}

func (a *authorizer) logDecision(res *result, d time.Duration) {
	lv := levelInfo
	decision := "deny"
	if res.status == 200 {
		lv, decision = levelDebug, "allow"
	}
	if !a.log.enabled(lv) {
		return
	}
	a.log.write(decisionLine{
		TS: a.log.ts(), Level: levelNames[lv], Msg: "decision",
		RequestID: res.requestID, Env: res.env, Route: res.route,
		Decision: decision, Status: res.status, Reason: res.reason, Auth: res.auth,
		KeyPrefix: res.keyPrefix, ConsumerID: res.consumerID, IdentityKind: res.identityKind,
		WhProvider: res.whProvider, DurationUS: d.Microseconds(),
	})
}

func (a *authorizer) logCheckRequest(req *authv3.CheckRequest, requestID string) {
	if !a.log.enabled(levelDebug) {
		return
	}
	attrs := req.GetAttributes()
	names := make([]string, 0, len(attrs.GetRequest().GetHttp().GetHeaders()))
	for k := range attrs.GetRequest().GetHttp().GetHeaders() {
		names = append(names, k)
	}
	sort.Strings(names)
	ns := []string{}
	for k := range attrs.GetMetadataContext().GetFilterMetadata() {
		ns = append(ns, k)
	}
	sort.Strings(ns)
	a.log.write(checkRequestLine{
		TS: a.log.ts(), Level: "debug", Msg: "check_request", RequestID: requestID,
		HeaderNames:   names,
		SourcePresent: attrs.GetSource().GetAddress().GetSocketAddress().GetAddress() != "",
		MetadataNS:    ns,
	})
}

// retryAfterHeader formats the Retry-After value.
func retryAfterHeader(s int64) string { return strconv.FormatInt(s, 10) }
