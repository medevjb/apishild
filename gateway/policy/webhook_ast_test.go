package main

import (
	"fmt"
	"go/ast"
	"go/importer"
	"go/parser"
	"go/token"
	"go/types"
	"os"
	"path"
	"path/filepath"
	"strings"
	"testing"
)

// WH-02: constant-time comparison, enforced on the source.
//
// The webhook source (webhook.go) is parsed and type-checked together with the
// rest of the package, and these rules are applied to webhook.go:
//
//	R1  no call to a variable-time or alternative comparison: bytes.Equal,
//	    bytes.Compare, bytes.EqualFold, subtle.ConstantTimeCompare /
//	    ConstantTimeEq / ConstantTimeByteEq (the contract wants hmac.Equal and
//	    nothing else, e.g. not ConstantTimeCompare over hex strings),
//	    reflect.DeepEqual, slices.Equal, slices.Compare, strings.Compare,
//	    strings.EqualFold;
//	R2  no ==, != or switch over a byte, a byte array (e.g. two
//	    sha256.Sum256 results) or a byte slice other than against nil, and none
//	    over "tainted" text: a string(…) conversion of bytes, the result of
//	    hex/base64 encoding or fmt formatting, a variable assigned from such an
//	    expression, or the result of a package function that returns one;
//	R4  hmac.Equal is called, and only inside matchSignatures;
//	R5  matchSignatures has no return, break, continue or goto inside its loops
//	    (every (secret, candidate) pair is compared: no early exit);
//	R6  matchSignatures exists.
//
// TestWH02CheckerCatchesRegressions proves each rule fires on a deliberately
// broken snippet (and stays quiet on a correct one), so a regression in
// webhook.go cannot pass unnoticed.

const matchFuncName = "matchSignatures"

var bannedCompare = map[string]bool{
	"bytes.Equal": true, "bytes.Compare": true, "bytes.EqualFold": true,
	"crypto/subtle.ConstantTimeCompare": true, "crypto/subtle.ConstantTimeEq": true, "crypto/subtle.ConstantTimeByteEq": true,
	"reflect.DeepEqual": true, "slices.Equal": true, "slices.Compare": true,
	"strings.Compare": true, "strings.EqualFold": true,
}

var textEncoders = map[string]bool{
	"encoding/hex.EncodeToString": true, "encoding/hex.Encode": true, "encoding/hex.Dump": true,
	"encoding/base64.EncodeToString": true, "encoding/base64.Encode": true,
	"fmt.Sprintf": true, "fmt.Sprint": true, "fmt.Sprintln": true, "strconv.Quote": true,
}

// tolerantImporter type-checks against real export data where the go command
// can provide it and substitutes an empty package otherwise; the rules only
// need the types of expressions in webhook.go, which are stdlib types.
type tolerantImporter struct{ imp types.Importer }

func (t tolerantImporter) Import(p string) (*types.Package, error) {
	if pkg, err := t.imp.Import(p); err == nil {
		return pkg, nil
	}
	return types.NewPackage(p, path.Base(p)), nil
}

type ctChecker struct {
	fset       *token.FileSet
	info       *types.Info
	imports    map[string]string // local name -> import path (fallback when types are missing)
	tainted    map[types.Object]bool
	violations []string
	hmacCalls  int
}

// analyzeConstantTime type-checks files and applies R1-R6 to target.
func analyzeConstantTime(fset *token.FileSet, files []*ast.File, target *ast.File) ([]string, int) {
	info := &types.Info{
		Types: map[ast.Expr]types.TypeAndValue{},
		Uses:  map[*ast.Ident]types.Object{},
		Defs:  map[*ast.Ident]types.Object{},
	}
	conf := types.Config{Importer: tolerantImporter{importer.Default()}, Error: func(error) {}}
	_, _ = conf.Check(target.Name.Name, fset, files, info)
	c := &ctChecker{fset: fset, info: info, imports: map[string]string{}, tainted: map[types.Object]bool{}}
	for _, im := range target.Imports {
		p := strings.Trim(im.Path.Value, `"`)
		name := path.Base(p)
		if im.Name != nil {
			name = im.Name.Name
		}
		c.imports[name] = p
	}
	c.propagateTaint(target)
	c.check(target)
	return c.violations, c.hmacCalls
}

func (c *ctChecker) report(n ast.Node, rule, msg string) {
	c.violations = append(c.violations, fmt.Sprintf("%s: %s %s", c.fset.Position(n.Pos()), rule, msg))
}

// callee returns "importpath.Name" for a package function or method call.
func (c *ctChecker) callee(call *ast.CallExpr) string {
	var id *ast.Ident
	switch f := call.Fun.(type) {
	case *ast.SelectorExpr:
		id = f.Sel
		if fn, ok := c.info.Uses[id].(*types.Func); ok && fn.Pkg() != nil {
			return fn.Pkg().Path() + "." + fn.Name()
		}
		if x, ok := f.X.(*ast.Ident); ok {
			if p, ok := c.imports[x.Name]; ok {
				return p + "." + id.Name
			}
		}
		return ""
	case *ast.Ident:
		id = f
	default:
		return ""
	}
	if fn, ok := c.info.Uses[id].(*types.Func); ok && fn.Pkg() != nil {
		return fn.Pkg().Path() + "." + fn.Name()
	}
	return ""
}

func (c *ctChecker) typeOf(e ast.Expr) types.Type {
	if tv, ok := c.info.Types[e]; ok {
		return tv.Type
	}
	return nil
}

func isByteType(t types.Type) bool {
	if t == nil {
		return false
	}
	switch u := t.Underlying().(type) {
	case *types.Basic:
		return u.Kind() == types.Uint8
	case *types.Array:
		return isByteType(u.Elem())
	case *types.Slice:
		return isByteType(u.Elem())
	}
	return false
}

func (c *ctChecker) isNil(e ast.Expr) bool {
	if tv, ok := c.info.Types[e]; ok && tv.IsNil() {
		return true
	}
	id, ok := e.(*ast.Ident)
	return ok && id.Name == "nil"
}

// isBytesToString: string(x) where x is a byte slice or array.
func (c *ctChecker) isBytesToString(call *ast.CallExpr) bool {
	if len(call.Args) != 1 {
		return false
	}
	tv, ok := c.info.Types[call.Fun]
	if ok && tv.IsType() {
		b, isBasic := tv.Type.Underlying().(*types.Basic)
		return isBasic && b.Info()&types.IsString != 0 && isByteType(c.typeOf(call.Args[0]))
	}
	id, ok := call.Fun.(*ast.Ident)
	return ok && id.Name == "string" && isByteType(c.typeOf(call.Args[0]))
}

func (c *ctChecker) objOf(id *ast.Ident) types.Object {
	if o := c.info.Defs[id]; o != nil {
		return o
	}
	return c.info.Uses[id]
}

// taintedExpr: the expression carries encoded MAC/signature text.
func (c *ctChecker) taintedExpr(e ast.Expr) bool {
	found := false
	ast.Inspect(e, func(n ast.Node) bool {
		if found {
			return false
		}
		switch x := n.(type) {
		case *ast.Ident:
			if o := c.objOf(x); o != nil && c.tainted[o] {
				found = true
			}
		case *ast.CallExpr:
			if textEncoders[c.callee(x)] || c.isBytesToString(x) {
				found = true
			}
		case *ast.FuncLit:
			return false
		}
		return !found
	})
	return found
}

func (c *ctChecker) taint(e ast.Expr) bool {
	id, ok := e.(*ast.Ident)
	if !ok || id.Name == "_" {
		return false
	}
	o := c.objOf(id)
	if o == nil || c.tainted[o] {
		return false
	}
	c.tainted[o] = true
	return true
}

// propagateTaint marks variables assigned from tainted expressions and
// package functions that return them, to a fixpoint.
func (c *ctChecker) propagateTaint(f *ast.File) {
	for changed := true; changed; {
		changed = false
		ast.Inspect(f, func(n ast.Node) bool {
			switch x := n.(type) {
			case *ast.AssignStmt:
				for i, l := range x.Lhs {
					r := x.Rhs[0]
					if len(x.Rhs) == len(x.Lhs) {
						r = x.Rhs[i]
					}
					if c.taintedExpr(r) && c.taint(l) {
						changed = true
					}
				}
			case *ast.ValueSpec:
				for i, l := range x.Names {
					if i < len(x.Values) && c.taintedExpr(x.Values[i]) && c.taint(l) {
						changed = true
					}
				}
			case *ast.FuncDecl:
				if x.Body == nil {
					return false
				}
				ast.Inspect(x.Body, func(m ast.Node) bool {
					if r, ok := m.(*ast.ReturnStmt); ok {
						for _, res := range r.Results {
							if c.taintedExpr(res) && c.taint(x.Name) {
								changed = true
							}
						}
					}
					return true
				})
			}
			return true
		})
	}
}

func (c *ctChecker) checkCompare(n ast.Node, x, y ast.Expr) {
	if c.isNil(x) || c.isNil(y) {
		return
	}
	if isByteType(c.typeOf(x)) || isByteType(c.typeOf(y)) {
		c.report(n, "R2", "comparison of bytes or byte arrays (use hmac.Equal)")
		return
	}
	if c.taintedExpr(x) || c.taintedExpr(y) {
		c.report(n, "R2", "comparison of encoded MAC/signature text (use hmac.Equal on the bytes)")
	}
}

func (c *ctChecker) check(f *ast.File) {
	matchFound := false
	for _, d := range f.Decls {
		fd, ok := d.(*ast.FuncDecl)
		if !ok || fd.Body == nil {
			continue
		}
		inMatch := fd.Recv == nil && fd.Name.Name == matchFuncName
		if inMatch {
			matchFound = true
			c.checkNoEarlyExit(fd)
		}
		ast.Inspect(fd.Body, func(n ast.Node) bool {
			switch x := n.(type) {
			case *ast.CallExpr:
				name := c.callee(x)
				if bannedCompare[name] {
					c.report(x, "R1", "call to "+name)
				}
				if name == "crypto/hmac.Equal" {
					c.hmacCalls++
					if !inMatch {
						c.report(x, "R4", "hmac.Equal outside "+matchFuncName)
					}
				}
			case *ast.BinaryExpr:
				if x.Op == token.EQL || x.Op == token.NEQ {
					c.checkCompare(x, x.X, x.Y)
				}
			case *ast.SwitchStmt:
				if x.Tag != nil {
					for _, s := range x.Body.List {
						for _, v := range s.(*ast.CaseClause).List {
							c.checkCompare(v, x.Tag, v)
						}
					}
				}
			}
			return true
		})
	}
	if !matchFound {
		c.violations = append(c.violations, "R6 "+matchFuncName+" not found")
	}
	if c.hmacCalls == 0 {
		c.violations = append(c.violations, "R4 no hmac.Equal call")
	}
}

func (c *ctChecker) checkNoEarlyExit(fd *ast.FuncDecl) {
	ast.Inspect(fd.Body, func(n ast.Node) bool {
		var body *ast.BlockStmt
		switch l := n.(type) {
		case *ast.ForStmt:
			body = l.Body
		case *ast.RangeStmt:
			body = l.Body
		default:
			return true
		}
		ast.Inspect(body, func(m ast.Node) bool {
			switch m.(type) {
			case *ast.ReturnStmt, *ast.BranchStmt:
				c.report(m, "R5", "early exit inside the comparison loops of "+matchFuncName)
			case *ast.FuncLit:
				return false
			}
			return true
		})
		return false
	})
}

// WH-02 on the real source.
func TestWH02ConstantTimeComparison(t *testing.T) {
	fset := token.NewFileSet()
	names, err := filepath.Glob("*.go")
	if err != nil {
		t.Fatal(err)
	}
	var files []*ast.File
	var target *ast.File
	for _, n := range names {
		if strings.HasSuffix(n, "_test.go") {
			continue
		}
		src, err := os.ReadFile(n)
		if err != nil {
			t.Fatal(err)
		}
		f, err := parser.ParseFile(fset, n, src, parser.ParseComments)
		if err != nil {
			t.Fatal(err)
		}
		files = append(files, f)
		if n == "webhook.go" {
			target = f
		}
	}
	if target == nil {
		t.Fatal("webhook.go not found")
	}
	v, calls := analyzeConstantTime(fset, files, target)
	if len(v) != 0 {
		t.Fatalf("WH-02 violations in webhook.go:\n%s", strings.Join(v, "\n"))
	}
	if calls < 1 {
		t.Fatal("no hmac.Equal call found")
	}
}

const ctHeader = `package x

import (
	"bytes"
	"crypto/hmac"
	"crypto/sha256"
	"crypto/subtle"
	"encoding/hex"
	"strings"
)

var _, _, _ = bytes.Equal, hex.EncodeToString, strings.Compare
`

const ctGoodMatch = `
func matchSignatures(keys, cands [][]byte, body []byte) (bool, []byte) {
	matched := make([]byte, 32)
	found := 0
	for _, k := range keys {
		m := hmac.New(sha256.New, k)
		m.Write(body)
		mac := m.Sum(nil)
		for _, c := range cands {
			eq := 0
			if hmac.Equal(mac, c) {
				eq = 1
			}
			subtle.ConstantTimeCopy(eq, matched, mac)
			found |= eq
		}
	}
	return found == 1, matched
}
`

// The checker itself: every rule fires on a broken snippet, and a correct
// snippet (nil checks, length checks, hex used only to build a key) is clean.
func TestWH02CheckerCatchesRegressions(t *testing.T) {
	early := strings.Replace(ctGoodMatch, "eq = 1\n", "return true, mac\n", 1)
	brk := strings.Replace(ctGoodMatch, "eq = 1\n", "eq = 1\n\t\t\t\tbreak\n", 1)
	noHMAC := strings.Replace(ctGoodMatch, "hmac.Equal(mac, c)", "bytes.Equal(mac, c)", 1)
	cases := []struct {
		name string
		src  string
		rule string
	}{
		{"bytes.Equal", ctGoodMatch + "func v(a, b []byte) bool { return bytes.Equal(a, b) }", "R1"},
		{"ConstantTimeCompare over hex", ctGoodMatch + "func v(a []byte, s string) bool { return subtle.ConstantTimeCompare([]byte(hex.EncodeToString(a)), []byte(s)) == 1 }", "R1"},
		{"strings.EqualFold", ctGoodMatch + "func v(a []byte, s string) bool { return strings.EqualFold(hex.EncodeToString(a), s) }", "R1"},
		{"string conversion ==", ctGoodMatch + "func v(a, b []byte) bool { return string(a) == string(b) }", "R2"},
		{"hex text ==", ctGoodMatch + "func v(a []byte, s string) bool { return hex.EncodeToString(a) == s }", "R2"},
		{"hex text via variable", ctGoodMatch + "func v(a []byte, s string) bool {\n\twant := hex.EncodeToString(a)\n\tgot := strings.ToLower(s)\n\treturn got == want\n}", "R2"},
		{"hex text via helper", ctGoodMatch + "func enc(a []byte) string { return hex.EncodeToString(a) }\nfunc v(a []byte, s string) bool { return s != enc(a) }", "R2"},
		{"byte loop", ctGoodMatch + "func v(a, b []byte) bool {\n\tfor i := range a {\n\t\tif a[i] != b[i] {\n\t\t\treturn false\n\t\t}\n\t}\n\treturn true\n}", "R2"},
		{"array ==", ctGoodMatch + "func v(a, b []byte) bool { return sha256.Sum256(a) == sha256.Sum256(b) }", "R2"},
		{"switch on string(mac)", ctGoodMatch + "func v(a []byte) bool {\n\tswitch string(a) {\n\tcase \"x\":\n\t\treturn true\n\t}\n\treturn false\n}", "R2"},
		{"early return in matchSignatures", early, "R5"},
		{"break in matchSignatures", brk, "R5"},
		{"hmac.Equal outside matchSignatures", ctGoodMatch + "func v(a, b []byte) bool { return hmac.Equal(a, b) }", "R4"},
		{"no hmac.Equal at all", noHMAC, "R4"},
		{"matchSignatures missing", "func v() {}", "R6"},
	}
	analyze := func(src string) []string {
		fset := token.NewFileSet()
		f, err := parser.ParseFile(fset, "snippet.go", ctHeader+src, 0)
		if err != nil {
			t.Fatalf("snippet does not parse: %v\n%s", err, src)
		}
		v, _ := analyzeConstantTime(fset, []*ast.File{f}, f)
		return v
	}
	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			v := analyze(tc.src)
			hit := false
			for _, s := range v {
				if strings.Contains(s, " "+tc.rule+" ") || strings.HasPrefix(s, tc.rule+" ") {
					hit = true
				}
			}
			if !hit {
				t.Fatalf("rule %s did not fire; violations: %v", tc.rule, v)
			}
		})
	}
	clean := ctGoodMatch + "func ok(a []byte) bool { return a == nil || len(a) == 32 }\n" +
		"func key(a []byte) string { return \"k:\" + hex.EncodeToString(a) }\n" +
		"func names(p string) bool { return p == \"github\" || strings.HasPrefix(p, \"v1\") }\n"
	if v := analyze(clean); len(v) != 0 {
		t.Fatalf("correct snippet flagged: %v", v)
	}
}
