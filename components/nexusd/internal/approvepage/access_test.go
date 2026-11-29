package approvepage

import (
	"crypto/ed25519"
	"crypto/rand"
	"encoding/base64"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
	"time"
)

var testPub, testPriv = func() (ed25519.PublicKey, ed25519.PrivateKey) {
	pub, priv, _ := ed25519.GenerateKey(rand.Reader)
	return pub, priv
}()

var jtiCounter int

// mintWith signs claims the way the control plane does (App\Auth\ApprovalTicket).
func mintWith(priv ed25519.PrivateKey, c Claims) string {
	raw, _ := json.Marshal(c)
	payload := base64.RawURLEncoding.EncodeToString(raw)
	return payload + "." + base64.RawURLEncoding.EncodeToString(ed25519.Sign(priv, []byte(TicketDomain+payload)))
}

func baseClaims() Claims {
	jtiCounter++
	now := time.Now()
	return Claims{V: 1, Audience: "https://approve.example.com", UserID: "u1", Email: "admin@example.org", JTI: "jti-" + strings.Repeat("x", jtiCounter), Issued: now.Unix(), Expires: now.Add(4 * time.Minute).Unix()}
}

func approveClaims() Claims {
	c := baseClaims()
	c.Purpose, c.Op, c.Target, c.Nonce, c.NotAfter = PurposeApprove, "cell.purge", "c-a", "nonce-1234567890123", "2026-11-28T12:00:00Z"
	return c
}

func registerClaims() Claims {
	c := baseClaims()
	c.Purpose = PurposeRegister
	return c
}

func ticketHandler() (http.Handler, func(Claims) string) {
	cfg := testHandlerCfg()
	return Handler(cfg), func(c Claims) string { return mintWith(testPriv, c) }
}

func postInfo(h http.Handler, body map[string]any) *httptest.ResponseRecorder {
	raw, _ := json.Marshal(body)
	rec := httptest.NewRecorder()
	req := httptest.NewRequest("POST", "/approve/info", strings.NewReader(string(raw)))
	req.RemoteAddr = "203.0.113.7:4444"
	h.ServeHTTP(rec, req)
	return rec
}

func approveBody(ticket string) map[string]any {
	return map[string]any{"ticket": ticket, "op": "cell.purge", "target": "c-a", "nonce": "nonce-1234567890123", "notAfter": "2026-11-28T12:00:00Z"}
}

// Without a ticket the page learns nothing: no node id, no credentials, no login origin.
func TestInfoWithoutTicketIsForbidden(t *testing.T) {
	h := testHandler()
	for name, rec := range map[string]*httptest.ResponseRecorder{
		"GET":        get(h, "/approve/info"),
		"POST empty": postInfo(h, map[string]any{}),
		"POST junk":  postInfo(h, map[string]any{"ticket": "abc.def"}),
	} {
		if rec.Code != http.StatusForbidden {
			t.Errorf("%s: %d", name, rec.Code)
		}
		for _, leak := range []string{"node_abc", "cred-a", "panel.example.org", "approve.example.com"} {
			if strings.Contains(rec.Body.String(), leak) {
				t.Errorf("%s leaks %q: %s", name, leak, rec.Body)
			}
		}
	}
}

func TestValidTicketIsAcceptedOnce(t *testing.T) {
	h, mint := ticketHandler()
	ticket := mint(approveClaims())
	first := postInfo(h, approveBody(ticket))
	if first.Code != 200 || !strings.Contains(first.Body.String(), `"purpose":"approve"`) || !strings.Contains(first.Body.String(), "admin@example.org") {
		t.Fatalf("%d %s", first.Code, first.Body)
	}
	if again := postInfo(h, approveBody(ticket)); again.Code != http.StatusForbidden || !strings.Contains(again.Body.String(), "ticket_used") {
		t.Errorf("a ticket works once: %d %s", again.Code, again.Body)
	}
}

func TestBadTicketsAreRejected(t *testing.T) {
	_, otherPriv, _ := ed25519.GenerateKey(rand.Reader)
	expired := approveClaims()
	expired.Issued, expired.Expires = time.Now().Add(-4*time.Minute).Unix(), time.Now().Add(-time.Minute).Unix()
	tooLong := approveClaims()
	tooLong.Expires = time.Now().Add(time.Hour).Unix()
	foreignAud := approveClaims()
	foreignAud.Audience = "https://approve.other.example"
	noJTI := approveClaims()
	noJTI.JTI = ""
	badPurpose := approveClaims()
	badPurpose.Purpose = "root"
	cases := map[string]string{
		"expired":         mintWith(testPriv, expired),
		"lifetime":        mintWith(testPriv, tooLong),
		"foreign key":     mintWith(otherPriv, approveClaims()),
		"foreign page":    mintWith(testPriv, foreignAud),
		"no id":           mintWith(testPriv, noJTI),
		"unknown purpose": mintWith(testPriv, badPurpose),
	}
	// a request signature of the control plane (no domain prefix) is not a ticket either
	c := approveClaims()
	raw, _ := json.Marshal(c)
	payload := base64.RawURLEncoding.EncodeToString(raw)
	cases["no domain"] = payload + "." + base64.RawURLEncoding.EncodeToString(ed25519.Sign(testPriv, []byte(payload)))
	cases["tampered"] = strings.Replace(mintWith(testPriv, approveClaims()), "a", "b", 1) + "x"
	for name, ticket := range cases {
		h := testHandler()
		if rec := postInfo(h, approveBody(ticket)); rec.Code != http.StatusForbidden {
			t.Errorf("%s: %d %s", name, rec.Code, rec.Body)
		}
	}
}

// The ticket is bound to the operation, target(s), nonce and expiry the page shows; anything else is refused (and the ticket is not burnt by it).
func TestTicketIsBoundToTheRequest(t *testing.T) {
	h, mint := ticketHandler()
	ticket := mint(approveClaims())
	for field, value := range map[string]string{"op": "cell.purge_now", "target": "c-b", "nonce": "nonce-other-0000000", "notAfter": "2026-11-28T12:09:00Z"} {
		body := approveBody(ticket)
		body[field] = value
		if rec := postInfo(h, body); rec.Code != http.StatusForbidden || !strings.Contains(rec.Body.String(), "ticket_mismatch") {
			t.Errorf("%s: %d %s", field, rec.Code, rec.Body)
		}
	}
	if rec := postInfo(h, map[string]any{"ticket": ticket, "register": true}); rec.Code != http.StatusForbidden {
		t.Errorf("an approve ticket must not open the registration: %d", rec.Code)
	}
	if rec := postInfo(h, approveBody(mint(registerClaims()))); rec.Code != http.StatusForbidden {
		t.Errorf("a register ticket must not sign: %d", rec.Code)
	}
	if rec := postInfo(h, approveBody(ticket)); rec.Code != 200 {
		t.Errorf("mismatches do not burn the ticket: %d", rec.Code)
	}
	// batch: the signed target string is "batch:" + the sorted cells
	batch := approveClaims()
	batch.Target = "batch:c-a,c-b"
	body := approveBody(mint(batch))
	body["target"] = "batch:c-a,c-b"
	if rec := postInfo(h, body); rec.Code != 200 {
		t.Errorf("batch: %d %s", rec.Code, rec.Body)
	}
}

// Fail closed: a replay store that cannot write refuses everything.
func TestReplayStoreFailureRefuses(t *testing.T) {
	cfg := testHandlerCfg()
	cfg.Replay = &FileReplay{Path: filepath.Join(t.TempDir(), "missing-dir", "x", "replay.json")}
	rec := postInfo(Handler(cfg), approveBody(mintWith(testPriv, approveClaims())))
	if rec.Code != http.StatusServiceUnavailable || strings.Contains(rec.Body.String(), "node_abc") {
		t.Errorf("%d %s", rec.Code, rec.Body)
	}
	cfg.Keys, cfg.Replay = nil, nil
	if rec := postInfo(Handler(cfg), approveBody(mintWith(testPriv, approveClaims()))); rec.Code == 200 {
		t.Error("without keys and replay store no ticket is valid")
	}
}

func TestReplayStorePersists(t *testing.T) {
	path := filepath.Join(t.TempDir(), "replay.json")
	exp := time.Now().Add(time.Minute)
	if err := (&FileReplay{Path: path}).Use("j1", exp); err != nil {
		t.Fatal(err)
	}
	if err := (&FileReplay{Path: path}).Use("j1", exp); err != ErrTicketUsed {
		t.Errorf("a restart must not make a ticket usable again: %v", err)
	}
}

func TestFailuresAreRateLimited(t *testing.T) {
	h := testHandler()
	var last int
	for i := 0; i < failsPerClient+2; i++ {
		last = postInfo(h, map[string]any{"ticket": "bad.ticket"}).Code
	}
	if last != http.StatusTooManyRequests {
		t.Errorf("after %d failures: %d", failsPerClient+2, last)
	}
}

func TestRegistrationInfoPrintsTheCommandOfThisInstallation(t *testing.T) {
	h, mint := ticketHandler()
	rec := postInfo(h, map[string]any{"ticket": mint(registerClaims()), "register": true})
	if rec.Code != 200 {
		t.Fatalf("%d %s", rec.Code, rec.Body)
	}
	var info struct{ Purpose, User, Command string }
	if err := json.Unmarshal(rec.Body.Bytes(), &info); err != nil {
		t.Fatal(err)
	}
	if info.Purpose != PurposeRegister || info.User != "admin@example.org" {
		t.Errorf("%+v", info)
	}
	for _, want := range []string{
		"sudo /usr/local/libexec/opennexus/nexusd approver add", `--name "admin@example.org"`, "--credential-id {{CREDENTIAL_ID}}", "--public-key /home/<benutzer>/approver-key.pem",
		"--rp-id approve.example.com", "--origin https://approve.example.com", "--login-origin https://panel.example.org",
		"--approvers /etc/nexusd/approvers.json", "--state-dir /var/lib/nexusd",
	} {
		if !strings.Contains(info.Command, want) {
			t.Errorf("command lacks %q: %s", want, info.Command)
		}
	}
	if strings.Contains(info.Command, "./approver-key.pem") || strings.Contains(info.Command, " approver-key.pem") {
		t.Errorf("the key path must be absolute (sudo runs elsewhere): %s", info.Command)
	}
	// an approver registration lists no credentials of other origins and a ticket for it is single use as well
	if again := postInfo(h, map[string]any{"ticket": mint(registerClaims()), "register": true}); again.Code != 200 {
		t.Errorf("a second ticket: %d", again.Code)
	}
}

func TestCommandQuoting(t *testing.T) {
	cfg := testHandlerCfg()
	cfg.Install = Install{Binary: "/opt/my nexus/nexusd", ApproversPath: "/etc/it's/approvers.json", StateDir: "/var/lib/nexusd"}
	cmd := cfg.RegisterCommand(`a"$(x)` + "`b`")
	for _, want := range []string{`'/opt/my nexus/nexusd'`, `--name "a\"\$(x)\` + "`b\\`" + `"`, `'/etc/it'\''s/approvers.json'`} {
		if !strings.Contains(cmd, want) {
			t.Errorf("lacks %q: %s", want, cmd)
		}
	}
}

// Checkpoint 2 (ST-06): the limit is for failures. Junk from the internet (any client address, it comes from a header) must not lock the
// administrator out of the page: a ticket with a valid signature is served even while the limit is reached.
func TestAValidTicketIsServedWhileFailuresAreLimited(t *testing.T) {
	h, mint := ticketHandler()
	for i := 0; i < failsOverall+5; i++ {
		raw, _ := json.Marshal(map[string]any{"ticket": "bad.ticket"})
		req := httptest.NewRequest("POST", "/approve/info", strings.NewReader(string(raw)))
		req.RemoteAddr = "198.51.100.9:1"
		req.Header.Set("CF-Connecting-IP", "192.0.2."+strconv.Itoa(i%250)) // the attacker picks a new address each time
		h.ServeHTTP(httptest.NewRecorder(), req)
	}
	if rec := postInfo(h, map[string]any{"ticket": "bad.ticket"}); rec.Code != http.StatusTooManyRequests {
		t.Fatalf("junk while limited: %d", rec.Code)
	}
	if rec := postInfo(h, map[string]any{"ticket": "bad.ticket", "register": true}); rec.Code != http.StatusTooManyRequests {
		t.Fatalf("junk while limited: %d", rec.Code)
	}
	if rec := postInfo(h, approveBody(mint(approveClaims()))); rec.Code != 200 {
		t.Fatalf("valid ticket while limited: %d %s", rec.Code, rec.Body)
	}
	// a signed ticket for another request is still refused (and stays single use)
	if rec := postInfo(h, map[string]any{"ticket": mint(approveClaims()), "op": "cell.purge", "target": "c-other", "nonce": "nonce-1234567890123", "notAfter": "2026-11-28T12:00:00Z"}); rec.Code != http.StatusForbidden {
		t.Fatalf("mismatch while limited: %d", rec.Code)
	}
}
