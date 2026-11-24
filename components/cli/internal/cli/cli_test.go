package cli

import (
	"encoding/json"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
)

func mustContain(t *testing.T, what, got string, subs ...string) {
	t.Helper()
	for _, s := range subs {
		if !strings.Contains(got, s) {
			t.Fatalf("%s lacks %q:\n%s", what, s, got)
		}
	}
}

// ---- login, MFA, tokens ----

func TestLoginPersistsConfig0600(t *testing.T) {
	f := newFakeAPI(t)
	f.handle("POST /api/v1/auth/login", func(w httpWriter, body map[string]any) {
		if body["email"] != "dev@example.test" || body["password"] != "s3cret" {
			writeProblem(w, 401, "bad", "auth.invalid_credentials")
			return
		}
		writeJSON(w, 200, map[string]any{"token": "T123", "expiresAt": "2030-01-01T00:00:00Z"})
	})
	s := newSession(t, nil, sessionOpts{stdin: "s3cret\n"})
	p := filepath.Join(s.cfgDir, "nexus", "config.json")
	if err := os.MkdirAll(filepath.Dir(p), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(p, []byte(`{"server":"http://old"}`), 0o644); err != nil {
		t.Fatal(err)
	}
	if code := s.run("login", "--server", f.srv.URL, "--email", "dev@example.test", "--password-stdin"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	fi, _ := os.Stat(p)
	if fi.Mode().Perm() != 0o600 {
		t.Fatalf("config perm = %o", fi.Mode().Perm())
	}
	var c Config
	b, _ := os.ReadFile(p)
	if err := json.Unmarshal(b, &c); err != nil || c.Token != "T123" || c.Server != f.srv.URL {
		t.Fatalf("config = %s (%v)", b, err)
	}
	if strings.Contains(s.out.String()+s.errb.String(), "s3cret") {
		t.Fatal("password leaked")
	}
	mustContain(t, "stderr", s.errb.String(), "nexus tokens create") // recommends personal tokens

	f.json("GET /api/v1/me", 200, map[string]any{"id": "u", "email": "dev@example.test", "name": "Dev", "locale": "de",
		"memberships": []any{map[string]any{"scope": "subscription", "id": "sb1", "name": "Acme", "role": "developer"}}})
	s2 := newSession(t, nil, sessionOpts{env: map[string]string{"XDG_CONFIG_HOME": s.cfgDir}})
	if code := s2.run("whoami"); code != 0 {
		t.Fatalf("whoami exit %d: %s", code, s2.errb)
	}
	mustContain(t, "whoami", s2.out.String(), "developer (Acme)")
	if got := f.auths[len(f.auths)-1]; got != "Bearer T123" {
		t.Fatalf("auth = %q", got)
	}
}

func TestLoginMFATotp(t *testing.T) {
	f := newFakeAPI(t)
	f.json("POST /api/v1/auth/login", 200, map[string]any{"mfaRequired": true, "challengeId": "ch1", "methods": []string{"totp", "passkey"}, "expiresAt": "2030-01-01T00:00:00Z"})
	f.handle("POST /api/v1/auth/mfa/verify", func(w httpWriter, body map[string]any) {
		if body["challengeId"] != "ch1" || body["method"] != "totp" || body["code"] != "123456" {
			writeProblem(w, 401, "bad code", "mfa.invalid_code")
			return
		}
		writeJSON(w, 200, map[string]any{"token": "MFA", "expiresAt": "2030-01-01T00:00:00Z"})
	})
	s := newSession(t, nil, sessionOpts{stdin: "pw\n123456\n"})
	if code := s.run("login", "--server", f.srv.URL, "--email", "a@b.test", "--password-stdin"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	b, _ := os.ReadFile(filepath.Join(s.cfgDir, "nexus", "config.json"))
	mustContain(t, "config", string(b), `"MFA"`)
	mustContain(t, "prompt", s.errb.String(), "authenticator")
}

func TestLoginMFAWrongCodeFails(t *testing.T) {
	f := newFakeAPI(t)
	f.json("POST /api/v1/auth/login", 200, map[string]any{"mfaRequired": true, "challengeId": "ch1", "methods": []string{"totp"}})
	f.handle("POST /api/v1/auth/mfa/verify", func(w httpWriter, _ map[string]any) {
		writeProblem(w, 401, "Invalid code", "mfa.invalid_code")
	})
	s := newSession(t, nil, sessionOpts{stdin: "pw\n000000\n"})
	if code := s.run("login", "--server", f.srv.URL, "--email", "a@b.test", "--password-stdin"); code != ExitError {
		t.Fatalf("exit %d", code)
	}
	mustContain(t, "stderr", s.errb.String(), "Invalid code")
	if strings.Contains(s.errb.String(), "nexus login") && strings.Contains(s.errb.String(), "Hint") {
		t.Fatal("login hint after wrong MFA code")
	}
	if _, err := os.Stat(filepath.Join(s.cfgDir, "nexus", "config.json")); err == nil {
		t.Fatal("config written without token")
	}
}

func TestLoginPasskeyOnlyRefused(t *testing.T) {
	f := newFakeAPI(t)
	f.json("POST /api/v1/auth/login", 200, map[string]any{"mfaRequired": true, "challengeId": "ch1", "methods": []string{"passkey"}})
	s := newSession(t, nil, sessionOpts{stdin: "pw\n"})
	if code := s.run("login", "--server", f.srv.URL, "--email", "a@b.test", "--password-stdin"); code != ExitUsage {
		t.Fatalf("exit %d", code)
	}
	mustContain(t, "stderr", s.errb.String(), "passkey", "personal token", "--token-stdin")
	if f.count("POST /api/v1/auth/mfa/verify") != 0 {
		t.Fatal("verify called for passkey-only")
	}
}

func TestLoginTokenStdin(t *testing.T) {
	f := newFakeAPI(t)
	f.handle("GET /api/v1/me", func(w httpWriter, _ map[string]any) {
		writeJSON(w, 200, map[string]any{"id": "u", "email": "ci@example.test"})
	})
	s := newSession(t, nil, sessionOpts{stdin: "nxt_secret\n", env: map[string]string{"NEXUS_TOKEN": "other"}})
	if code := s.run("login", "--server", f.srv.URL, "--token-stdin"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	if got := f.auths[len(f.auths)-1]; got != "Bearer nxt_secret" {
		t.Fatalf("auth = %q", got)
	}
	b, _ := os.ReadFile(filepath.Join(s.cfgDir, "nexus", "config.json"))
	mustContain(t, "config", string(b), "nxt_secret")
}

func TestLogoutRevokesAndClears(t *testing.T) {
	f := newFakeAPI(t)
	f.handle("POST /api/v1/auth/logout", func(w httpWriter, _ map[string]any) { w.WriteHeader(204) })
	s := newSession(t, f, sessionOpts{})
	_ = os.MkdirAll(filepath.Join(s.cfgDir, "nexus"), 0o700)
	_ = os.WriteFile(filepath.Join(s.cfgDir, "nexus", "config.json"), []byte(`{"server":"x","token":"t"}`), 0o600)
	if code := s.run("logout"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	if f.count("POST /api/v1/auth/logout") != 1 {
		t.Fatal("logout not called")
	}
	b, _ := os.ReadFile(filepath.Join(s.cfgDir, "nexus", "config.json"))
	if strings.Contains(string(b), `"token"`) {
		t.Fatalf("token kept: %s", b)
	}
}

func TestTokensListPaginates(t *testing.T) {
	f2 := newFakeAPI(t)
	total := 150
	f2.mux.HandleFunc("GET /api/v1/me/tokens", func(w httpWriter, r *httpRequest) {
		p, _ := strconv.Atoi(r.URL.Query().Get("page"))
		n := 100
		if p == 2 {
			n = 50
		}
		items := make([]any, 0, n)
		for i := 0; i < n; i++ {
			items = append(items, map[string]any{"id": "t" + strconv.Itoa((p-1)*100+i), "name": "n", "prefix": "nxt_", "status": "active", "extra": "keep"})
		}
		writeJSON(w, 200, map[string]any{"items": items, "total": total, "page": p, "perPage": 100})
	})
	s := newSession(t, f2, sessionOpts{})
	if code := s.run("tokens", "list", "--json"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	var env struct {
		Items []map[string]any `json:"items"`
		Total int              `json:"total"`
	}
	if err := json.Unmarshal(s.out.Bytes(), &env); err != nil {
		t.Fatal(err)
	}
	if len(env.Items) != 150 || env.Total != 150 || env.Items[0]["extra"] != "keep" {
		t.Fatalf("items=%d total=%d", len(env.Items), env.Total)
	}
	if f2.count("GET /api/v1/me/tokens") != 2 {
		t.Fatalf("calls: %v", f2.callList())
	}
	// single page passthrough
	s2 := newSession(t, f2, sessionOpts{})
	if code := s2.run("tokens", "list", "--page", "2", "--per-page", "100", "--json"); code != 0 {
		t.Fatal(s2.errb)
	}
	var one struct {
		Items []any `json:"items"`
		Page  int   `json:"page"`
	}
	_ = json.Unmarshal(s2.out.Bytes(), &one)
	if len(one.Items) != 50 || one.Page != 2 {
		t.Fatalf("page passthrough: %d items page %d", len(one.Items), one.Page)
	}
}

func TestTokensCreateReauthRetry(t *testing.T) {
	f := newFakeAPI(t)
	f.fixtures()
	f.handle("POST /api/v1/auth/reauth", func(w httpWriter, body map[string]any) {
		if body["method"] != "password" || body["password"] != "pw" {
			writeProblem(w, 401, "bad", "auth.invalid_credentials")
			return
		}
		writeJSON(w, 200, map[string]any{"reauthToken": "RT", "expiresAt": "2030-01-01T00:00:00Z", "method": "password"})
	})
	var reauthHeader string
	f.mux.HandleFunc("POST /api/v1/me/tokens", func(w httpWriter, r *httpRequest) {
		reauthHeader = r.Header.Get("X-Nexus-Reauth")
		if reauthHeader != "RT" {
			writeProblem(w, 403, "Please confirm again", "auth.reauth_required")
			return
		}
		writeJSON(w, 201, map[string]any{"id": "tk1", "name": "ci", "token": "nxt_FULLVALUE", "expiresAt": "2030-01-01T00:00:00Z"})
	})
	s := newSession(t, f, sessionOpts{stdin: "pw\n"})
	if code := s.run("tokens", "create", "ci", "--cap", "service.deploy,service.read", "-s", "Acme Hosting", "--password-stdin"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	if reauthHeader != "RT" {
		t.Fatalf("header = %q", reauthHeader)
	}
	if strings.TrimSpace(s.out.String()) != "nxt_FULLVALUE" {
		t.Fatalf("stdout = %q", s.out.String())
	}
	var posted map[string]any
	for _, c := range f.callList() {
		if strings.HasPrefix(c, "POST /api/v1/me/tokens ") {
			_ = json.Unmarshal([]byte(strings.TrimPrefix(c, "POST /api/v1/me/tokens ")), &posted)
		}
	}
	if posted["subscriptionId"] != "sb1" || len(posted["capabilities"].([]any)) != 2 {
		t.Fatalf("body = %v", posted)
	}
	if strings.Contains(s.errb.String()+s.out.String(), "pw\n") {
		t.Fatal("password leaked")
	}
}

func TestReauthNonInteractiveRefuses(t *testing.T) {
	f := newFakeAPI(t)
	f.json("POST /api/v1/me/tokens", 403, map[string]any{"status": 403, "title": "re-auth", "code": "auth.reauth_required"})
	s := newSession(t, f, sessionOpts{})
	if code := s.run("tokens", "create", "ci", "--cap", "a"); code != ExitUsage {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	mustContain(t, "stderr", s.errb.String(), "--password-stdin")
	if f.count("POST /api/v1/auth/reauth") != 0 {
		t.Fatal("reauth attempted")
	}
}

func TestTokensRevokeByNameNoPlan(t *testing.T) {
	f := newFakeAPI(t)
	f.json("GET /api/v1/me/tokens", 200, page(map[string]any{"id": "tk9", "name": "ci"}))
	f.handle("DELETE /api/v1/me/tokens/tk9", func(w httpWriter, _ map[string]any) { w.WriteHeader(204) })
	s := newSession(t, f, sessionOpts{})
	if code := s.run("tokens", "revoke", "ci"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	if f.count("DELETE /api/v1/me/tokens/tk9") != 1 {
		t.Fatalf("calls: %v", f.callList())
	}
}

// ---- customers, subscriptions, projects, envs ----

func TestCustomersAndSubscriptions(t *testing.T) {
	f := newFakeAPI(t)
	f.json("GET /api/v1/customers", 200, page(map[string]any{"id": "c1", "name": "Acme", "kind": "company", "status": "active", "summary": map[string]any{"subscriptions": 2, "services": 5}}))
	f.json("GET /api/v1/customers/c1", 200, map[string]any{"id": "c1", "name": "Acme", "kind": "company", "contactEmail": "a@acme.test", "status": "active", "summary": map[string]any{"users": 3}})
	f.json("GET /api/v1/subscriptions", 200, page(sub1))
	f.json("GET /api/v1/subscriptions/sb1", 200, sub1)
	s := newSession(t, f, sessionOpts{})
	if code := s.run("customers", "list"); code != 0 {
		t.Fatal(s.errb)
	}
	mustContain(t, "customers", s.out.String(), "Acme", "company")
	s = newSession(t, f, sessionOpts{})
	if code := s.run("customers", "show", "acme"); code != 0 {
		t.Fatal(s.errb)
	}
	mustContain(t, "show", s.out.String(), "a@acme.test")
	s = newSession(t, f, sessionOpts{})
	if code := s.run("subscriptions", "show", "Acme Hosting"); code != 0 {
		t.Fatal(s.errb)
	}
	mustContain(t, "sub", s.out.String(), "Pro", "Acme Hosting")
	s = newSession(t, f, sessionOpts{})
	if code := s.run("subscriptions", "list", "--customer", "Acme", "--json"); code != 0 {
		t.Fatal(s.errb)
	}
	mustContain(t, "json", s.out.String(), `"planName": "Pro"`)
	if f.count("GET /api/v1/subscriptions?customerId=c1") == 0 {
		t.Fatalf("customer filter missing: %v", f.callList())
	}
}

func TestProjectsListCreateDelete(t *testing.T) {
	f := newFakeAPI(t)
	f.fixtures()
	f.jobOK("POST /api/v1/subscriptions/sb1/projects")
	s := newSession(t, f, sessionOpts{})
	if code := s.run("projects", "list"); code != 0 {
		t.Fatal(s.errb)
	}
	mustContain(t, "list", s.out.String(), "Shop", "shop", "Acme Hosting")
	s = newSession(t, f, sessionOpts{})
	if code := s.run("projects", "create", "Blog", "--isolation", "hardened"); code != 0 { // single subscription is picked
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	mustContain(t, "create", s.out.String(), "Job j1")
	var found bool
	for _, c := range f.callList() {
		if strings.HasPrefix(c, "POST /api/v1/subscriptions/sb1/projects ") && strings.Contains(c, `"isolation":"hardened"`) {
			found = true
		}
	}
	if !found {
		t.Fatalf("calls: %v", f.callList())
	}
}

func planHandler(f *fakeAPI, pattern string, plan map[string]any) *[]map[string]any {
	var bodies []map[string]any
	f.handle(pattern, func(w httpWriter, body map[string]any) {
		bodies = append(bodies, body)
		if body["confirm"] == true {
			writeJSON(w, 202, map[string]any{"id": "j1", "type": "x", "status": "queued", "createdAt": "2026-01-02T03:04:05Z"})
			return
		}
		writeJSON(w, 200, plan)
	})
	return &bodies
}

func TestProjectsDeletePlanConfirmWithReauth(t *testing.T) {
	f := newFakeAPI(t)
	f.fixtures()
	f.json("GET /api/v1/jobs/j1", 200, map[string]any{"id": "j1", "type": "project.delete", "status": "succeeded"})
	f.json("POST /api/v1/auth/reauth", 200, map[string]any{"reauthToken": "RT", "method": "password"})
	var plans, headers int
	f.mux.HandleFunc("DELETE /api/v1/projects/p1", func(w httpWriter, r *httpRequest) {
		if r.Header.Get("X-Nexus-Reauth") != "RT" {
			writeProblem(w, 403, "reauth", "auth.reauth_required")
			return
		}
		headers++
		var body map[string]any
		_ = json.NewDecoder(r.Body).Decode(&body)
		if body["confirm"] == true {
			writeJSON(w, 202, map[string]any{"id": "j1", "type": "project.delete", "status": "queued"})
			return
		}
		plans++
		writeJSON(w, 200, map[string]any{"action": "project.delete", "destructive": true, "steps": []any{
			map[string]any{"key": "plan.delete_project", "params": map[string]any{"name": "Shop"}},
			map[string]any{"key": "plan.mark_deleted", "params": map[string]any{"purgeAfter": "2026-12-01T00:00:00Z"}},
		}})
	})
	s := newSession(t, f, sessionOpts{stdin: "pw\nj\n", tty: true})
	s.app.ReadSecret = func() (string, error) { return "pw", nil }
	s.app.Stdin = strings.NewReader("j\n")
	if code := s.run("projects", "delete", "shop"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	mustContain(t, "plan", s.errb.String(), "Shop", "cannot be undone")
	if plans != 1 || headers != 2 {
		t.Fatalf("plans=%d headers=%d calls=%v", plans, headers, f.callList())
	}
	if f.count("POST /api/v1/auth/reauth") != 1 {
		t.Fatalf("reauth calls: %d", f.count("POST /api/v1/auth/reauth"))
	}
}

func TestPlanDeclineAbortsAndNonTTYRefuses(t *testing.T) {
	f := newFakeAPI(t)
	f.fixtures()
	bodies := planHandler(f, "DELETE /api/v1/domains/dm1", map[string]any{"action": "domain.delete", "steps": []any{map[string]any{"key": "plan.delete_domain", "params": map[string]any{"hostname": "a.test"}}}})
	f.json("GET /api/v1/domains", 200, page(map[string]any{"id": "dm1", "hostname": "a.test"}))
	f.json("GET /api/v1/jobs/j1", 200, map[string]any{"id": "j1", "status": "succeeded"})
	s := newSession(t, f, sessionOpts{stdin: "n\n", tty: true})
	if code := s.run("domains", "remove", "a.test"); code != ExitAborted {
		t.Fatalf("exit %d", code)
	}
	s = newSession(t, f, sessionOpts{})
	if code := s.run("domains", "remove", "a.test"); code != ExitUsage {
		t.Fatalf("non-tty exit %d", code)
	}
	mustContain(t, "stderr", s.errb.String(), "--yes")
	for _, b := range *bodies {
		if b["confirm"] == true {
			t.Fatal("confirmed without consent")
		}
	}
	s = newSession(t, f, sessionOpts{})
	if code := s.run("domains", "remove", "a.test", "--yes"); code != 0 {
		t.Fatalf("--yes exit %d: %s", code, s.errb)
	}
}

func TestPurgeRefusedWithApprovalHint(t *testing.T) {
	f := newFakeAPI(t)
	f.fixtures()
	bodies := planHandler(f, "POST /api/v1/projects/p1/purge", map[string]any{"action": "project.purge", "destructive": true, "steps": []any{
		map[string]any{"key": "plan.purge_project", "params": map[string]any{"name": "Shop"}},
		map[string]any{"key": "plan.second_signature"},
	}})
	s := newSession(t, f, sessionOpts{tty: true, stdin: "j\n"})
	if code := s.run("projects", "purge", "shop", "--yes"); code != ExitUsage {
		t.Fatalf("exit %d", code)
	}
	mustContain(t, "stderr", s.errb.String(), "second signature", "panel")
	for _, b := range *bodies {
		if b["confirm"] == true {
			t.Fatal("confirm sent for x-approval operation")
		}
	}
	// the same for backups delete and envs purge
	f.json("GET /api/v1/backups", 200, page(map[string]any{"id": "b1", "label": "nightly"}))
	planHandler(f, "DELETE /api/v1/backups/b1", map[string]any{"action": "backup.delete", "steps": []any{}})
	s = newSession(t, f, sessionOpts{})
	if code := s.run("backups", "delete", "nightly", "--yes"); code != ExitUsage {
		t.Fatalf("backups delete exit %d", code)
	}
	planHandler(f, "POST /api/v1/environments/e2/purge", map[string]any{"action": "environment.purge", "steps": []any{}})
	s = newSession(t, f, sessionOpts{})
	if code := s.run("envs", "purge", "-p", "shop", "staging", "--yes"); code != ExitUsage {
		t.Fatalf("envs purge exit %d", code)
	}
}

func TestApprovalRequiredFromServerIsExplained(t *testing.T) {
	f := newFakeAPI(t)
	f.fixtures()
	f.handle("DELETE /api/v1/services/s1", func(w httpWriter, body map[string]any) {
		if body["confirm"] == true {
			writeProblem(w, 403, "Second signature required", "approval.required")
			return
		}
		writeJSON(w, 200, map[string]any{"action": "service.delete", "steps": []any{}})
	})
	s := newSession(t, f, sessionOpts{})
	if code := s.run("services", "delete", "web", "--yes"); code != ExitUsage {
		t.Fatalf("exit %d", code)
	}
	mustContain(t, "stderr", s.errb.String(), "panel")
}
