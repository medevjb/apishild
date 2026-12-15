package main

import (
	"bytes"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"os"
	"regexp"
	"testing"
)

func TestKeyDigestIsHMACSHA256(t *testing.T) {
	m := hmac.New(sha256.New, tPepper)
	m.Write([]byte(tKey))
	if !bytes.Equal(keyDigest(tPepper, tKey), m.Sum(nil)) {
		t.Fatal("digest is not HMAC-SHA256(pepper, key)")
	}
}

func TestKeyParts(t *testing.T) {
	tag, prefix := keyParts(tKey)
	if tag != "0000a003" || prefix != tPrefix || envTagOf(tEnv) != "0000a003" {
		t.Fatalf("parts %q %q tag %q", tag, prefix, envTagOf(tEnv))
	}
	if recordKey(tEnv, tPrefix) != "apikey:01938f4e-1a00-7000-8000-00000000a003:Pfx12345" {
		t.Fatal(recordKey(tEnv, tPrefix))
	}
}

// PS-02: digests are compared with crypto/subtle; mismatches at the first and
// at the last byte are both rejected, and different lengths never match.
func TestPS02ConstantTimeCompare(t *testing.T) {
	d := keyDigest(tPepper, tKey)
	if !digestEqual(d, append([]byte(nil), d...)) {
		t.Fatal("equal digests rejected")
	}
	first := append([]byte(nil), d...)
	first[0] ^= 1
	last := append([]byte(nil), d...)
	last[len(last)-1] ^= 0x80
	if digestEqual(d, first) || digestEqual(d, last) || digestEqual(d, d[:31]) || digestEqual(d, nil) {
		t.Fatal("mismatching digest accepted")
	}
	// Review aid: no secret comparison in the package uses == / bytes.Equal.
	src, err := os.ReadFile("apikey.go")
	if err != nil {
		t.Fatal(err)
	}
	if !bytes.Contains(src, []byte("subtle.ConstantTimeCompare(a, b) == 1")) {
		t.Fatal("digestEqual must use subtle.ConstantTimeCompare")
	}
	for _, f := range []string{"apikey.go", "decision.go"} {
		b, _ := os.ReadFile(f)
		if regexp.MustCompile(`bytes\.Equal|hmac\.Equal\(|digest\s*==|== *rec\.digest`).Match(b) {
			t.Fatalf("%s compares a secret without digestEqual", f)
		}
	}
}

func TestParseRecordAcceptsContractRecord(t *testing.T) {
	raw := `{"consumer_id":"` + tConsumer + `","digest":"` + hex.EncodeToString(keyDigest(tPepper, tKey)) +
		`","env":"` + tEnv + `","expires_at":1900000000,"pepper_version":1,"revoked":false,"v":1}`
	rec, ok := parseRecord(raw, tEnv)
	if !ok || rec.consumerID != tConsumer || rec.expiresAt == nil || *rec.expiresAt != 1_900_000_000 {
		t.Fatalf("contract record rejected: %v %+v", ok, rec)
	}
	rec, ok = parseRecord(record(t, nil), tEnv)
	if !ok || rec.expiresAt != nil {
		t.Fatalf("null expires_at: %v %+v", ok, rec)
	}
}
