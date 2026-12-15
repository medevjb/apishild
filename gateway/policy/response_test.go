package main

import (
	"sort"
	"strings"
	"testing"

	corev3 "github.com/envoyproxy/go-control-plane/envoy/config/core/v3"
	authv3 "github.com/envoyproxy/go-control-plane/envoy/service/auth/v3"
)

// PS-04: response header names are fixed; the only dynamic values are a
// validated consumer UUID and a decimal Retry-After.

func headerNames(hs []*corev3.HeaderValueOption) []string {
	var n []string
	for _, h := range hs {
		n = append(n, h.GetHeader().GetKey())
		if h.GetAppendAction() != corev3.HeaderValueOption_OVERWRITE_IF_EXISTS_OR_ADD {
			panic("header must overwrite")
		}
	}
	sort.Strings(n)
	return n
}

func TestPS04AllowHeaders(t *testing.T) {
	resp, _, _ := run(t, storeWithValidRecord(t), checkReq(ctxAPIKey(), key()...))
	ok := resp.GetOkResponse()
	if got := headerNames(ok.GetHeaders()); strings.Join(got, ",") != consumerHeader {
		t.Fatalf("allow headers %v, want only %s", got, consumerHeader)
	}
	if v := ok.GetHeaders()[0].GetHeader().GetValue(); v != tConsumer || !uuidRE.MatchString(v) {
		t.Fatalf("consumer header value %q", v)
	}
	if strings.Join(ok.GetHeadersToRemove(), ",") != "x-api-key" {
		t.Fatalf("headers_to_remove %v", ok.GetHeadersToRemove())
	}
	if len(ok.GetResponseHeadersToAdd()) != 0 || len(ok.GetQueryParametersToSet()) != 0 {
		t.Fatal("allow must not add response headers or query parameters")
	}
	// §14.13 (amends §13.7.4): the only dynamic metadata is consumer_id.
	assertConsumerMetadata(t, resp, true)

	// jwt / ip rate-limited allow: no headers at all.
	ce := withRL(map[string]string{"env": tEnv, "route": tRoute, "auth": "none"}, "5", "60", "ip")
	resp, _, _ = run(t, newFakeStore(), checkReq(ce, withSource("10.1.2.3")))
	if ok := resp.GetOkResponse(); ok == nil || len(ok.GetHeaders()) != 0 || len(ok.GetHeadersToRemove()) != 0 {
		t.Fatalf("non-api_key allow must not set headers: %v", resp)
	}
}

func TestPS04DenyHeaders(t *testing.T) {
	cases := map[int]*authv3.CheckResponse{}
	r, _, _ := run(t, newFakeStore(), checkReq(ctxAPIKey()))
	cases[401] = r
	s := storeWithValidRecord(t)
	ce := withRL(ctxAPIKey(), "1", "60", "consumer")
	run(t, s, checkReq(ce, key()...))
	r, _, _ = run(t, s, checkReq(ce, key()...))
	cases[429] = r
	r, _, _ = run(t, newFakeStore(), checkReq(map[string]string{}))
	cases[503] = r
	type expectation struct {
		names, body string
		grpc        int32
	}
	want := map[int]expectation{
		401: {"content-type", bodyUnauthorized, 16},
		429: {"content-type,retry-after", bodyRateLimited, 7},
		503: {"content-type", bodyUnavailable, 14},
	}
	for status, resp := range cases {
		dr := resp.GetDeniedResponse()
		w := want[status]
		if int(dr.GetStatus().GetCode()) != status || resp.GetStatus().GetCode() != w.grpc {
			t.Fatalf("%d: http %d grpc %d", status, dr.GetStatus().GetCode(), resp.GetStatus().GetCode())
		}
		if got := strings.Join(headerNames(dr.GetHeaders()), ","); got != w.names {
			t.Fatalf("%d: headers %s want %s", status, got, w.names)
		}
		if dr.GetBody() != w.body {
			t.Fatalf("%d: body %q", status, dr.GetBody())
		}
		for _, h := range dr.GetHeaders() {
			if h.GetHeader().GetKey() == "content-type" && h.GetHeader().GetValue() != "application/json" {
				t.Fatal("content-type value")
			}
		}
	}
	// The policy service never returns 403 itself.
	for _, resp := range cases {
		if resp.GetDeniedResponse().GetStatus().GetCode() == 403 {
			t.Fatal("403 from the policy service")
		}
	}
}

// A consumer ID that is not a UUID can never reach a header (it fails record
// validation first), and the allow builder refuses it defensively.
func TestPS04ConsumerValueValidated(t *testing.T) {
	resp := buildResponse(&result{status: 200, auth: "api_key", consumerID: "x\r\nset-cookie: a=b"})
	if httpStatus(t, resp) != 503 {
		t.Fatal("allow with an invalid consumer id must not be emitted")
	}
}
