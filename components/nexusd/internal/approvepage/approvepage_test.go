package approvepage

import (
	"crypto/ed25519"
	"encoding/json"
	"fmt"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/approval"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/pqsig"
)

func testHandler() http.Handler { h, _ := ticketHandler(); return h }

func testHandlerCfg() Config {
	return Config{
		Origin: "https://approve.example.com", LoginOrigins: []string{"https://panel.example.org/"},
		NodeID: func() string { return "node_abc" },
		Approvers: func() ([]approval.Approver, error) {
			return []approval.Approver{
				{Name: "Alice", CredentialID: "cred-a", Origin: "https://approve.example.com"},
				{Name: "Other", CredentialID: "cred-b", Origin: "https://other.example.com"},
			}, nil
		},
		Keys:    func() (*pqsig.Verifier, error) { return pqsig.NewVerifierFrom([]ed25519.PublicKey{testPub}, nil) },
		Replay:  &FileReplay{Path: filepath.Join(os.TempDir(), fmt.Sprintf("approve-replay-%d-%d.json", os.Getpid(), time.Now().UnixNano()))},
		Install: Install{Binary: "/usr/local/libexec/opennexus/nexusd", ApproversPath: "/etc/nexusd/approvers.json", StateDir: "/var/lib/nexusd"},
	}
}

func get(h http.Handler, path string) *httptest.ResponseRecorder {
	rec := httptest.NewRecorder()
	h.ServeHTTP(rec, httptest.NewRequest("GET", path, nil))
	return rec
}

// B-04: the page serves its own assets with a strict policy and says what node it belongs to.
func TestPageAndInfo(t *testing.T) {
	h := testHandler()
	page := get(h, "/approve")
	if page.Code != 200 || !strings.Contains(page.Body.String(), "/approve/app.js") {
		t.Fatalf("%d %s", page.Code, page.Body)
	}
	csp := page.Header().Get("Content-Security-Policy")
	for _, want := range []string{"default-src 'none'", "script-src 'self'", "connect-src 'self'", "frame-ancestors 'none'"} {
		if !strings.Contains(csp, want) {
			t.Errorf("CSP lacks %q: %s", want, csp)
		}
	}
	if page.Header().Get("X-Frame-Options") != "DENY" || page.Header().Get("Cache-Control") != "no-store" || page.Header().Get("Referrer-Policy") != "no-referrer" {
		t.Errorf("headers: %v", page.Header())
	}
	if strings.Contains(page.Body.String(), "<script>") || strings.Contains(page.Body.String(), "onclick") {
		t.Error("no inline script: the CSP forbids it")
	}
	for _, p := range []string{"/approve/app.js", "/approve/app.css"} {
		if r := get(h, p); r.Code != 200 || r.Body.Len() == 0 {
			t.Errorf("%s: %d", p, r.Code)
		}
	}
	var info struct {
		NodeID, RPID, Origin string
		Credentials          []struct{ ID, Name string }
	}
	h, mint := ticketHandler()
	rec := postInfo(h, map[string]any{"ticket": mint(approveClaims()), "op": "cell.purge", "target": "c-a", "nonce": "nonce-1234567890123", "notAfter": "2026-11-28T12:00:00Z"})
	if err := json.Unmarshal(rec.Body.Bytes(), &info); err != nil {
		t.Fatal(err)
	}
	if info.NodeID != "node_abc" || info.RPID != "approve.example.com" || info.Origin != "https://approve.example.com" {
		t.Errorf("%+v", info)
	}
	if got := rec.Body.String(); !strings.Contains(got, `"loginOrigins":["https://panel.example.org"]`) {
		t.Errorf("the page learns the login origin (the only postMessage target) from nexusd: %s", got)
	}
	if page.Header().Get("Cross-Origin-Opener-Policy") == "same-origin" {
		t.Error("COOP same-origin would cut window.opener: no hand-back to the panel")
	}
	// the page code: batch support, postMessage only to a known origin, never "*"
	js := get(h, "/approve/app.js").Body.String()
	for _, want := range []string{"targets", "batch:", "opener.postMessage", "returnTarget"} {
		if !strings.Contains(js, want) {
			t.Errorf("app.js lacks %q", want)
		}
	}
	if strings.Contains(js, ", '*')") || strings.Contains(js, ", \"*\")") {
		t.Error("never post to '*'")
	}
	if len(info.Credentials) != 1 || info.Credentials[0].ID != "cred-a" {
		t.Errorf("only approvers of this origin: %+v", info.Credentials)
	}
}

// The page can execute nothing: only GET, no other route.
func TestPageIsReadOnly(t *testing.T) {
	h := testHandler()
	for _, m := range []string{"POST", "PUT", "DELETE", "PATCH"} {
		rec := httptest.NewRecorder()
		h.ServeHTTP(rec, httptest.NewRequest(m, "/approve", strings.NewReader("x")))
		if rec.Code != http.StatusMethodNotAllowed {
			t.Errorf("%s: %d", m, rec.Code)
		}
	}
	for _, p := range []string{"/v1/ops", "/v1/events", "/approve/../v1/ops", "/approve/web/app.js", "/index.html"} {
		if r := get(h, p); r.Code == 200 {
			t.Errorf("%s must not be served: %d", p, r.Code)
		}
	}
}

func TestConfigValidate(t *testing.T) {
	for origin, ok := range map[string]bool{
		"https://approve.example.com": true, "https://approve.example.com:8443": true,
		"http://approve.example.com": false, "https://10.0.0.1": false, "https://[::1]": false,
		"https://approve.example.com/x": false, "https://u:p@approve.example.com": false, "": false,
	} {
		err := Config{Origin: origin}.Validate()
		if (err == nil) != ok {
			t.Errorf("%q: %v", origin, err)
		}
	}
	if (Config{Origin: "https://approve.example.com:8443"}).RPID() != "approve.example.com" {
		t.Error("rpId is the host without port")
	}
}
