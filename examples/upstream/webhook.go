package main

import (
	"crypto/sha256"
	"encoding/hex"
	"net/http"
	"regexp"
)

const maxReceipts = 100

var sourceRE = regexp.MustCompile(`^[a-z0-9][a-z0-9_-]{0,63}$`)

// signatureHeaders are reported as present/absent only, never their values.
var signatureHeaders = []string{"X-Signature", "X-Hub-Signature-256", "Stripe-Signature", "Webhook-Signature"}

type receipt struct {
	Seq                    uint64 `json:"seq"`
	Source                 string `json:"source"`
	Bytes                  int    `json:"bytes"`
	SHA256                 string `json:"sha256"`
	ContentType            string `json:"content_type"`
	SignatureHeaderPresent bool   `json:"signature_header_present"`
}

func (a *app) registerWebhook(mux *http.ServeMux) {
	mux.HandleFunc("POST /webhooks/{source}", a.receiveWebhook)
	mux.HandleFunc("GET /webhooks/_receipts", a.listReceipts)
}

func (a *app) receiveWebhook(w http.ResponseWriter, r *http.Request) {
	source := r.PathValue("source")
	if !sourceRE.MatchString(source) {
		a.errorJSON(w, http.StatusBadRequest, "invalid_source", "source must match [a-z0-9][a-z0-9_-]{0,63}")
		return
	}
	body, ok := a.readBody(w, r)
	if !ok {
		return
	}
	sum := sha256.Sum256(body)
	ct := r.Header.Get("Content-Type")
	if len(ct) > 200 {
		ct = ct[:200]
	}
	sig := false
	for _, h := range signatureHeaders {
		if r.Header.Get(h) != "" {
			sig = true
			break
		}
	}
	a.mu.Lock()
	a.seq++
	rc := receipt{Seq: a.seq, Source: source, Bytes: len(body), SHA256: hex.EncodeToString(sum[:]), ContentType: ct, SignatureHeaderPresent: sig}
	a.receipts.push(rc)
	a.mu.Unlock()

	a.writeJSON(w, http.StatusAccepted, map[string]any{
		"seq":                      rc.Seq,
		"source":                   rc.Source,
		"bytes":                    rc.Bytes,
		"sha256":                   rc.SHA256,
		"content_type":             rc.ContentType,
		"signature_header_present": rc.SignatureHeaderPresent,
	})
}

func (a *app) listReceipts(w http.ResponseWriter, _ *http.Request) {
	a.mu.Lock()
	list := a.receipts.newestFirst()
	a.mu.Unlock()
	a.writeJSON(w, http.StatusOK, map[string]any{"receipts": list, "count": len(list)})
}
