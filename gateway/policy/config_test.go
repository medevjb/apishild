package main

import (
	"bytes"
	"strings"
	"testing"
	"time"
)

const (
	goodPepper     = "00112233445566778899aabbccddeeff00112233445566778899aabbccddeeff"
	goodWebhookKey = "ffeeddccbbaa99887766554433221100ffeeddccbbaa99887766554433221100"
)

func env(m map[string]string) func(string) (string, bool) {
	return func(k string) (string, bool) {
		v, ok := m[k]
		return v, ok
	}
}

func validEnv() map[string]string {
	return map[string]string{
		"APISHIELD_API_KEY_PEPPER":        goodPepper,
		"APISHIELD_POLICY_REDIS_PASSWORD": "pw",
		"APISHIELD_WEBHOOK_SECRET_KEY":    goodWebhookKey,
	}
}

func TestConfigDefaults(t *testing.T) {
	c, err := loadConfig(env(validEnv()))
	if err != nil {
		t.Fatal(err)
	}
	if c.socket != defaultSocket || c.redisAddr != "redis:6379" || c.redisUser != "apishield_policy" ||
		c.redisTimeout != 100*time.Millisecond || c.poolSize != 64 || c.logLevel != levelInfo || len(c.pepper) != 32 ||
		len(c.webhookKey) != 32 || c.webhookKey[0] != 0xff {
		t.Fatalf("defaults %+v", c)
	}
}

// PS-07: refuse to start on a missing/invalid pepper, missing password, or
// out-of-range values. Errors never echo the pepper.
func TestPS07RefuseToStart(t *testing.T) {
	cases := map[string]map[string]string{
		"missing pepper":   {"APISHIELD_API_KEY_PEPPER": ""},
		"short pepper":     {"APISHIELD_API_KEY_PEPPER": goodPepper[:63]},
		"upper pepper":     {"APISHIELD_API_KEY_PEPPER": strings.ToUpper(goodPepper)},
		"base64 pepper":    {"APISHIELD_API_KEY_PEPPER": "ABEiM0RVZneImaq7zN3u/wARIjNEVWZ3iJmqu8zd7v8="},
		"missing password": {"APISHIELD_POLICY_REDIS_PASSWORD": ""},
		"timeout 0":        {"APISHIELD_POLICY_REDIS_TIMEOUT_MS": "0"},
		"timeout 1001":     {"APISHIELD_POLICY_REDIS_TIMEOUT_MS": "1001"},
		"timeout text":     {"APISHIELD_POLICY_REDIS_TIMEOUT_MS": "100ms"},
		"timeout +100":     {"APISHIELD_POLICY_REDIS_TIMEOUT_MS": "+100"},
		"pool 0":           {"APISHIELD_POLICY_REDIS_POOL_SIZE": "0"},
		"pool 1025":        {"APISHIELD_POLICY_REDIS_POOL_SIZE": "1025"},
		"bad level":        {"APISHIELD_POLICY_LOG_LEVEL": "trace"},
		"bad addr":         {"APISHIELD_POLICY_REDIS_ADDR": "redis"},
		"bad port":         {"APISHIELD_POLICY_REDIS_ADDR": "redis:0"},
		"relative socket":  {"APISHIELD_POLICY_SOCKET": "policy.sock"},
		"socket too long":  {"APISHIELD_POLICY_SOCKET": "/" + strings.Repeat("a", 120)},
	}
	for name, over := range cases {
		t.Run(name, func(t *testing.T) {
			e := validEnv()
			for k, v := range over {
				e[k] = v
			}
			if e["APISHIELD_API_KEY_PEPPER"] == "" {
				delete(e, "APISHIELD_API_KEY_PEPPER")
			}
			_, err := loadConfig(env(e))
			if err == nil {
				t.Fatal("accepted")
			}
			if strings.Contains(err.Error(), e["APISHIELD_API_KEY_PEPPER"]) && e["APISHIELD_API_KEY_PEPPER"] != "" {
				t.Fatal("error echoes the pepper")
			}
		})
	}
}

// serve() exits non-zero before listening when the configuration is invalid.
func TestPS07ServeExitsOnInvalidConfig(t *testing.T) {
	var out bytes.Buffer
	if code := serve(env(map[string]string{"APISHIELD_POLICY_REDIS_PASSWORD": "pw"}), &out); code == 0 {
		t.Fatal("serve started without a pepper")
	}
	if !strings.Contains(out.String(), "APISHIELD_API_KEY_PEPPER") || strings.Contains(out.String(), "pw") {
		t.Fatalf("startup error line %q", out.String())
	}
}

// §16.6: serve() refuses to start without a valid APISHIELD_WEBHOOK_SECRET_KEY
// and names the variable without echoing the value.
func TestPS07ServeExitsWithoutWebhookKey(t *testing.T) {
	for name, v := range map[string]string{"missing": "", "short": goodWebhookKey[:62]} {
		t.Run(name, func(t *testing.T) {
			e := validEnv()
			e["APISHIELD_POLICY_SOCKET"] = "/nonexistent-dir-apishield/policy.sock"
			if v == "" {
				delete(e, "APISHIELD_WEBHOOK_SECRET_KEY")
			} else {
				e["APISHIELD_WEBHOOK_SECRET_KEY"] = v
			}
			var out bytes.Buffer
			if code := serve(env(e), &out); code == 0 {
				t.Fatal("serve started without a valid webhook key")
			}
			if !strings.Contains(out.String(), "APISHIELD_WEBHOOK_SECRET_KEY") || strings.Contains(out.String(), goodWebhookKey[:20]) {
				t.Fatalf("startup error line %q", out.String())
			}
		})
	}
}

// §16.6: refuse to start unless APISHIELD_WEBHOOK_SECRET_KEY is exactly 64
// lower-case hex characters; errors name the variable and never echo the value.
func TestPS07WebhookKeyRefuseToStart(t *testing.T) {
	bad := map[string]string{}
	bad["missing"] = ""
	bad["short"] = goodWebhookKey[:63]
	bad["long"] = goodWebhookKey + "0"
	bad["upper"] = strings.ToUpper(goodWebhookKey)
	bad["base64"] = "/+7dzLuqmYh3ZlVEMyIRAP/u3cy7qpmId2ZVRDMiEQA="
	bad["leading space"] = " " + goodWebhookKey
	bad["non-hex"] = "g" + goodWebhookKey[1:]
	for name, v := range bad {
		t.Run(name, func(t *testing.T) {
			e := validEnv()
			if v == "" {
				delete(e, "APISHIELD_WEBHOOK_SECRET_KEY")
			} else {
				e["APISHIELD_WEBHOOK_SECRET_KEY"] = v
			}
			_, err := loadConfig(env(e))
			if err == nil {
				t.Fatal("accepted")
			}
			if !strings.Contains(err.Error(), "APISHIELD_WEBHOOK_SECRET_KEY") {
				t.Fatalf("error does not name the variable: %v", err)
			}
			if v != "" && strings.Contains(strings.ToLower(err.Error()), strings.ToLower(strings.TrimSpace(v))[:16]) {
				t.Fatal("error echoes the webhook key")
			}
		})
	}
}
