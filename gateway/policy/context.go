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
	}
	rlKeys = []string{"rl_policy", "rl_limit", "rl_window_s", "rl_key_by"}
)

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
}

// parseContext validates context_extensions. ok=false means "invalid" (row 1,
// 503 context_invalid). Any unknown key, grammar violation, partial rl_* set,
// auth=none without rl_*, or rl_key_by=consumer with auth=none is invalid.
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
	present := 0
	for _, k := range rlKeys {
		if _, ok := ce[k]; ok {
			present++
		}
	}
	switch present {
	case 0:
		if c.auth == "none" {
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
