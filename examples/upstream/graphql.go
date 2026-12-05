package main

import (
	"encoding/json"
	"mime"
	"net/http"
	"strings"
	"unicode"
)

// This is a fixture, NOT a GraphQL engine (LOCAL_STARTUP §2.2). It answers a
// tiny fixed set of operations matched on a whitespace-normalised query string.
// Everything else gets 400 with a GraphQL "errors" array. instance/mode go in
// "extensions" (the GraphQL response map allows no other top-level keys) and in
// the X-Upstream-* headers.

type gqlRequest struct {
	Query         string         `json:"query"`
	OperationName string         `json:"operationName"`
	Variables     map[string]any `json:"variables"`
}

type gqlOp struct {
	name    string // "" for anonymous
	resolve func(vars map[string]any) (any, string)
}

var gqlOps = map[string]gqlOp{
	normalizeQuery(`{ __typename }`): {
		resolve: func(map[string]any) (any, string) {
			return map[string]any{"__typename": "Query"}, ""
		},
	},
	normalizeQuery(`query Items { items { id name } }`): {
		name: "Items",
		resolve: func(map[string]any) (any, string) {
			return map[string]any{"items": items}, ""
		},
	},
	normalizeQuery(`query Item($id: ID!) { item(id: $id) { id name } }`): {
		name: "Item",
		resolve: func(vars map[string]any) (any, string) {
			id, ok := vars["id"].(string)
			if !ok {
				return nil, "variable $id must be a string"
			}
			for _, it := range items {
				if it.ID == id {
					return map[string]any{"item": it}, ""
				}
			}
			return map[string]any{"item": nil}, ""
		},
	},
}

// normalizeQuery collapses insignificant whitespace (and commas) and removes it
// next to punctuators, so `{__typename}` and `{ __typename }` are equal.
func normalizeQuery(q string) string {
	const punct = "{}()[]:!$=@|&"
	var b strings.Builder
	pending, lastPunct := false, true
	for _, r := range q {
		switch {
		case unicode.IsSpace(r) || r == ',':
			pending = true
		case strings.ContainsRune(punct, r):
			b.WriteRune(r)
			pending, lastPunct = false, true
		default:
			if pending && !lastPunct {
				b.WriteByte(' ')
			}
			b.WriteRune(r)
			pending, lastPunct = false, false
		}
	}
	return b.String()
}

func (a *app) registerGraphQL(mux *http.ServeMux) {
	mux.HandleFunc("/graphql", a.graphql)
}

func (a *app) gqlWrite(w http.ResponseWriter, status int, data any, errMsg string) {
	body := map[string]any{"extensions": map[string]any{"instance": a.instance, "mode": a.mode}}
	if errMsg != "" {
		body["errors"] = []map[string]any{{"message": errMsg}}
	} else {
		body["data"] = data
	}
	writeRaw(w, status, body)
}

func (a *app) graphql(w http.ResponseWriter, r *http.Request) {
	var req gqlRequest
	switch r.Method {
	case http.MethodGet, http.MethodHead:
		q := r.URL.Query()
		req.Query, req.OperationName = q.Get("query"), q.Get("operationName")
		if v := q.Get("variables"); v != "" {
			if err := json.Unmarshal([]byte(v), &req.Variables); err != nil {
				a.gqlWrite(w, http.StatusBadRequest, nil, "variables must be a JSON object")
				return
			}
		}
	case http.MethodPost:
		mt, _, err := mime.ParseMediaType(r.Header.Get("Content-Type"))
		if err != nil || mt != "application/json" {
			a.gqlWrite(w, http.StatusUnsupportedMediaType, nil, "Content-Type must be application/json")
			return
		}
		body, ok := a.readBodyGQL(w, r)
		if !ok {
			return
		}
		if err := json.Unmarshal(body, &req); err != nil {
			a.gqlWrite(w, http.StatusBadRequest, nil, "body must be a JSON object with a query string")
			return
		}
	default:
		w.Header().Set("Allow", "GET, HEAD, POST")
		a.gqlWrite(w, http.StatusMethodNotAllowed, nil, "method not allowed")
		return
	}
	if strings.TrimSpace(req.Query) == "" {
		a.gqlWrite(w, http.StatusBadRequest, nil, "query is required")
		return
	}
	op, ok := gqlOps[normalizeQuery(req.Query)]
	if !ok {
		a.gqlWrite(w, http.StatusBadRequest, nil, "unsupported operation (this fixture answers a fixed set of queries)")
		return
	}
	if req.OperationName != "" && req.OperationName != op.name {
		a.gqlWrite(w, http.StatusBadRequest, nil, "operationName does not match the query")
		return
	}
	data, errMsg := op.resolve(req.Variables)
	if errMsg != "" {
		a.gqlWrite(w, http.StatusBadRequest, nil, errMsg)
		return
	}
	a.gqlWrite(w, http.StatusOK, data, "")
}

func (a *app) readBodyGQL(w http.ResponseWriter, r *http.Request) ([]byte, bool) {
	b, err := readAllCapped(r)
	if err == errTooLarge {
		a.gqlWrite(w, http.StatusRequestEntityTooLarge, nil, "request body exceeds 1 MiB")
		return nil, false
	}
	if err != nil {
		a.gqlWrite(w, http.StatusBadRequest, nil, "could not read request body")
		return nil, false
	}
	return b, true
}
