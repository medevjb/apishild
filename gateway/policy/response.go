package main

import (
	corev3 "github.com/envoyproxy/go-control-plane/envoy/config/core/v3"
	authv3 "github.com/envoyproxy/go-control-plane/envoy/service/auth/v3"
	typev3 "github.com/envoyproxy/go-control-plane/envoy/type/v3"
	rpcstatus "google.golang.org/genproto/googleapis/rpc/status"
	"google.golang.org/grpc/codes"
)

// CheckResponse construction (GATEWAY_CONTRACT §13.7.4). Header names are
// constants; the only dynamic header value is a consumer UUID that passed
// parseRecord's grammar check, or a decimal Retry-After (PS-04, T-PS-09).

const (
	bodyUnauthorized = `{"error":{"code":"unauthorized"}}`
	bodyRateLimited  = `{"error":{"code":"rate_limited"}}`
	bodyUnavailable  = `{"error":{"code":"unavailable"}}`
)

func header(k, v string) *corev3.HeaderValueOption {
	return &corev3.HeaderValueOption{
		Header:       &corev3.HeaderValue{Key: k, Value: v},
		AppendAction: corev3.HeaderValueOption_OVERWRITE_IF_EXISTS_OR_ADD,
	}
}

func buildResponse(res *result) *authv3.CheckResponse {
	switch res.status {
	case 200:
		ok := &authv3.OkHttpResponse{}
		if res.auth == "api_key" && uuidRE.MatchString(res.consumerID) {
			ok.Headers = []*corev3.HeaderValueOption{header(consumerHeader, res.consumerID)}
			ok.HeadersToRemove = []string{apiKeyHeader}
		} else if res.auth == "api_key" {
			// Unreachable: an api_key allow always has a validated consumer.
			return deny(codes.Unavailable, typev3.StatusCode_ServiceUnavailable, bodyUnavailable)
		}
		return &authv3.CheckResponse{
			Status:       &rpcstatus.Status{Code: int32(codes.OK)},
			HttpResponse: &authv3.CheckResponse_OkResponse{OkResponse: ok},
		}
	case 401:
		return deny(codes.Unauthenticated, typev3.StatusCode_Unauthorized, bodyUnauthorized)
	case 429:
		r := deny(codes.PermissionDenied, typev3.StatusCode_TooManyRequests, bodyRateLimited)
		dr := r.GetDeniedResponse()
		dr.Headers = append(dr.Headers, header("retry-after", retryAfterHeader(res.retryAfter)))
		return r
	default:
		return deny(codes.Unavailable, typev3.StatusCode_ServiceUnavailable, bodyUnavailable)
	}
}

func deny(code codes.Code, status typev3.StatusCode, body string) *authv3.CheckResponse {
	return &authv3.CheckResponse{
		Status: &rpcstatus.Status{Code: int32(code)},
		HttpResponse: &authv3.CheckResponse_DeniedResponse{DeniedResponse: &authv3.DeniedHttpResponse{
			Status:  &typev3.HttpStatus{Code: status},
			Headers: []*corev3.HeaderValueOption{header("content-type", "application/json")},
			Body:    body,
		}},
	}
}
