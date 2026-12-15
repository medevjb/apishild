package main

import (
	"regexp"
	"strconv"
)

// Route context rendered by Laravel into ExtAuthzPerRoute.check_settings.
// context_extensions (GATEWAY_CONTRACT §13.7.2). This is the ONLY source of
// route identity: the policy service never reads :path, :authority, host or
// the method (T-GW-04).

var (
	uuidRE    = regexp.MustCompile(`^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$`)
	limitRE   = regexp.MustCompile(`^[1-9][0-9]{0,5}$`)
	windowRE  = regexp.MustCompile(`^[1-9][0-9]{0,4}$`)
	knownKeys = map[string]bool{
		"env": true, "route": true, "auth": true,
		"rl_policy": true, "rl_limit": true, "rl_window_s": true, "rl_key_by": true,
		"wh_policy": true, "wh_provider": true, "wh_tolerance_s": true,
	}
	rlKeys = []string{"rl_policy", "rl_limit", "rl_window_s", "rl_key_by"}
)

var toleranceRE = regexp.MustCompile(`^[1-9][0-9]{1,3}$`)

var whProviders = map[string]bool{providerGitHub: true, providerStripe: true, providerSlack: true, providerStandard: true}

// Webhook providers (GATEWAY_CONTRACT §16.4).
const (
	providerGitHub   = "github"
	providerStripe   = "stripe"
	providerSlack    = "slack"
	providerStandard = "standard_webhooks"
)

// webhookPolicy is the §16.3 part of the context.
type webhookPolicy struct {
	policy     string
	provider   string
	toleranceS int64 // 0 for github (no timestamp, no replay protection)
}

type rateLimit struct {
	policy  string
	limit   int64
	windowS int64
	keyBy   string // consumer | ip
}

type routeContext struct {
	env   string
	route string
	auth  string // none | api_key | jwt
	rl    *rateLimit
	wh    *webhookPolicy
}

// parseContext validates context_extensions. ok=false means "invalid" (row 1,
// 503 context_invalid). Any unknown key, grammar violation, partial rl_* or
// wh_* set, wh_tolerance_s presence that does not match the provider,
// auth=none with neither rl_* nor wh_*, wh_* together with rl_* or with
// auth other than none (the two ext_authz filters' contexts are disjoint), or
// rl_key_by=consumer with auth=none is invalid (§13.7.2, §16.3).
func parseContext(ce map[string]string) (routeContext, bool) {
	var c routeContext
	for k := range ce {
		if !knownKeys[k] {
			return c, false
		}
	}
	c.env, c.route, c.auth = ce["env"], ce["route"], ce["auth"]
	if !uuidRE.MatchString(c.env) || !uuidRE.MatchString(c.route) {
		return c, false
	}
	switch c.auth {
	case "none", "api_key", "jwt":
	default:
		return c, false
	}
	wh, ok := parseWebhookContext(ce)
	if !ok {
		return c, false
	}
	c.wh = wh
	present := 0
	for _, k := range rlKeys {
		if _, ok := ce[k]; ok {
			present++
		}
	}
	if c.wh != nil && (present > 0 || c.auth != "none") {
		return c, false // a webhook Check comes from apishield.webhook_authz only
	}
	switch present {
	case 0:
		if c.auth == "none" && c.wh == nil {
			return c, false // ext_authz should have been disabled for this route
		}
		return c, true
	case len(rlKeys):
	default:
		return c, false
	}
	rl := &rateLimit{policy: ce["rl_policy"], keyBy: ce["rl_key_by"]}
	if !uuidRE.MatchString(rl.policy) {
		return c, false
	}
	if !limitRE.MatchString(ce["rl_limit"]) || !windowRE.MatchString(ce["rl_window_s"]) {
		return c, false
	}
	rl.limit, _ = strconv.ParseInt(ce["rl_limit"], 10, 64)
	rl.windowS, _ = strconv.ParseInt(ce["rl_window_s"], 10, 64)
	if rl.limit > 100000 || rl.windowS > 86400 {
		return c, false
	}
	switch rl.keyBy {
	case "ip":
	case "consumer":
		if c.auth == "none" {
			return c, false
		}
	default:
		return c, false
	}
	c.rl = rl
	return c, true
}

// parseWebhookContext validates the §16.3 keys: wh_policy and wh_provider
// together or not at all; wh_tolerance_s present iff the provider is not
// github, decimal 30..3600 without a leading zero. nil, true = no webhook policy.
func parseWebhookContext(ce map[string]string) (*webhookPolicy, bool) {
	pol, hasPol := ce["wh_policy"]
	prov, hasProv := ce["wh_provider"]
	tol, hasTol := ce["wh_tolerance_s"]
	if !hasPol && !hasProv && !hasTol {
		return nil, true
	}
	if !hasPol || !hasProv || !uuidRE.MatchString(pol) || !whProviders[prov] {
		return nil, false
	}
	wh := &webhookPolicy{policy: pol, provider: prov}
	if prov == providerGitHub {
		return wh, !hasTol
	}
	if !hasTol || !toleranceRE.MatchString(tol) {
		return nil, false
	}
	wh.toleranceS, _ = strconv.ParseInt(tol, 10, 64)
	if wh.toleranceS < 30 || wh.toleranceS > 3600 {
		return nil, false
	}
	return wh, true
}
