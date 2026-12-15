package main

import (
	"bytes"
	"context"
	"crypto/aes"
	"crypto/cipher"
	"crypto/hmac"
	"crypto/sha256"
	"crypto/subtle"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"io"
	"regexp"
	"strconv"
	"strings"
)

// Webhook signature verification (GATEWAY_CONTRACT §16.4, §16.5, §16.7;
// ADR-0019). Only stdlib crypto. Nothing in this file logs or returns a header
// value, the body, a secret, a MAC or the replay key: the only output is a
// decision-table reason.
//
// WH-02: every MAC comparison in this file goes through hmac.Equal (see
// webhook_ast_test.go, which fails on any other comparison of byte slices or
// strings that could carry signature material).

const (
	maxSignatureHeader = 4096 // §16.4: a longer header value is malformed
	maxCandidates      = 8    // §16.4: at most 8 v1 signatures
	macLen             = sha256.Size
	gcmNonceLen        = 12
	gcmTagLen          = 16
	minSealedLen       = gcmNonceLen + 1 + gcmTagLen // 29 (§16.5)
	maxSealedLen       = 1024
	whsecRecordFields  = 5
	whsecSecretFields  = 3
	standardSecretPfx  = "whsec_"
	minStandardKeyLen  = 24
	maxStandardKeyLen  = 64
)

// Header names as they arrive in the Check (lower case, §16.1).
const (
	hdrGitHubSig    = "x-hub-signature-256"
	hdrStripeSig    = "stripe-signature"
	hdrSlackSig     = "x-slack-signature"
	hdrSlackTS      = "x-slack-request-timestamp"
	hdrStandardID   = "webhook-id"
	hdrStandardTS   = "webhook-timestamp"
	hdrStandardSigs = "webhook-signature"
)

// tsRE: Unix seconds, 1-10 digits, no sign, no leading zero (§16.4).
var tsRE = regexp.MustCompile(`^[1-9][0-9]{0,9}$`)

// hex64RE: exactly 64 lower- or upper-case hex digits.
var hex64RE = regexp.MustCompile(`^[0-9a-fA-F]{64}$`)

// standardIDRE: 1-256 printable ASCII bytes, no space, no '.'.
var standardIDRE = regexp.MustCompile(`^[\x21-\x2d\x2f-\x7e]{1,256}$`)

// signedRequest is a parsed signature header set: the candidate MACs, the
// bytes that precede the body in the signed message, and the timestamp.
type signedRequest struct {
	candidates [][]byte
	prefix     []byte // signed bytes = prefix || body
	ts         int64  // 0 for github
}

// parseSignature applies the §16.4 grammar for provider. reason is "" on
// success, else wh_signature_missing (W1) or wh_signature_malformed (W2).
// It never touches Redis, so unsigned junk costs no round trip (ADR-0019 §9).
func parseSignature(provider string, h map[string]string) (*signedRequest, string) {
	var required []string
	switch provider {
	case providerGitHub:
		required = []string{hdrGitHubSig}
	case providerStripe:
		required = []string{hdrStripeSig}
	case providerSlack:
		required = []string{hdrSlackTS, hdrSlackSig}
	case providerStandard:
		required = []string{hdrStandardID, hdrStandardTS, hdrStandardSigs}
	default:
		return nil, "wh_signature_malformed" // unreachable: parseContext checked the provider
	}
	for _, k := range required { // W1
		if h[k] == "" {
			return nil, "wh_signature_missing"
		}
	}
	for _, k := range required { // W2: length cap before any parsing
		if len(h[k]) > maxSignatureHeader {
			return nil, "wh_signature_malformed"
		}
	}
	var sr *signedRequest
	switch provider {
	case providerGitHub:
		sr = parseGitHub(h[hdrGitHubSig])
	case providerStripe:
		sr = parseStripe(h[hdrStripeSig])
	case providerSlack:
		sr = parseSlack(h[hdrSlackTS], h[hdrSlackSig])
	case providerStandard:
		sr = parseStandard(h[hdrStandardID], h[hdrStandardTS], h[hdrStandardSigs])
	}
	if sr == nil {
		return nil, "wh_signature_malformed"
	}
	return sr, ""
}

// prefixedHex decodes "<prefix><64 hex>" (one value; a comma-joined duplicate
// fails the length/grammar check).
func prefixedHex(v, prefix string) []byte {
	if !strings.HasPrefix(v, prefix) || !hex64RE.MatchString(v[len(prefix):]) {
		return nil
	}
	b, err := hex.DecodeString(v[len(prefix):])
	if err != nil {
		return nil
	}
	return b
}

func parseTS(v string) (int64, bool) {
	if !tsRE.MatchString(v) {
		return 0, false
	}
	n, err := strconv.ParseInt(v, 10, 64)
	return n, err == nil
}

// github: X-Hub-Signature-256: sha256=<hex> over the body.
func parseGitHub(v string) *signedRequest {
	mac := prefixedHex(v, "sha256=")
	if mac == nil {
		return nil
	}
	return &signedRequest{candidates: [][]byte{mac}}
}

// stripe: Stripe-Signature: comma-separated key=value elements (split at the
// first '='); exactly one t; every v1 hex; other keys ignored; 1..8 v1.
// Signed bytes: t + "." + body.
func parseStripe(v string) *signedRequest {
	var ts string
	tCount := 0
	var cands [][]byte
	for _, el := range strings.Split(v, ",") {
		k, val, ok := strings.Cut(el, "=")
		if !ok {
			return nil
		}
		switch k {
		case "t":
			tCount++
			ts = val
		case "v1":
			mac := prefixedHex(val, "")
			if mac == nil {
				return nil
			}
			cands = append(cands, mac)
		}
	}
	if tCount != 1 || len(cands) < 1 || len(cands) > maxCandidates {
		return nil
	}
	n, ok := parseTS(ts)
	if !ok {
		return nil
	}
	return &signedRequest{candidates: cands, prefix: []byte(ts + "."), ts: n}
}

// slack: X-Slack-Signature: v0=<hex> over "v0:" + ts + ":" + body.
func parseSlack(tsv, sig string) *signedRequest {
	n, ok := parseTS(tsv)
	if !ok {
		return nil
	}
	mac := prefixedHex(sig, "v0=")
	if mac == nil {
		return nil
	}
	return &signedRequest{candidates: [][]byte{mac}, prefix: []byte("v0:" + tsv + ":"), ts: n}
}

// standard_webhooks: webhook-signature is space-separated "<version>,<sig>"
// elements; v1 signatures are padded standard base64 of 32 bytes; other
// versions are ignored; 1..8 v1. Signed bytes: id + "." + ts + "." + body.
func parseStandard(id, tsv, sigs string) *signedRequest {
	if !standardIDRE.MatchString(id) {
		return nil
	}
	n, ok := parseTS(tsv)
	if !ok {
		return nil
	}
	var cands [][]byte
	for _, el := range strings.Split(sigs, " ") {
		ver, val, ok := strings.Cut(el, ",")
		if !ok || ver == "" {
			return nil
		}
		if ver != "v1" {
			continue // unknown versions are ignored (spec)
		}
		mac, err := base64.StdEncoding.Strict().DecodeString(val)
		if err != nil || len(mac) != macLen {
			return nil
		}
		cands = append(cands, mac)
	}
	if len(cands) < 1 || len(cands) > maxCandidates {
		return nil
	}
	return &signedRequest{candidates: cands, prefix: []byte(id + "." + tsv + "."), ts: n}
}

// ---------------------------------------------------------------- record

func whsecKey(env, policy string) string { return "whsec:" + env + ":" + policy }

func whsecAAD(env, policy, secretID string) []byte {
	return []byte("apishield:whsec:v1:" + env + ":" + policy + ":" + secretID)
}

type sealedSecret struct {
	id       string
	sealed   []byte // nonce || ciphertext || tag
	notAfter *int64
}

// parseWhsecRecord accepts a record only with exactly the §16.5 members and
// types, v = 1, env/policy/provider equal to the context, and 1..2 secrets
// each {id: uuid, key: base64 of 29..1024 bytes, not_after: int|null}.
// Anything else is wh_record_invalid (W6).
func parseWhsecRecord(raw string, env string, wh *webhookPolicy) ([]sealedSecret, bool) {
	dec := json.NewDecoder(strings.NewReader(raw))
	dec.UseNumber()
	var m map[string]any
	if err := dec.Decode(&m); err != nil || m == nil {
		return nil, false
	}
	if _, err := dec.Token(); err != io.EOF {
		return nil, false // trailing data
	}
	if len(m) != whsecRecordFields || !isIntLiteral(m["v"], 1) {
		return nil, false
	}
	if e, ok := m["env"].(string); !ok || e != env {
		return nil, false
	}
	if p, ok := m["policy"].(string); !ok || p != wh.policy {
		return nil, false
	}
	if p, ok := m["provider"].(string); !ok || p != wh.provider {
		return nil, false
	}
	list, ok := m["secrets"].([]any)
	if !ok || len(list) < 1 || len(list) > 2 {
		return nil, false
	}
	out := make([]sealedSecret, 0, len(list))
	for _, item := range list {
		sm, ok := item.(map[string]any)
		if !ok || len(sm) != whsecSecretFields {
			return nil, false
		}
		id, ok := sm["id"].(string)
		if !ok || !uuidRE.MatchString(id) {
			return nil, false
		}
		k, ok := sm["key"].(string)
		if !ok {
			return nil, false
		}
		sealed, err := base64.StdEncoding.Strict().DecodeString(k)
		if err != nil || len(sealed) < minSealedLen || len(sealed) > maxSealedLen {
			return nil, false
		}
		na, present := sm["not_after"]
		if !present {
			return nil, false
		}
		s := sealedSecret{id: id, sealed: sealed}
		if na != nil {
			n, ok := na.(json.Number)
			if !ok {
				return nil, false
			}
			v, err := strconv.ParseInt(n.String(), 10, 64)
			if err != nil || strconv.FormatInt(v, 10) != n.String() {
				return nil, false // floats, exponents, leading zeros, "-0"
			}
			s.notAfter = &v
		}
		out = append(out, s)
	}
	return out, true
}

// openSecret decrypts one sealed secret (AES-256-GCM, AAD bound to env,
// policy and secret id). ok=false on any failure.
func openSecret(key []byte, env, policy string, s sealedSecret) ([]byte, bool) {
	block, err := aes.NewCipher(key)
	if err != nil {
		return nil, false
	}
	gcm, err := cipher.NewGCM(block)
	if err != nil {
		return nil, false
	}
	pt, err := gcm.Open(nil, s.sealed[:gcmNonceLen], s.sealed[gcmNonceLen:], whsecAAD(env, policy, s.id))
	if err != nil {
		return nil, false
	}
	return pt, true
}

// hmacKey turns a decrypted secret into the HMAC key for provider (§16.4):
// the secret string's bytes, except standard_webhooks (base64 after whsec_,
// 24..64 bytes). ok=false only for an undecodable standard_webhooks secret.
func hmacKey(provider string, secret []byte) ([]byte, bool) {
	if provider != providerStandard {
		return secret, true
	}
	if !bytes.HasPrefix(secret, []byte(standardSecretPfx)) {
		return nil, false
	}
	enc := secret[len(standardSecretPfx):]
	k := make([]byte, base64.StdEncoding.DecodedLen(len(enc)))
	n, err := base64.StdEncoding.Strict().Decode(k, enc)
	if err != nil || n < minStandardKeyLen || n > maxStandardKeyLen {
		return nil, false
	}
	return k[:n], true
}

func computeMAC(key, prefix, body []byte) []byte {
	m := hmac.New(sha256.New, key)
	m.Write(prefix)
	m.Write(body)
	return m.Sum(nil)
}

// matchSignatures compares every (key, candidate) pair with hmac.Equal, with
// no early exit, and returns whether any pair matched plus the matched MAC
// (copied without a data-dependent branch). WH-02.
func matchSignatures(keys [][]byte, sr *signedRequest, body []byte) (bool, []byte) {
	matched := make([]byte, macLen)
	found := 0
	for _, k := range keys {
		mac := computeMAC(k, sr.prefix, body)
		for _, c := range sr.candidates {
			eq := 0
			if hmac.Equal(mac, c) {
				eq = 1
			}
			subtle.ConstantTimeCopy(eq, matched, mac)
			found |= eq
		}
	}
	return found == 1, matched
}

// replayKey: whreplay:v1:{env}:{route}:{policy}:{hex(sha256(matched MAC))}.
func replayKey(env, route, policy string, mac []byte) string {
	h := sha256.Sum256(mac)
	return "whreplay:v1:" + env + ":" + route + ":" + policy + ":" + hex.EncodeToString(h[:])
}

func wipe(b []byte) {
	for i := range b {
		b[i] = 0
	}
}

func absDiff(a, b int64) int64 {
	if a > b {
		return a - b
	}
	return b - a
}

// verifyWebhook evaluates decision rows W1-W11 (§16.7). It returns true when
// the request may continue to row 12; otherwise res holds the terminal row.
func (a *authorizer) verifyWebhook(ctx context.Context, c routeContext, headers map[string]string, body []byte, res *result) bool {
	wh := c.wh
	sr, reason := parseSignature(wh.provider, headers)
	if reason != "" { // W1, W2
		res.set(401, reason)
		return false
	}
	now := a.now().Unix()
	if wh.provider != providerGitHub && absDiff(now, sr.ts) > wh.toleranceS { // W3
		res.set(401, "wh_timestamp_out_of_window")
		return false
	}

	rctx, cancel := context.WithTimeout(ctx, a.redisTimeout)
	raw, found, err := a.store.GetRecord(rctx, whsecKey(c.env, wh.policy))
	cancel()
	if err != nil { // W4
		res.set(503, "redis_unavailable")
		return false
	}
	if !found { // W5
		res.set(401, "wh_secret_missing")
		return false
	}
	secrets, ok := parseWhsecRecord(raw, c.env, wh)
	if !ok { // W6
		res.set(401, "wh_record_invalid")
		return false
	}
	var keys [][]byte
	var plain [][]byte
	defer func() {
		for _, p := range plain {
			wipe(p)
		}
		for _, k := range keys {
			wipe(k)
		}
	}()
	usable := 0
	for _, s := range secrets {
		if s.notAfter != nil && *s.notAfter <= now {
			continue
		}
		usable++
		pt, ok := openSecret(a.webhookKey, c.env, wh.policy, s)
		if !ok { // W8
			res.set(503, "wh_secret_undecryptable")
			return false
		}
		plain = append(plain, pt)
		k, ok := hmacKey(wh.provider, pt)
		if !ok { // W8 (standard_webhooks secret does not decode)
			res.set(503, "wh_secret_undecryptable")
			return false
		}
		if wh.provider == providerStandard {
			keys = append(keys, k)
		} else {
			keys = append(keys, append([]byte(nil), k...))
		}
	}
	if usable == 0 { // W7
		res.set(401, "wh_secret_missing")
		return false
	}
	ok, matched := matchSignatures(keys, sr, body)
	if !ok { // W9
		res.set(401, "wh_signature_mismatch")
		return false
	}
	if wh.provider == providerGitHub {
		return true // GitHub signs no timestamp: no replay protection (ADR-0019 §6)
	}
	rctx, cancel = context.WithTimeout(ctx, a.redisTimeout)
	set, err := a.store.SetNX(rctx, replayKey(c.env, c.route, wh.policy, matched), 2*wh.toleranceS*1000)
	cancel()
	if err != nil { // W10
		res.set(503, "redis_unavailable")
		return false
	}
	if !set { // W11
		res.set(401, "wh_replayed")
		return false
	}
	return true
}
