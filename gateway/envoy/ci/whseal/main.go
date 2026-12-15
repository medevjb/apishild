// Command whseal writes GATEWAY_CONTRACT §16.5 webhook secret records for the
// gateway smoke (gateway/envoy/ci/smoke-p6.sh). CI/test only: it is not part of
// any image. Stdlib only, so it runs with `go run` in the pinned Go image with
// no network. It is a separate implementation of the sealer (the backend owns
// the real one), so the smoke checks the policy service's opener against an
// independent writer.
//
// stdin:  JSON array of {"name", "key_hex", "env", "policy", "provider",
//
//	"secrets": [{"id", "secret", "not_after": int|null}]}
//
// stdout: JSON object {name: record}, each record the canonical §16.5 JSON
//
//	{"env","policy","provider","secrets":[{"id","key","not_after"}],"v":1}
//
// key = base64(nonce(12) || AES-256-GCM(secret) || tag(16)), AAD
// "apishield:whsec:v1:{env}:{policy}:{secret id}", fresh random nonce.
package main

import (
	"bytes"
	"crypto/aes"
	"crypto/cipher"
	"crypto/rand"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"os"
	"sort"
)

type secretIn struct {
	ID       string `json:"id"`
	Secret   string `json:"secret"`
	NotAfter *int64 `json:"not_after"`
}

type specIn struct {
	Name     string     `json:"name"`
	KeyHex   string     `json:"key_hex"`
	Env      string     `json:"env"`
	Policy   string     `json:"policy"`
	Provider string     `json:"provider"`
	Secrets  []secretIn `json:"secrets"`
}

// Field order = sorted member names (canonical JSON, §5.1).
type secretOut struct {
	ID       string `json:"id"`
	Key      string `json:"key"`
	NotAfter *int64 `json:"not_after"`
}

type recordOut struct {
	Env      string      `json:"env"`
	Policy   string      `json:"policy"`
	Provider string      `json:"provider"`
	Secrets  []secretOut `json:"secrets"`
	V        int         `json:"v"`
}

func seal(key []byte, env, policy, id, secret string) (string, error) {
	block, err := aes.NewCipher(key)
	if err != nil {
		return "", err
	}
	gcm, err := cipher.NewGCM(block)
	if err != nil {
		return "", err
	}
	nonce := make([]byte, gcm.NonceSize())
	if _, err := rand.Read(nonce); err != nil {
		return "", err
	}
	aad := []byte("apishield:whsec:v1:" + env + ":" + policy + ":" + id)
	return base64.StdEncoding.EncodeToString(gcm.Seal(nonce, nonce, []byte(secret), aad)), nil
}

func canon(v any) (string, error) {
	var b bytes.Buffer
	enc := json.NewEncoder(&b)
	enc.SetEscapeHTML(false)
	if err := enc.Encode(v); err != nil {
		return "", err
	}
	return string(bytes.TrimRight(b.Bytes(), "\n")), nil
}

func run() error {
	var specs []specIn
	if err := json.NewDecoder(os.Stdin).Decode(&specs); err != nil {
		return err
	}
	out := map[string]string{}
	for _, s := range specs {
		key, err := hex.DecodeString(s.KeyHex)
		if err != nil || len(key) != 32 {
			return fmt.Errorf("%s: key_hex must be 64 hex characters", s.Name)
		}
		rec := recordOut{Env: s.Env, Policy: s.Policy, Provider: s.Provider, V: 1}
		for _, sec := range s.Secrets {
			k, err := seal(key, s.Env, s.Policy, sec.ID, sec.Secret)
			if err != nil {
				return err
			}
			rec.Secrets = append(rec.Secrets, secretOut{ID: sec.ID, Key: k, NotAfter: sec.NotAfter})
		}
		sort.Slice(rec.Secrets, func(i, j int) bool { return rec.Secrets[i].ID < rec.Secrets[j].ID })
		c, err := canon(rec)
		if err != nil {
			return err
		}
		out[s.Name] = c
	}
	c, err := canon(out)
	if err != nil {
		return err
	}
	fmt.Println(c)
	return nil
}

func main() {
	if err := run(); err != nil {
		fmt.Fprintln(os.Stderr, "whseal:", err)
		os.Exit(1)
	}
}
