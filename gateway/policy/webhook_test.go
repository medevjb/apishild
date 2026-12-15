package main

import (
	"bytes"
	"context"
	"crypto/aes"
	"crypto/cipher"
	"crypto/hmac"
	"crypto/rand"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"strconv"
	"strings"
	"testing"
	"time"

	authv3 "github.com/envoyproxy/go-control-plane/envoy/service/auth/v3"
)

// WH-01, WH-03, WH-13 (unit side) and WH-14: one test per GATEWAY_CONTRACT
// §16.7 decision row W1-W11 against the fault-injecting store, plus the
// published GitHub and Slack vectors and the §16.5 cross-language vector.
// The signers and the sealer below are written against the contract with
// crypto/hmac and crypto/cipher directly; they do not call the code under test.

const (
	tWhPolicy  = "01938f4e-1a00-7000-8000-00000000e001"
	tWhPolicy2 = "01938f4e-1a00-7000-8000-00000000e002"
	tWhSec1    = "01938f4e-1a00-7000-8000-00000000e101"
	tWhSec2    = "01938f4e-1a00-7000-8000-00000000e102"
)

// Canary secrets: none of them may ever appear in a log line.
const (
	tGitHubSecret = "CANARYgithubSecretValue-0001"
	tStripeSecret = "whsec_CANARYstripeSecretValue0001"
	tSlackSecret  = "CANARYslackSecret0000000000000001"
)

// tStandardKey is the decoded Standard Webhooks key; tStandardSecret its
// whsec_ form (32 random-looking bytes, fixed for reproducibility).
var (
	tStandardKey    = bytes.Repeat([]byte{0xc3, 0x7e, 0x01, 0xa9}, 8)
	tStandardSecret = "whsec_" + base64.StdEncoding.EncodeToString(tStandardKey)
)

func providerSecret(provider string) string {
	switch provider {
	case providerGitHub:
		return tGitHubSecret
	case providerStripe:
		return tStripeSecret
	case providerSlack:
		return tSlackSecret
	}
	return tStandardSecret
}

func tMAC(key []byte, parts ...[]byte) []byte {
	m := hmac.New(sha256.New, key)
	for _, p := range parts {
		m.Write(p)
	}
	return m.Sum(nil)
}

func ts(n int64) string { return strconv.FormatInt(n, 10) }

// signedHeaders returns valid signature headers for provider over body at ts.
func signedHeaders(provider, secret string, at int64, body []byte) map[string]string {
	t := ts(at)
	switch provider {
	case providerGitHub:
		return map[string]string{"x-hub-signature-256": "sha256=" + hex.EncodeToString(tMAC([]byte(secret), body))}
	case providerStripe:
		return map[string]string{"stripe-signature": "t=" + t + ",v1=" + hex.EncodeToString(tMAC([]byte(secret), []byte(t+"."), body))}
	case providerSlack:
		return map[string]string{
			"x-slack-request-timestamp": t,
			"x-slack-signature":         "v0=" + hex.EncodeToString(tMAC([]byte(secret), []byte("v0:"+t+":"), body)),
		}
	}
	key, err := base64.StdEncoding.DecodeString(strings.TrimPrefix(secret, "whsec_"))
	if err != nil {
		panic(err)
	}
	return map[string]string{
		"webhook-id":        "msg_2KWPBgLlAfxdpx2AI54pPJ85f4W",
		"webhook-timestamp": t,
		"webhook-signature": "v1," + base64.StdEncoding.EncodeToString(tMAC(key, []byte("msg_2KWPBgLlAfxdpx2AI54pPJ85f4W."+t+"."), body)),
	}
}

// seal is an independent §16.5 sealer: AES-256-GCM, AAD
// apishield:whsec:v1:{env}:{policy}:{secret id}, base64(nonce||ct||tag).
func seal(t *testing.T, key []byte, env, policy, id, secret string, nonce []byte) string {
	t.Helper()
	block, err := aes.NewCipher(key)
	if err != nil {
		t.Fatal(err)
	}
	gcm, err := cipher.NewGCM(block)
	if err != nil {
		t.Fatal(err)
	}
	if nonce == nil {
		nonce = make([]byte, 12)
		if _, err := rand.Read(nonce); err != nil {
			t.Fatal(err)
		}
	}
	aad := []byte("apishield:whsec:v1:" + env + ":" + policy + ":" + id)
	return base64.StdEncoding.EncodeToString(gcm.Seal(append([]byte(nil), nonce...), nonce, []byte(secret), aad))
}

type tWhSecret struct {
	id       string
	secret   string
	notAfter *int64
}

// whRecord builds the canonical §16.5 record for (tEnv, policy, provider).
func whRecord(t *testing.T, policy, provider string, secrets ...tWhSecret) string {
	t.Helper()
	list := []any{}
	for _, s := range secrets {
		list = append(list, map[string]any{"id": s.id, "key": seal(t, tWebhookKey, tEnv, policy, s.id, s.secret, nil), "not_after": s.notAfter})
	}
	return mustJSON(t, map[string]any{"env": tEnv, "policy": policy, "provider": provider, "secrets": list, "v": 1})
}

func mustJSON(t *testing.T, v any) string {
	t.Helper()
	b, err := json.Marshal(v)
	if err != nil {
		t.Fatal(err)
	}
	return string(b)
}

func whsecRedisKey(policy string) string { return "whsec:" + tEnv + ":" + policy }

// whStore holds a valid record for provider with its canary secret.
func whStore(t *testing.T, provider string) *fakeStore {
	s := newFakeStore()
	s.records[whsecRedisKey(tWhPolicy)] = whRecord(t, tWhPolicy, provider, tWhSecret{id: tWhSec1, secret: providerSecret(provider)})
	return s
}

func ctxWebhook(provider, auth string) map[string]string {
	ce := map[string]string{"env": tEnv, "route": tRoute, "auth": auth, "wh_policy": tWhPolicy, "wh_provider": provider}
	if provider != providerGitHub {
		ce["wh_tolerance_s"] = "300"
	}
	return ce
}

func withBody(b []byte) reqOpt {
	return func(r *authv3.CheckRequest) { r.Attributes.Request.Http.RawBody = b }
}

// hookReq is a webhook Check with signature headers h and raw_body body.
func hookReq(provider string, h map[string]string, body []byte) *authv3.CheckRequest {
	return checkReq(ctxWebhook(provider, "none"), withHeaders(h), withBody(body))
}

var allProviders = []string{providerGitHub, providerStripe, providerSlack, providerStandard}

var tBody = []byte("{\"id\":\"evt_1\",\"type\":\"ping\"}\r\n")

func assertWH(t *testing.T, s *fakeStore, req *authv3.CheckRequest, status int, reason string) decisionLine {
	t.Helper()
	resp, d, _ := run(t, s, req)
	if got := httpStatus(t, resp); got != status {
		t.Fatalf("status %d, want %d (reason %q)", got, status, d.Reason)
	}
	if d.Reason != reason || d.Status != status {
		t.Fatalf("logged reason/status %q/%d, want %q/%d", d.Reason, d.Status, reason, status)
	}
	if d.WhProvider != req.GetAttributes().GetContextExtensions()["wh_provider"] {
		t.Fatalf("wh_provider log field %q", d.WhProvider)
	}
	if status == 401 && resp.GetDeniedResponse().GetBody() != bodyUnauthorized {
		t.Fatalf("401 body %q is not the uniform §13.7.4 body", resp.GetDeniedResponse().GetBody())
	}
	if status == 503 && resp.GetDeniedResponse().GetBody() != bodyUnavailable {
		t.Fatalf("503 body %q", resp.GetDeniedResponse().GetBody())
	}
	if status == 200 && len(resp.GetOkResponse().GetHeaders()) != 0 && req.GetAttributes().GetContextExtensions()["auth"] != "api_key" {
		t.Fatalf("allow on a webhook route set headers: %v", resp.GetOkResponse().GetHeaders())
	}
	return d
}

// Every provider: a correctly signed delivery is allowed (row 12).
func TestWebhookAllowEachProvider(t *testing.T) {
	for _, p := range allProviders {
		t.Run(p, func(t *testing.T) {
			s := whStore(t, p)
			assertWH(t, s, hookReq(p, signedHeaders(p, providerSecret(p), tNowUnix, tBody), tBody), 200, "ok")
			if s.gets != 1 || s.hits != 0 {
				t.Fatalf("gets=%d hits=%d", s.gets, s.hits)
			}
			wantSets := 1
			if p == providerGitHub {
				wantSets = 0 // GitHub signs no timestamp: no replay marker (ADR-0019 §6)
			}
			if len(s.setKeys) != wantSets {
				t.Fatalf("replay SETs %v", s.setKeys)
			}
		})
	}
}

// WH-01 (unit): GitHub's published example ("Validating webhook deliveries").
func TestWH01GitHubPublishedVector(t *testing.T) {
	const secret = "It's a Secret to Everybody"
	body := []byte("Hello, World!")
	const sig = "sha256=757107ea0eb2509fc211221cce984b8a37570b6d7586c22c46f4379c8b043e17"
	if got := "sha256=" + hex.EncodeToString(tMAC([]byte(secret), body)); got != sig {
		t.Fatalf("test signer disagrees with GitHub's vector: %s", got)
	}
	s := newFakeStore()
	s.records[whsecRedisKey(tWhPolicy)] = whRecord(t, tWhPolicy, providerGitHub, tWhSecret{id: tWhSec1, secret: secret})
	assertWH(t, s, hookReq(providerGitHub, map[string]string{"x-hub-signature-256": sig}, body), 200, "ok")
	// Upper-case hex is accepted (§16.4), a one-byte body change is not.
	assertWH(t, s, hookReq(providerGitHub, map[string]string{"x-hub-signature-256": "sha256=" + strings.ToUpper(sig[7:])}, body), 200, "ok")
	assertWH(t, s, hookReq(providerGitHub, map[string]string{"x-hub-signature-256": sig}, []byte("Hello, World?")), 401, "wh_signature_mismatch")
}

// WH-01 (unit): Slack's documented example ("Verifying requests from Slack",
// docs.slack.dev, fetched 2026-12-09): signing secret, timestamp 1531420618,
// the full slash-command body, expected v0 signature.
func TestWH01SlackDocumentedVector(t *testing.T) {
	const secret = "8f742231b10e8888abcd99yyyzzz85a5"
	const at = int64(1531420618)
	body := []byte("token=xyzz0WbapA4vBCDEFasx0q6G&team_id=T1DC2JH3J&team_domain=testteamnow&channel_id=G8PSS9T3V&channel_name=foobar&user_id=U2CERLKJA&user_name=roadrunner&command=%2Fwebhook-collect&text=&response_url=https%3A%2F%2Fhooks.slack.com%2Fcommands%2FT1DC2JH3J%2F397700885554%2F96rGlfmibIGlgcZRskXaIFfN&trigger_id=398738663015.47445629121.803a0bc887a14d10d2c447fce8b6703c")
	const sig = "v0=a2114d57b48eac39b9ad189dd8316235a7b4a8d21a10bd27519666489c69b503"
	s := newFakeStore()
	s.records[whsecRedisKey(tWhPolicy)] = whRecord(t, tWhPolicy, providerSlack, tWhSecret{id: tWhSec1, secret: secret})
	var out bytes.Buffer
	a := newTestAuthorizer(s, &out)
	a.now = func() time.Time { return time.Unix(at+5, 0) }
	h := map[string]string{"x-slack-request-timestamp": ts(at), "x-slack-signature": sig}
	resp, err := a.Check(context.Background(), hookReq(providerSlack, h, body))
	if err != nil || httpStatus(t, resp) != 200 {
		t.Fatalf("Slack's documented request denied: %v %s", err, out.String())
	}
	if len(s.setKeys) != 1 || s.setTTLs[0] != 600_000 {
		t.Fatalf("replay marker %v %v (want one key, PX 2 x 300 x 1000)", s.setKeys, s.setTTLs)
	}
	// One byte of the body changed → mismatch.
	body[len(body)-1] ^= 1
	resp, _ = a.Check(context.Background(), hookReq(providerSlack, h, body))
	if httpStatus(t, resp) != 401 || lastDecision(t, &out).Reason != "wh_signature_mismatch" {
		t.Fatalf("modified body: %v", lastDecision(t, &out))
	}
}

// §16.5 cross-language test vector (the backend's PHP sealer asserts the
// same bytes): seal with the injected nonce gives exactly `key`, and the
// policy service's opener returns GitHub's documented secret.
func TestWhsecCrossLanguageVector(t *testing.T) {
	key, _ := hex.DecodeString("000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f")
	const (
		env    = "0190a1b2-0000-7000-8000-000000000001"
		policy = "0190a1b2-0000-7000-8000-000000000002"
		id     = "0190a1b2-0000-7000-8000-000000000003"
		want   = "oKGio6Slpqeoqaqrr2xbXmWqIuwHBvW2c1q0sVDpL3XgziAD+Hc4ZCAh+t3G8vXr6Yok56g9"
	)
	nonce, _ := hex.DecodeString("a0a1a2a3a4a5a6a7a8a9aaab")
	if got := string(whsecAAD(env, policy, id)); got != "apishield:whsec:v1:0190a1b2-0000-7000-8000-000000000001:0190a1b2-0000-7000-8000-000000000002:0190a1b2-0000-7000-8000-000000000003" {
		t.Fatalf("AAD %q", got)
	}
	if got := seal(t, key, env, policy, id, "It's a Secret to Everybody", nonce); got != want {
		t.Fatalf("sealed %s, want %s", got, want)
	}
	sealed, _ := base64.StdEncoding.DecodeString(want)
	pt, ok := openSecret(key, env, policy, sealedSecret{id: id, sealed: sealed})
	if !ok || string(pt) != "It's a Secret to Everybody" {
		t.Fatalf("open: %v %q", ok, pt)
	}
	// Any other AAD component or key fails to open.
	for _, c := range [][3]string{{policy, policy, id}, {env, env, id}, {env, policy, policy}} {
		if _, ok := openSecret(key, c[0], c[1], sealedSecret{id: c[2], sealed: sealed}); ok {
			t.Fatalf("opened with AAD %v", c)
		}
	}
	other := bytes.Repeat([]byte{1}, 32)
	if _, ok := openSecret(other, env, policy, sealedSecret{id: id, sealed: sealed}); ok {
		t.Fatal("opened under another key")
	}
	// Fingerprint (DOMAIN_MODEL §8.2), computed by the backend; asserted here
	// so both sides share one vector.
	if fp := hex.EncodeToString(tMAC(key, []byte("fingerprint:It's a Secret to Everybody")))[:8]; fp != "98f9487c" {
		t.Fatalf("fingerprint %s", fp)
	}
	// The record carrying the vector verifies GitHub's published signature.
	s := newFakeStore()
	s.records["whsec:"+env+":"+policy] = mustJSON(t, map[string]any{"env": env, "policy": policy, "provider": "github",
		"secrets": []any{map[string]any{"id": id, "key": want, "not_after": nil}}, "v": 1})
	var out bytes.Buffer
	a := newTestAuthorizer(s, &out)
	a.webhookKey = key
	ce := map[string]string{"env": env, "route": tRoute, "auth": "none", "wh_policy": policy, "wh_provider": "github"}
	resp, _ := a.Check(context.Background(), checkReq(ce, withBody([]byte("Hello, World!")),
		withHeaders(map[string]string{"x-hub-signature-256": "sha256=757107ea0eb2509fc211221cce984b8a37570b6d7586c22c46f4379c8b043e17"})))
	if httpStatus(t, resp) != 200 {
		t.Fatalf("vector record denied: %s", out.String())
	}
}

// Context (§16.3): invalid wh_* combinations → 503 context_invalid, no Redis.
func TestRow01WebhookContextInvalid(t *testing.T) {
	cases := map[string]map[string]string{}
	del := func(ce map[string]string, k string) map[string]string {
		delete(ce, k)
		return ce
	}
	set := func(ce map[string]string, k, v string) map[string]string {
		ce[k] = v
		return ce
	}
	cases["wh_policy only"] = del(del(ctxWebhook(providerStripe, "none"), "wh_provider"), "wh_tolerance_s")
	cases["wh_provider only"] = del(ctxWebhook(providerGitHub, "none"), "wh_policy")
	cases["tolerance only"] = map[string]string{"env": tEnv, "route": tRoute, "auth": "api_key", "wh_tolerance_s": "300"}
	cases["stripe without tolerance"] = del(ctxWebhook(providerStripe, "none"), "wh_tolerance_s")
	cases["slack without tolerance"] = del(ctxWebhook(providerSlack, "none"), "wh_tolerance_s")
	cases["standard without tolerance"] = del(ctxWebhook(providerStandard, "none"), "wh_tolerance_s")
	cases["github with tolerance"] = set(ctxWebhook(providerGitHub, "none"), "wh_tolerance_s", "300")
	cases["unknown provider"] = set(ctxWebhook(providerStripe, "none"), "wh_provider", "generic")
	cases["upper provider"] = set(ctxWebhook(providerStripe, "none"), "wh_provider", "Stripe")
	cases["bad wh_policy"] = set(ctxWebhook(providerStripe, "none"), "wh_policy", strings.ToUpper(tWhPolicy))
	cases["tolerance 29"] = set(ctxWebhook(providerStripe, "none"), "wh_tolerance_s", "29")
	cases["tolerance 3601"] = set(ctxWebhook(providerStripe, "none"), "wh_tolerance_s", "3601")
	cases["tolerance leading zero"] = set(ctxWebhook(providerStripe, "none"), "wh_tolerance_s", "0300")
	cases["tolerance signed"] = set(ctxWebhook(providerStripe, "none"), "wh_tolerance_s", "+300")
	cases["tolerance empty"] = set(ctxWebhook(providerStripe, "none"), "wh_tolerance_s", "")
	cases["consumer rl with auth none"] = withRL(ctxWebhook(providerStripe, "none"), "5", "60", "consumer")
	cases["auth none, neither rl nor wh"] = map[string]string{"env": tEnv, "route": tRoute, "auth": "none"}
	// §16.3 amendment: the webhook filter's context is auth=none with no rl_*.
	cases["wh with ip rl"] = withRL(ctxWebhook(providerStripe, "none"), "5", "60", "ip")
	cases["wh with api_key"] = ctxWebhook(providerStripe, "api_key")
	cases["wh with jwt"] = ctxWebhook(providerStripe, "jwt")
	cases["github wh with api_key"] = ctxWebhook(providerGitHub, "api_key")
	cases["wh with api_key and consumer rl"] = withRL(ctxWebhook(providerStripe, "api_key"), "5", "60", "consumer")
	cases["wh with jwt and ip rl"] = withRL(ctxWebhook(providerSlack, "jwt"), "5", "60", "ip")
	for name, ce := range cases {
		t.Run(name, func(t *testing.T) {
			s := whStore(t, providerStripe)
			assertRow(t, s, ce, []reqOpt{withHeaders(signedHeaders(providerStripe, tStripeSecret, tNowUnix, tBody)), withBody(tBody)}, 503, "context_invalid")
			if s.gets != 0 || s.hits != 0 || len(s.setKeys) != 0 {
				t.Fatal("redis touched for an invalid context")
			}
		})
	}
	// Valid: auth=none with wh_* and no rl_*; boundaries 30 and 3600.
	for _, ce := range []map[string]string{
		ctxWebhook(providerGitHub, "none"),
		set(ctxWebhook(providerStripe, "none"), "wh_tolerance_s", "30"),
		set(ctxWebhook(providerStripe, "none"), "wh_tolerance_s", "3600"),
		ctxWebhook(providerSlack, "none"),
		ctxWebhook(providerStandard, "none"),
	} {
		p := ce["wh_provider"]
		resp, d, _ := run(t, whStore(t, p), checkReq(ce, withHeaders(signedHeaders(p, providerSecret(p), tNowUnix, tBody)), withBody(tBody), withSource("10.1.2.3")))
		if httpStatus(t, resp) != 200 {
			t.Fatalf("valid webhook context %v denied: %+v", ce, d)
		}
	}
}

// W1: a required header absent or empty → 401 wh_signature_missing, before Redis.
func TestW01SignatureMissing(t *testing.T) {
	for _, p := range allProviders {
		full := signedHeaders(p, providerSecret(p), tNowUnix, tBody)
		for k := range full {
			for _, mode := range []string{"absent", "empty"} {
				t.Run(p+"/"+k+"/"+mode, func(t *testing.T) {
					h := map[string]string{}
					for kk, v := range full {
						h[kk] = v
					}
					if mode == "absent" {
						delete(h, k)
					} else {
						h[k] = ""
					}
					s := whStore(t, p)
					assertWH(t, s, hookReq(p, h, tBody), 401, "wh_signature_missing")
					if s.gets != 0 {
						t.Fatal("redis read for an unsigned request")
					}
				})
			}
		}
	}
}

// W2: grammar failures → 401 wh_signature_malformed, before Redis.
func TestW02SignatureMalformed(t *testing.T) {
	now := ts(tNowUnix)
	hx := strings.Repeat("ab", 32)
	b64 := base64.StdEncoding.EncodeToString(bytes.Repeat([]byte{7}, 32))
	long := strings.Repeat("a", 4097)
	type tc struct {
		provider string
		h        map[string]string
	}
	cases := map[string]tc{}
	gh := func(v string) tc { return tc{providerGitHub, map[string]string{"x-hub-signature-256": v}} }
	st := func(v string) tc { return tc{providerStripe, map[string]string{"stripe-signature": v}} }
	sl := func(tsv, v string) tc {
		return tc{providerSlack, map[string]string{"x-slack-request-timestamp": tsv, "x-slack-signature": v}}
	}
	sw := func(id, tsv, v string) tc {
		return tc{providerStandard, map[string]string{"webhook-id": id, "webhook-timestamp": tsv, "webhook-signature": v}}
	}
	cases["github no prefix"] = gh(hx)
	cases["github sha1 prefix"] = gh("sha1=" + hx[:40])
	cases["github upper prefix"] = gh("SHA256=" + hx)
	cases["github short hex"] = gh("sha256=" + hx[:63])
	cases["github long hex"] = gh("sha256=" + hx + "a")
	cases["github non-hex"] = gh("sha256=" + hx[:62] + "zz")
	cases["github comma-joined duplicate"] = gh("sha256=" + hx + ",sha256=" + hx)
	cases["github whitespace"] = gh("sha256=" + hx + " ")
	cases["github over 4096"] = gh("sha256=" + hx + long)
	cases["stripe no t"] = st("v1=" + hx)
	cases["stripe duplicate t"] = st("t=" + now + ",t=" + now + ",v1=" + hx)
	cases["stripe no v1"] = st("t=" + now + ",v0=" + hx)
	cases["stripe v1 not hex"] = st("t=" + now + ",v1=" + hx[:62] + "zz")
	cases["stripe v1 short"] = st("t=" + now + ",v1=" + hx[:10])
	cases["stripe element without ="] = st("t=" + now + ",v1=" + hx + ",junk")
	cases["stripe empty element"] = st("t=" + now + ",,v1=" + hx)
	cases["stripe space after comma"] = st("t=" + now + ", v1=" + hx)
	cases["stripe t leading zero"] = st("t=0" + now + ",v1=" + hx)
	cases["stripe t signed"] = st("t=+" + now + ",v1=" + hx)
	cases["stripe t 11 digits"] = st("t=10000000000,v1=" + hx)
	cases["stripe t empty"] = st("t=,v1=" + hx)
	cases["stripe nine v1"] = st("t=" + now + strings.Repeat(",v1="+hx, 9))
	cases["stripe over 4096"] = st("t=" + now + ",v1=" + hx + ",x=" + long)
	cases["slack ts non-decimal"] = sl("1e9", "v0="+hx)
	cases["slack ts leading zero"] = sl("0"+now, "v0="+hx)
	cases["slack ts zero"] = sl("0", "v0="+hx)
	cases["slack wrong version"] = sl(now, "v1="+hx)
	cases["slack short"] = sl(now, "v0="+hx[:60])
	cases["slack two signatures"] = sl(now, "v0="+hx+",v0="+hx)
	cases["slack over 4096"] = sl(now, "v0="+hx+long)
	cases["standard id with dot"] = sw("msg.1", now, "v1,"+b64)
	cases["standard id with space"] = sw("msg 1", now, "v1,"+b64)
	cases["standard id non-ascii"] = sw("msg\xff", now, "v1,"+b64)
	cases["standard id 257 bytes"] = sw(strings.Repeat("i", 257), now, "v1,"+b64)
	cases["standard ts negative"] = sw("msg_1", "-"+now, "v1,"+b64)
	cases["standard v1 not base64"] = sw("msg_1", now, "v1,"+hx)
	cases["standard v1 unpadded"] = sw("msg_1", now, "v1,"+strings.TrimRight(b64, "="))
	cases["standard v1 url alphabet"] = sw("msg_1", now, "v1,"+strings.NewReplacer("+", "-", "/", "_").Replace(base64.StdEncoding.EncodeToString(bytes.Repeat([]byte{0xfb, 0xff}, 16))))
	cases["standard v1 31 bytes"] = sw("msg_1", now, "v1,"+base64.StdEncoding.EncodeToString(bytes.Repeat([]byte{7}, 31)))
	cases["standard only unknown versions"] = sw("msg_1", now, "v2,"+b64+" v1a,"+b64)
	cases["standard element without comma"] = sw("msg_1", now, "v1,"+b64+" v1")
	cases["standard double space"] = sw("msg_1", now, "v1,"+b64+"  v1,"+b64)
	cases["standard nine v1"] = sw("msg_1", now, strings.TrimSpace(strings.Repeat("v1,"+b64+" ", 9)))
	cases["standard over 4096"] = sw("msg_1", now, "v1,"+b64+" v2,"+long)
	for name, c := range cases {
		t.Run(name, func(t *testing.T) {
			s := whStore(t, c.provider)
			assertWH(t, s, hookReq(c.provider, c.h, tBody), 401, "wh_signature_malformed")
			if s.gets != 0 {
				t.Fatal("redis read for a malformed signature")
			}
		})
	}
	// The 4096-byte cap is inclusive: a 4096-byte Stripe header with a valid
	// signature and padding in an ignored element still verifies.
	h := signedHeaders(providerStripe, tStripeSecret, tNowUnix, tBody)
	pad := 4096 - len(h["stripe-signature"]) - len(",x=")
	h["stripe-signature"] += ",x=" + strings.Repeat("p", pad)
	if len(h["stripe-signature"]) != 4096 {
		t.Fatal("bad padding")
	}
	assertWH(t, whStore(t, providerStripe), hookReq(providerStripe, h, tBody), 200, "ok")
}

// W3: |now − ts| > wh_tolerance_s → 401 wh_timestamp_out_of_window, before Redis.
func TestW03TimestampOutOfWindow(t *testing.T) {
	for _, p := range []string{providerStripe, providerSlack, providerStandard} {
		for _, off := range []int64{-301, 301, -tNowUnix + 1} {
			t.Run(p+"/"+ts(off), func(t *testing.T) {
				s := whStore(t, p)
				assertWH(t, s, hookReq(p, signedHeaders(p, providerSecret(p), tNowUnix+off, tBody), tBody), 401, "wh_timestamp_out_of_window")
				if s.gets != 0 {
					t.Fatal("redis read for an out-of-window timestamp")
				}
			})
		}
		for _, off := range []int64{-300, 300, 0} { // inclusive window
			assertWH(t, whStore(t, p), hookReq(p, signedHeaders(p, providerSecret(p), tNowUnix+off, tBody), tBody), 200, "ok")
		}
	}
}

// W4: Redis GET errors or times out → 503 redis_unavailable; the timeout is
// min(configured, remaining gRPC deadline), no retry.
func TestW04RedisUnavailable(t *testing.T) {
	for _, p := range allProviders {
		s := whStore(t, p)
		s.getErr = errInjected
		assertWH(t, s, hookReq(p, signedHeaders(p, providerSecret(p), tNowUnix, tBody), tBody), 503, "redis_unavailable")
		if s.gets != 1 {
			t.Fatalf("gets=%d (no retries)", s.gets)
		}
	}
	s := whStore(t, providerStripe)
	s.block = true
	var out bytes.Buffer
	a := newTestAuthorizer(s, &out)
	a.redisTimeout = time.Second
	ctx, cancel := context.WithTimeout(context.Background(), 30*time.Millisecond)
	defer cancel()
	start := time.Now()
	resp, _ := a.Check(ctx, hookReq(providerStripe, signedHeaders(providerStripe, tStripeSecret, tNowUnix, tBody), tBody))
	if el := time.Since(start); el > 500*time.Millisecond {
		t.Fatalf("Redis wait ignored the gRPC deadline: %v", el)
	}
	if httpStatus(t, resp) != 503 || lastDecision(t, &out).Reason != "redis_unavailable" {
		t.Fatalf("blocked GET: %+v", lastDecision(t, &out))
	}
	// Configured timeout shorter than the deadline.
	s2 := whStore(t, providerStripe)
	s2.block = true
	start = time.Now()
	assertWH(t, s2, hookReq(providerStripe, signedHeaders(providerStripe, tStripeSecret, tNowUnix, tBody), tBody), 503, "redis_unavailable")
	if el := time.Since(start); el > 500*time.Millisecond {
		t.Fatalf("configured 50 ms Redis timeout not applied: %v", el)
	}
}

// W5: record absent → 401 wh_secret_missing.
func TestW05SecretMissing(t *testing.T) {
	for _, p := range allProviders {
		s := newFakeStore()
		s.records[whsecRedisKey(tWhPolicy2)] = whRecord(t, tWhPolicy2, p, tWhSecret{id: tWhSec1, secret: providerSecret(p)})
		assertWH(t, s, hookReq(p, signedHeaders(p, providerSecret(p), tNowUnix, tBody), tBody), 401, "wh_secret_missing")
	}
}

// W6: record fails §16.5 validation → 401 wh_record_invalid.
func TestW06RecordInvalid(t *testing.T) {
	good := func() map[string]any {
		var m map[string]any
		if err := json.Unmarshal([]byte(whRecord(t, tWhPolicy, providerStripe, tWhSecret{id: tWhSec1, secret: tStripeSecret})), &m); err != nil {
			t.Fatal(err)
		}
		return m
	}
	sec := func(m map[string]any) map[string]any { return m["secrets"].([]any)[0].(map[string]any) }
	mut := func(f func(m map[string]any)) string {
		m := good()
		f(m)
		return mustJSON(t, m)
	}
	key := func(n int) string { return base64.StdEncoding.EncodeToString(bytes.Repeat([]byte{1}, n)) }
	cases := map[string]string{}
	cases["not json"] = "not json"
	cases["array"] = "[]"
	cases["null"] = "null"
	cases["trailing data"] = mut(func(map[string]any) {}) + "{}"
	cases["extra member"] = mut(func(m map[string]any) { m["extra"] = 1 })
	cases["missing v"] = mut(func(m map[string]any) { delete(m, "v") })
	cases["v 2"] = mut(func(m map[string]any) { m["v"] = 2 })
	cases["v string"] = mut(func(m map[string]any) { m["v"] = "1" })
	cases["v float"] = mut(func(m map[string]any) { m["v"] = 1.5 })
	cases["env other"] = mut(func(m map[string]any) { m["env"] = tEnvB })
	cases["env missing"] = mut(func(m map[string]any) { delete(m, "env") })
	cases["policy other (record copied to another policy key)"] = mut(func(m map[string]any) { m["policy"] = tWhPolicy2 })
	cases["provider other"] = mut(func(m map[string]any) { m["provider"] = providerSlack })
	cases["secrets empty"] = mut(func(m map[string]any) { m["secrets"] = []any{} })
	cases["secrets object"] = mut(func(m map[string]any) { m["secrets"] = sec(m) })
	cases["three secrets"] = mut(func(m map[string]any) { m["secrets"] = []any{sec(m), sec(m), sec(m)} })
	cases["secret not object"] = mut(func(m map[string]any) { m["secrets"] = []any{"x"} })
	cases["secret extra member"] = mut(func(m map[string]any) { sec(m)["fingerprint"] = "98f9487c" })
	cases["secret id bad"] = mut(func(m map[string]any) { sec(m)["id"] = "e101" })
	cases["secret id missing"] = mut(func(m map[string]any) { delete(sec(m), "id") })
	cases["key not base64"] = mut(func(m map[string]any) { sec(m)["key"] = "!!!!" })
	cases["key unpadded"] = mut(func(m map[string]any) { sec(m)["key"] = strings.TrimRight(key(40), "=") })
	cases["key 28 bytes"] = mut(func(m map[string]any) { sec(m)["key"] = key(28) })
	cases["key 1025 bytes"] = mut(func(m map[string]any) { sec(m)["key"] = key(1025) })
	cases["key number"] = mut(func(m map[string]any) { sec(m)["key"] = 5 })
	cases["not_after missing"] = mut(func(m map[string]any) { delete(sec(m), "not_after") })
	cases["not_after string"] = mut(func(m map[string]any) { sec(m)["not_after"] = "1900000000" })
	cases["not_after float"] = mut(func(m map[string]any) { sec(m)["not_after"] = 1.9e9 + 0.5 })
	cases["not_after bool"] = mut(func(m map[string]any) { sec(m)["not_after"] = false })
	for name, rec := range cases {
		t.Run(name, func(t *testing.T) {
			s := newFakeStore()
			s.records[whsecRedisKey(tWhPolicy)] = rec
			assertWH(t, s, hookReq(providerStripe, signedHeaders(providerStripe, tStripeSecret, tNowUnix, tBody), tBody), 401, "wh_record_invalid")
		})
	}
	// Boundaries that are valid: key of 29 bytes (it fails to open → W8, not W6).
	s := newFakeStore()
	s.records[whsecRedisKey(tWhPolicy)] = mut(func(m map[string]any) { sec(m)["key"] = key(29) })
	assertWH(t, s, hookReq(providerStripe, signedHeaders(providerStripe, tStripeSecret, tNowUnix, tBody), tBody), 503, "wh_secret_undecryptable")
}

// W7: no secret with not_after null or > now → 401 wh_secret_missing.
func TestW07NoUsableSecret(t *testing.T) {
	past, nowS := tNowUnix-1, tNowUnix
	for _, secrets := range [][]tWhSecret{
		{{id: tWhSec1, secret: tStripeSecret, notAfter: &past}},
		{{id: tWhSec1, secret: tStripeSecret, notAfter: &nowS}},
		{{id: tWhSec1, secret: tStripeSecret, notAfter: &past}, {id: tWhSec2, secret: tStripeSecret, notAfter: &nowS}},
	} {
		s := newFakeStore()
		s.records[whsecRedisKey(tWhPolicy)] = whRecord(t, tWhPolicy, providerStripe, secrets...)
		assertWH(t, s, hookReq(providerStripe, signedHeaders(providerStripe, tStripeSecret, tNowUnix, tBody), tBody), 401, "wh_secret_missing")
	}
	// An expired entry is skipped even when it would not decrypt (not usable → not opened).
	s := newFakeStore()
	future := tNowUnix + 60
	rec := whRecord(t, tWhPolicy, providerStripe, tWhSecret{id: tWhSec1, secret: "x", notAfter: &past}, tWhSecret{id: tWhSec2, secret: tStripeSecret, notAfter: &future})
	var m map[string]any
	_ = json.Unmarshal([]byte(rec), &m)
	m["secrets"].([]any)[0].(map[string]any)["key"] = seal(t, bytes.Repeat([]byte{9}, 32), tEnv, tWhPolicy, tWhSec1, "x", nil)
	s.records[whsecRedisKey(tWhPolicy)] = mustJSON(t, m)
	assertWH(t, s, hookReq(providerStripe, signedHeaders(providerStripe, tStripeSecret, tNowUnix, tBody), tBody), 200, "ok")
}

// W8: AES-GCM open fails for a usable secret, or a standard_webhooks secret
// does not decode → 503 wh_secret_undecryptable.
func TestW08SecretUndecryptable(t *testing.T) {
	rec := func(provider string, keyFor func(id, secret string) string, secret string) string {
		return mustJSON(t, map[string]any{"env": tEnv, "policy": tWhPolicy, "provider": provider, "v": 1,
			"secrets": []any{map[string]any{"id": tWhSec1, "key": keyFor(tWhSec1, secret), "not_after": nil}}})
	}
	otherKey := bytes.Repeat([]byte{0x11}, 32)
	cases := map[string]string{}
	cases["sealed under another APISHIELD_WEBHOOK_SECRET_KEY"] = rec(providerStripe, func(id, s string) string { return seal(t, otherKey, tEnv, tWhPolicy, id, s, nil) }, tStripeSecret)
	cases["AAD of another policy"] = rec(providerStripe, func(id, s string) string { return seal(t, tWebhookKey, tEnv, tWhPolicy2, id, s, nil) }, tStripeSecret)
	cases["AAD of another environment"] = rec(providerStripe, func(id, s string) string { return seal(t, tWebhookKey, tEnvB, tWhPolicy, id, s, nil) }, tStripeSecret)
	cases["AAD of another secret id"] = rec(providerStripe, func(id, s string) string { return seal(t, tWebhookKey, tEnv, tWhPolicy, tWhSec2, s, nil) }, tStripeSecret)
	cases["tampered ciphertext"] = rec(providerStripe, func(id, s string) string {
		b, _ := base64.StdEncoding.DecodeString(seal(t, tWebhookKey, tEnv, tWhPolicy, id, s, nil))
		b[14] ^= 1
		return base64.StdEncoding.EncodeToString(b)
	}, tStripeSecret)
	sealOK := func(id, s string) string { return seal(t, tWebhookKey, tEnv, tWhPolicy, id, s, nil) }
	cases["standard secret without whsec_"] = rec(providerStandard, sealOK, base64.StdEncoding.EncodeToString(tStandardKey))
	cases["standard secret not base64"] = rec(providerStandard, sealOK, "whsec_not*base64")
	cases["standard secret 23 bytes"] = rec(providerStandard, sealOK, "whsec_"+base64.StdEncoding.EncodeToString(bytes.Repeat([]byte{3}, 23)))
	cases["standard secret 65 bytes"] = rec(providerStandard, sealOK, "whsec_"+base64.StdEncoding.EncodeToString(bytes.Repeat([]byte{3}, 65)))
	for name, r := range cases {
		t.Run(name, func(t *testing.T) {
			var m map[string]any
			_ = json.Unmarshal([]byte(r), &m)
			p := m["provider"].(string)
			s := newFakeStore()
			s.records[whsecRedisKey(tWhPolicy)] = r
			assertWH(t, s, hookReq(p, signedHeaders(p, providerSecret(p), tNowUnix, tBody), tBody), 503, "wh_secret_undecryptable")
			if len(s.setKeys) != 0 {
				t.Fatal("replay marker written for an undecryptable record")
			}
		})
	}
	// A second usable secret that does not open fails the whole check (no partial verification).
	good := seal(t, tWebhookKey, tEnv, tWhPolicy, tWhSec1, tStripeSecret, nil)
	bad := seal(t, otherKey, tEnv, tWhPolicy, tWhSec2, tStripeSecret, nil)
	s := newFakeStore()
	s.records[whsecRedisKey(tWhPolicy)] = mustJSON(t, map[string]any{"env": tEnv, "policy": tWhPolicy, "provider": providerStripe, "v": 1,
		"secrets": []any{map[string]any{"id": tWhSec1, "key": good, "not_after": nil}, map[string]any{"id": tWhSec2, "key": bad, "not_after": nil}}})
	assertWH(t, s, hookReq(providerStripe, signedHeaders(providerStripe, tStripeSecret, tNowUnix, tBody), tBody), 503, "wh_secret_undecryptable")
	// Standard Webhooks secret of exactly 24 and 64 bytes decodes.
	for _, n := range []int{24, 64} {
		sec := "whsec_" + base64.StdEncoding.EncodeToString(bytes.Repeat([]byte{5}, n))
		s := newFakeStore()
		s.records[whsecRedisKey(tWhPolicy)] = whRecord(t, tWhPolicy, providerStandard, tWhSecret{id: tWhSec1, secret: sec})
		assertWH(t, s, hookReq(providerStandard, signedHeaders(providerStandard, sec, tNowUnix, tBody), tBody), 200, "ok")
	}
}

// W9: no (secret, candidate) pair matches → 401 wh_signature_mismatch; the
// replay marker is not written and no rate-limit script runs. (That the main
// filter's bucket is untouched follows from the filter order; smoke-p6.)
func TestW09SignatureMismatch(t *testing.T) {
	for _, p := range allProviders {
		t.Run(p, func(t *testing.T) {
			wrong := "whsec_" + base64.StdEncoding.EncodeToString(bytes.Repeat([]byte{0xee}, 32))
			s := whStore(t, p)
			req := checkReq(ctxWebhook(p, "none"), withSource("10.1.2.3"),
				withHeaders(signedHeaders(p, wrong, tNowUnix, tBody)), withBody(tBody))
			assertWH(t, s, req, 401, "wh_signature_mismatch")
			if len(s.setKeys) != 0 || s.hits != 0 {
				t.Fatalf("mismatch wrote a replay marker or consumed a bucket: %v hits=%d", s.setKeys, s.hits)
			}
			// One byte of the body changed.
			changed := append([]byte(nil), tBody...)
			changed[0] ^= 0x01
			assertWH(t, s, hookReq(p, signedHeaders(p, providerSecret(p), tNowUnix, tBody), changed), 401, "wh_signature_mismatch")
			// Trailing whitespace added / CRLF stripped.
			assertWH(t, s, hookReq(p, signedHeaders(p, providerSecret(p), tNowUnix, tBody), append(append([]byte(nil), tBody...), ' ')), 401, "wh_signature_mismatch")
			assertWH(t, s, hookReq(p, signedHeaders(p, providerSecret(p), tNowUnix, tBody), bytes.TrimRight(tBody, "\r\n")), 401, "wh_signature_mismatch")
		})
	}
	// Signed for another timestamp than the one sent (Stripe).
	h := signedHeaders(providerStripe, tStripeSecret, tNowUnix, tBody)
	h["stripe-signature"] = strings.Replace(h["stripe-signature"], "t="+ts(tNowUnix), "t="+ts(tNowUnix-1), 1)
	assertWH(t, whStore(t, providerStripe), hookReq(providerStripe, h, tBody), 401, "wh_signature_mismatch")
}

// W10: the replay SET errors or times out → 503 redis_unavailable.
func TestW10ReplaySetUnavailable(t *testing.T) {
	for _, p := range []string{providerStripe, providerSlack, providerStandard} {
		s := whStore(t, p)
		s.setErr = errInjected
		assertWH(t, s, hookReq(p, signedHeaders(p, providerSecret(p), tNowUnix, tBody), tBody), 503, "redis_unavailable")
		s2 := whStore(t, p)
		s2.setBlock = true
		start := time.Now()
		assertWH(t, s2, hookReq(p, signedHeaders(p, providerSecret(p), tNowUnix, tBody), tBody), 503, "redis_unavailable")
		if el := time.Since(start); el > 500*time.Millisecond {
			t.Fatalf("replay SET not bounded by the Redis timeout: %v", el)
		}
	}
}

// W11 / WH-03: an exact resend → 401 wh_replayed; a re-signed retry with a new
// timestamp (same webhook-id) is allowed; key and PX follow §16.7.
func TestW11Replayed(t *testing.T) {
	for _, p := range []string{providerStripe, providerSlack, providerStandard} {
		t.Run(p, func(t *testing.T) {
			s := whStore(t, p)
			h := signedHeaders(p, providerSecret(p), tNowUnix, tBody)
			assertWH(t, s, hookReq(p, h, tBody), 200, "ok")
			assertWH(t, s, hookReq(p, h, tBody), 401, "wh_replayed")
			retry := signedHeaders(p, providerSecret(p), tNowUnix+1, tBody)
			if p == providerStandard && retry["webhook-id"] != h["webhook-id"] {
				t.Fatal("retry must reuse webhook-id")
			}
			assertWH(t, s, hookReq(p, retry, tBody), 200, "ok")
			// Key = whreplay:v1:{env}:{route}:{policy}:{hex(sha256(matched MAC))}, PX = 2 × 300 × 1000.
			var mac []byte
			switch p {
			case providerStripe:
				mac = tMAC([]byte(tStripeSecret), []byte(ts(tNowUnix)+"."), tBody)
			case providerSlack:
				mac = tMAC([]byte(tSlackSecret), []byte("v0:"+ts(tNowUnix)+":"), tBody)
			default:
				mac = tMAC(tStandardKey, []byte("msg_2KWPBgLlAfxdpx2AI54pPJ85f4W."+ts(tNowUnix)+"."), tBody)
			}
			sum := sha256.Sum256(mac)
			want := "whreplay:v1:" + tEnv + ":" + tRoute + ":" + tWhPolicy + ":" + hex.EncodeToString(sum[:])
			if len(s.setKeys) != 3 || s.setKeys[0] != want || s.setKeys[1] != want || s.setKeys[2] == want {
				t.Fatalf("replay keys %v, want first two = %s", s.setKeys, want)
			}
			for _, ttl := range s.setTTLs {
				if ttl != 600_000 {
					t.Fatalf("PX %d, want 600000", ttl)
				}
			}
		})
	}
	// PX scales with the tolerance (30 s → 60000 ms).
	s := whStore(t, providerStripe)
	ce := ctxWebhook(providerStripe, "none")
	ce["wh_tolerance_s"] = "30"
	assertWH(t, s, checkReq(ce, withHeaders(signedHeaders(providerStripe, tStripeSecret, tNowUnix, tBody)), withBody(tBody)), 200, "ok")
	if s.setTTLs[0] != 60_000 {
		t.Fatalf("PX %d for tolerance 30", s.setTTLs[0])
	}
	// The route is part of the key: the same delivery on another route is a new key.
	ce2 := ctxWebhook(providerStripe, "none")
	ce2["route"] = tEnvB
	assertWH(t, s, checkReq(ce2, withHeaders(signedHeaders(providerStripe, tStripeSecret, tNowUnix, tBody)), withBody(tBody)), 200, "ok")
}

// WH-03: GitHub has no replay check (documented): the same delivery twice is allowed, no SET.
func TestWH03GitHubNoReplayCheck(t *testing.T) {
	s := whStore(t, providerGitHub)
	h := signedHeaders(providerGitHub, tGitHubSecret, 0, tBody)
	assertWH(t, s, hookReq(providerGitHub, h, tBody), 200, "ok")
	assertWH(t, s, hookReq(providerGitHub, h, tBody), 200, "ok")
	if len(s.setKeys) != 0 {
		t.Fatalf("github wrote replay markers %v", s.setKeys)
	}
}

// WH-13 (unit): extra Stripe entries (v0, secret, other keys, several v1) are
// ignored; Standard Webhooks unknown versions are ignored.
func TestWH13ExtraEntriesIgnored(t *testing.T) {
	now := ts(tNowUnix)
	good := signedHeaders(providerStripe, tStripeSecret, tNowUnix, tBody)["stripe-signature"]
	v1 := strings.SplitN(good, ",v1=", 2)[1]
	wrong := strings.Repeat("0", 64)
	for _, h := range []string{
		"t=" + now + ",v1=" + wrong + ",v0=" + wrong + ",secret=abc,destination=x,payload=y,v1=" + v1,
		"v0=" + wrong + ",v1=" + v1 + ",t=" + now,
		"t=" + now + strings.Repeat(",v1="+wrong, 7) + ",v1=" + v1,
		"t=" + now + ",v1=" + strings.ToUpper(v1),
	} {
		assertWH(t, whStore(t, providerStripe), hookReq(providerStripe, map[string]string{"stripe-signature": h}, tBody), 200, "ok")
	}
	std := signedHeaders(providerStandard, tStandardSecret, tNowUnix, tBody)
	wrongB64 := base64.StdEncoding.EncodeToString(bytes.Repeat([]byte{1}, 32))
	for _, sigs := range []string{
		"v2,abc v1a,zzz " + std["webhook-signature"],
		"v1," + wrongB64 + " " + std["webhook-signature"] + " v1a,anything",
		"v1a," + wrongB64 + " " + std["webhook-signature"],
	} {
		h := map[string]string{"webhook-id": std["webhook-id"], "webhook-timestamp": std["webhook-timestamp"], "webhook-signature": sigs}
		assertWH(t, whStore(t, providerStandard), hookReq(providerStandard, h, tBody), 200, "ok")
	}
}

// WH-01 (unit): raw_body bytes are used exactly: non-UTF-8, NUL, CRLF,
// trailing whitespace and an empty body verify.
func TestWH01RawBodyBytes(t *testing.T) {
	bodies := [][]byte{
		{0xff, 0xfe, 0x00, 0x80, 0xc3, 0x28, '\r', '\n'},
		[]byte("line1\r\nline2\r\n\r\n"),
		[]byte("{\"a\":1}  \t \n"),
		{},
	}
	for _, p := range allProviders {
		for i, b := range bodies {
			s := whStore(t, p)
			assertWH(t, s, hookReq(p, signedHeaders(p, providerSecret(p), tNowUnix+int64(i), b), b), 200, "ok")
		}
	}
}

// Rotation (WH-06, unit side): two usable secrets, either verifies; the
// replay identity is the MAC that matched.
func TestWebhookTwoSecrets(t *testing.T) {
	const newSecret = "whsec_CANARYnewStripeSecret0002"
	s := newFakeStore()
	s.records[whsecRedisKey(tWhPolicy)] = whRecord(t, tWhPolicy, providerStripe,
		tWhSecret{id: tWhSec1, secret: tStripeSecret}, tWhSecret{id: tWhSec2, secret: newSecret})
	assertWH(t, s, hookReq(providerStripe, signedHeaders(providerStripe, tStripeSecret, tNowUnix, tBody), tBody), 200, "ok")
	assertWH(t, s, hookReq(providerStripe, signedHeaders(providerStripe, newSecret, tNowUnix, tBody), tBody), 200, "ok")
	sum := sha256.Sum256(tMAC([]byte(newSecret), []byte(ts(tNowUnix)+"."), tBody))
	if s.setKeys[1] != "whreplay:v1:"+tEnv+":"+tRoute+":"+tWhPolicy+":"+hex.EncodeToString(sum[:]) {
		t.Fatalf("replay key for the second secret: %s", s.setKeys[1])
	}
}

// matchSignatures: the result is the OR over every pair, whichever pair
// matches (first, last, none), and the matched MAC is the matching one.
func TestMatchSignaturesAllPairs(t *testing.T) {
	keys := [][]byte{[]byte("k1"), []byte("k2"), []byte("k3")}
	body := []byte("b")
	macs := make([][]byte, len(keys))
	for i, k := range keys {
		macs[i] = tMAC(k, []byte("p."), body)
	}
	junk := bytes.Repeat([]byte{0}, 32)
	for name, c := range map[string]struct {
		cands [][]byte
		want  int // index into macs, -1 = none
	}{
		"first pair":  {[][]byte{macs[0], junk, junk}, 0},
		"last pair":   {[][]byte{junk, junk, macs[2]}, 2},
		"middle":      {[][]byte{junk, macs[1]}, 1},
		"none":        {[][]byte{junk, junk}, -1},
		"single cand": {[][]byte{macs[2]}, 2},
	} {
		ok, m := matchSignatures(keys, &signedRequest{candidates: c.cands, prefix: []byte("p.")}, body)
		if ok != (c.want >= 0) {
			t.Fatalf("%s: ok=%v", name, ok)
		}
		if c.want >= 0 && !hmac.Equal(m, macs[c.want]) {
			t.Fatalf("%s: matched MAC is not the matching one", name)
		}
	}
}

// API key + webhook on one route (§16.1): two Checks. The webhook filter's
// Check (auth=none, wh_*, no x-api-key) reads only the whsec record and sets
// no consumer header; the main filter's Check (auth=api_key, no wh_*, no
// body) runs the key rows exactly as before and ignores the signature.
func TestWebhookAndKeyChecksAreIndependent(t *testing.T) {
	s := whStore(t, providerStripe)
	s.records[recordKey(tEnv, tPrefix)] = record(t, nil)
	h := signedHeaders(providerStripe, tStripeSecret, tNowUnix, tBody)
	resp, d, _ := run(t, s, hookReq(providerStripe, h, tBody))
	if httpStatus(t, resp) != 200 || d.ConsumerID != "" || d.WhProvider != providerStripe || s.gets != 1 {
		t.Fatalf("webhook Check: %+v gets=%d", d, s.gets)
	}
	mainCtx := map[string]string{"env": tEnv, "route": tRoute, "auth": "api_key"}
	assertWH(t, s, checkReq(mainCtx), 401, "key_missing")
	resp, d, _ = run(t, s, checkReq(mainCtx, withHeaders(map[string]string{"x-api-key": tKey})))
	if httpStatus(t, resp) != 200 || d.ConsumerID != tConsumer || d.WhProvider != "" {
		t.Fatalf("main Check: %+v", d)
	}
	// A wrong signature does not matter to the main Check (it never sees one).
	bad := map[string]string{"x-api-key": tKey, "stripe-signature": "t=1,v1=00"}
	if resp, d, _ := run(t, s, checkReq(mainCtx, withHeaders(bad))); httpStatus(t, resp) != 200 {
		t.Fatalf("main Check with a stray signature header: %+v", d)
	}
}

// PS-05 / WH-07 (unit): no secret, body, signature header value, MAC or
// replay key ever reaches the log, on any W row; wh_provider is logged.
func TestWebhookLogCanary(t *testing.T) {
	var out bytes.Buffer
	body := []byte("CANARYbodyBytes-\xff-0001")
	for _, p := range allProviders {
		s := whStore(t, p)
		a := newTestAuthorizer(s, &out)
		h := signedHeaders(p, providerSecret(p), tNowUnix, body)
		h["x-canary"] = "CANARYheader"
		reqs := []*authv3.CheckRequest{
			hookReq(p, h, body), // allow
			hookReq(p, h, body), // replay (or allow for github)
			hookReq(p, signedHeaders(p, "whsec_"+base64.StdEncoding.EncodeToString(bytes.Repeat([]byte{2}, 32)), tNowUnix, body), body),
			hookReq(p, map[string]string{"x-hub-signature-256": "CANARYmalformed", "stripe-signature": "CANARYmalformed", "x-slack-signature": "CANARYmalformed",
				"x-slack-request-timestamp": "CANARYmalformed", "webhook-id": "CANARYmalformed", "webhook-timestamp": "CANARYmalformed", "webhook-signature": "CANARYmalformed"}, body),
		}
		for _, r := range reqs {
			if _, err := a.Check(context.Background(), r); err != nil {
				t.Fatal(err)
			}
		}
		s.records[whsecRedisKey(tWhPolicy)] = `{"CANARYrecord":"` + providerSecret(p) + `"}`
		_, _ = a.Check(context.Background(), hookReq(p, signedHeaders(p, providerSecret(p), tNowUnix+1, body), body))
		s.getErr = errInjected
		_, _ = a.Check(context.Background(), hookReq(p, signedHeaders(p, providerSecret(p), tNowUnix+2, body), body))
		if !strings.Contains(out.String(), `"wh_provider":"`+p+`"`) {
			t.Fatalf("wh_provider %s not logged", p)
		}
	}
	logs := out.String()
	canaries := []string{"CANARY", tStandardSecret[6:20], hex.EncodeToString(tWebhookKey), "whreplay", "whsec", errInjected.Error(), "\\ufffd"}
	for _, p := range allProviders {
		for _, v := range signedHeaders(p, providerSecret(p), tNowUnix, body) {
			canaries = append(canaries, v)
		}
	}
	for _, c := range canaries {
		if strings.Contains(logs, c) {
			t.Fatalf("log contains canary %q", c)
		}
	}
	for _, l := range strings.Split(strings.TrimSpace(logs), "\n") {
		var m map[string]any
		if err := json.Unmarshal([]byte(l), &m); err != nil {
			t.Fatalf("non-JSON log line %q", l)
		}
		if m["msg"] == "decision" {
			for k := range m {
				if !decisionFields[k] {
					t.Fatalf("unexpected decision log field %q", k)
				}
			}
		}
	}
}
