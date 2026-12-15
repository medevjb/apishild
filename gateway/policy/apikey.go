package main

import (
	"crypto/hmac"
	"crypto/sha256"
	"crypto/subtle"
	"encoding/hex"
	"encoding/json"
	"io"
	"regexp"
	"strconv"
	"strings"
)

// API key format, digest and Redis record (GATEWAY_CONTRACT §13.5).

// keyRE: ask_{env_tag}_{prefix}_{secret}, exactly 65 ASCII characters. Comma-
// joined duplicates, whitespace and wrong lengths never match (row 3).
var keyRE = regexp.MustCompile(`^ask_[0-9a-f]{8}_[0-9A-Za-z]{8}_[0-9A-Za-z]{43}$`)

var digestRE = regexp.MustCompile(`^[0-9a-f]{64}$`)

const (
	keyLen       = 65
	envTagStart  = 4
	envTagEnd    = 12
	prefixStart  = 13
	prefixEnd    = 21
	recordFields = 7
)

// keyParts returns env_tag and prefix of a key that matched keyRE.
func keyParts(key string) (envTag, prefix string) {
	return key[envTagStart:envTagEnd], key[prefixStart:prefixEnd]
}

// envTagOf is the last 8 hex characters of the environment UUID (§13.5.1).
func envTagOf(env string) string { return env[len(env)-8:] }

func recordKey(env, prefix string) string { return "apikey:" + env + ":" + prefix }

// keyDigest = HMAC-SHA256(key = pepper bytes, message = full key string).
func keyDigest(pepper []byte, key string) []byte {
	m := hmac.New(sha256.New, pepper)
	m.Write([]byte(key))
	return m.Sum(nil)
}

// digestEqual compares in constant time (PS-02). Both inputs are 32 bytes for
// any record that passed parseRecord; a length mismatch returns false (and
// subtle.ConstantTimeCompare returns immediately only on length, which is
// public: every digest is 32 bytes).
func digestEqual(a, b []byte) bool { return subtle.ConstantTimeCompare(a, b) == 1 }

var zeroDigest = make([]byte, sha256.Size)

type keyRecord struct {
	consumerID string
	digest     []byte
	expiresAt  *int64
}

// parseRecord accepts a record only if it is a JSON object with exactly the 7
// contract members and types (an allowlist, T-PS-02):
//
//	{"consumer_id":uuid,"digest":64hex,"env":uuid,"expires_at":int|null,
//	 "pepper_version":1,"revoked":false,"v":1}
//
// and env equals the route context env. Anything else is "malformed" (row 7).
func parseRecord(raw, env string) (*keyRecord, bool) {
	dec := json.NewDecoder(strings.NewReader(raw))
	dec.UseNumber()
	var m map[string]any
	if err := dec.Decode(&m); err != nil || m == nil {
		return nil, false
	}
	if _, err := dec.Token(); err != io.EOF {
		return nil, false // trailing data
	}
	if len(m) != recordFields {
		return nil, false
	}
	if !isIntLiteral(m["v"], 1) || !isIntLiteral(m["pepper_version"], 1) {
		return nil, false
	}
	if revoked, ok := m["revoked"].(bool); !ok || revoked {
		return nil, false
	}
	if e, ok := m["env"].(string); !ok || e != env {
		return nil, false
	}
	cid, ok := m["consumer_id"].(string)
	if !ok || !uuidRE.MatchString(cid) {
		return nil, false
	}
	d, ok := m["digest"].(string)
	if !ok || !digestRE.MatchString(d) {
		return nil, false
	}
	rec := &keyRecord{consumerID: cid}
	rec.digest, _ = hex.DecodeString(d)
	exp, present := m["expires_at"]
	if !present {
		return nil, false
	}
	if exp != nil {
		n, ok := exp.(json.Number)
		if !ok {
			return nil, false
		}
		v, err := strconv.ParseInt(n.String(), 10, 64)
		if err != nil || strconv.FormatInt(v, 10) != n.String() {
			return nil, false // floats, exponents, leading zeros, "-0"
		}
		rec.expiresAt = &v
	}
	return rec, true
}

func isIntLiteral(v any, want int64) bool {
	n, ok := v.(json.Number)
	return ok && n.String() == strconv.FormatInt(want, 10)
}
