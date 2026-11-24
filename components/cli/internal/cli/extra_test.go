package cli

import (
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func job202(w http.ResponseWriter, resource map[string]any) {
	j := map[string]any{"id": "j1", "type": "x", "status": "queued", "createdAt": "2026-01-02T03:04:05Z"}
	if resource != nil {
		j["resource"] = resource
	}
	writeJSON(w, 202, j)
}

func (f *fakeAPI) jobDone(resource map[string]any) {
	j := map[string]any{"id": "j1", "type": "x", "status": "succeeded", "createdAt": "2026-01-02T03:04:05Z"}
	if resource != nil {
		j["resource"] = resource
	}
	f.json("GET /api/v1/jobs/j1", 200, j)
}

func TestCustomersCreateAndQuiet(t *testing.T) {
	f := newFakeAPI(t)
	f.handle("POST /api/v1/customers", func(w http.ResponseWriter, b map[string]any) {
		if b["name"] != "Acme" || b["contactEmail"] != "a@example.org" || b["kind"] != "company" {
			t.Errorf("body: %v", b)
		}
		writeJSON(w, 201, map[string]any{"id": "c9", "name": "Acme"})
	})
	s := newSession(t, f, sessionOpts{})
	if code := s.run("customers", "create", "Acme", "--email", "a@example.org", "--quiet"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	if strings.TrimSpace(s.out.String()) != "c9" {
		t.Fatalf("quiet output = %q", s.out.String())
	}
	s2 := newSession(t, f, sessionOpts{})
	if code := s2.run("customers", "create", "Acme", "--email", "a@example.org"); code != 0 || !strings.Contains(s2.out.String(), "Created Acme (c9)") {
		t.Fatalf("exit %d out %q", code, s2.out.String())
	}
}

func TestSubscriptionsCreateResolvesCustomerAndPlan(t *testing.T) {
	f := newFakeAPI(t)
	f.json("GET /api/v1/customers", 200, page(map[string]any{"id": "c1", "name": "Acme"}))
	f.json("GET /api/v1/plans", 200, page(map[string]any{"id": "pl1", "name": "Pro"}))
	f.handle("POST /api/v1/subscriptions", func(w http.ResponseWriter, b map[string]any) {
		if b["customerId"] != "c1" || b["planId"] != "pl1" || b["name"] != "Shop" {
			t.Errorf("body: %v", b)
		}
		job202(w, map[string]any{"type": "subscription", "id": "sb7"})
	})
	f.jobDone(map[string]any{"type": "subscription", "id": "sb7"})
	s := newSession(t, f, sessionOpts{})
	if code := s.run("subscriptions", "create", "Shop", "--customer", "Acme", "--plan", "pro", "--quiet"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	if strings.TrimSpace(s.out.String()) != "sb7" {
		t.Fatalf("out %q", s.out.String())
	}
}

func TestDomainsRenamePlanConfirm(t *testing.T) {
	f := newFakeAPI(t)
	f.json("GET /api/v1/domains", 200, page(map[string]any{"id": "d1", "hostname": "old.example.org"}))
	n := 0
	f.handle("POST /api/v1/domains/d1/rename", func(w http.ResponseWriter, b map[string]any) {
		n++
		if n == 1 {
			if b["confirm"] != nil || b["hostname"] != "new.example.org" {
				t.Errorf("plan body: %v", b)
			}
			writeJSON(w, 200, map[string]any{"action": "domain.rename", "steps": []any{map[string]any{"key": "plan.domain_rename_route", "params": map[string]any{}}}})
			return
		}
		if b["confirm"] != true {
			t.Errorf("confirm body: %v", b)
		}
		job202(w, nil)
	})
	f.jobDone(nil)
	s := newSession(t, f, sessionOpts{})
	if code := s.run("domains", "rename", "old.example.org", "new.example.org", "--yes"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	if n != 2 {
		t.Fatalf("calls = %d", n)
	}
}

func TestDomainsTempAddress(t *testing.T) {
	f := newFakeAPI(t)
	f.fixtures()
	f.handle("POST /api/v1/services/s1/temporary-addresses", func(w http.ResponseWriter, b map[string]any) {
		if b["label"] != "demo" {
			t.Errorf("body: %v", b)
		}
		writeJSON(w, 201, map[string]any{"id": "d5", "hostname": "demo.panel.example.org", "kind": "temporary"})
	})
	s := newSession(t, f, sessionOpts{})
	if code := s.run("domains", "temp", "web", "-p", "shop", "--label", "demo"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	if !strings.Contains(s.out.String(), "demo.panel.example.org") {
		t.Fatalf("out %q", s.out.String())
	}
}

func TestDNSRecordsListAddDelete(t *testing.T) {
	f := newFakeAPI(t)
	f.json("GET /api/v1/dns/zones", 200, page(map[string]any{"id": "z1", "domain": "example.org", "recordCount": 1}))
	f.json("GET /api/v1/dns/zones/z1/records", 200, page(map[string]any{"id": "r1", "name": "www.example.org", "type": "A", "value": "192.0.2.1", "ttl": 300}))
	f.handle("POST /api/v1/dns/zones/z1/records", func(w http.ResponseWriter, b map[string]any) {
		if b["type"] != "MX" || b["priority"] != float64(10) || b["name"] != "@" {
			t.Errorf("body: %v", b)
		}
		writeJSON(w, 201, map[string]any{"id": "r2", "name": "example.org"})
	})
	f.handle("DELETE /api/v1/dns/zones/z1/records/r1", func(w http.ResponseWriter, b map[string]any) {
		if b["confirm"] == true {
			job202(w, nil)
			return
		}
		writeJSON(w, 200, map[string]any{"action": "dns.record.delete", "steps": []any{}})
	})
	f.jobDone(nil)
	s := newSession(t, f, sessionOpts{})
	if code := s.run("dns", "records", "list", "example.org"); code != 0 || !strings.Contains(s.out.String(), "192.0.2.1") {
		t.Fatalf("list exit %d out %q err %q", code, s.out.String(), s.errb)
	}
	s = newSession(t, f, sessionOpts{})
	if code := s.run("dns", "records", "add", "example.org", "@", "mx", "mail.example.org", "--priority", "10", "--quiet"); code != 0 || strings.TrimSpace(s.out.String()) != "r2" {
		t.Fatalf("add exit %d out %q err %q", code, s.out.String(), s.errb)
	}
	s = newSession(t, f, sessionOpts{})
	if code := s.run("dns", "records", "delete", "example.org", "r1", "--yes"); code != 0 {
		t.Fatalf("delete exit %d err %q", code, s.errb)
	}
}

func TestBackupTargetsAndPolicyRun(t *testing.T) {
	f := newFakeAPI(t)
	f.json("GET /api/v1/system/backup-targets", 200, page(map[string]any{"id": "bt1", "name": "Hetzner", "type": "s3", "status": "ok"}))
	f.json("GET /api/v1/backup-policies", 200, page(map[string]any{"id": "bp1", "name": "nightly", "scope": map[string]any{"type": "system"}, "schedule": map[string]any{"cron": "0 3 * * *"}, "enabled": true}))
	f.handle("POST /api/v1/backup-policies/bp1/run", func(w http.ResponseWriter, _ map[string]any) { job202(w, nil) })
	f.jobDone(nil)
	s := newSession(t, f, sessionOpts{})
	if code := s.run("backups", "targets"); code != 0 || !strings.Contains(s.out.String(), "Hetzner") {
		t.Fatalf("targets: %d %q", code, s.out.String())
	}
	s = newSession(t, f, sessionOpts{})
	if code := s.run("backups", "policies", "run", "nightly"); code != 0 {
		t.Fatalf("run: %d %q", code, s.errb)
	}
	if f.count("GET /api/v1/jobs/j1") == 0 {
		t.Fatal("job was not polled")
	}
}

func TestBackupPolicyCreate(t *testing.T) {
	f := newFakeAPI(t)
	f.json("GET /api/v1/backup-policies/available-targets", 200, page(map[string]any{"id": "bt1", "name": "Hetzner"}))
	f.handle("POST /api/v1/backup-policies", func(w http.ResponseWriter, b map[string]any) {
		sc := b["scope"].(map[string]any)
		if sc["type"] != "environment" || sc["id"] != "e1" || b["targetIds"].([]any)[0] != "bt1" {
			t.Errorf("body: %v", b)
		}
		writeJSON(w, 201, map[string]any{"id": "bp2", "name": "daily"})
	})
	s := newSession(t, f, sessionOpts{})
	code := s.run("backups", "policies", "create", "daily", "--scope", "environment:e1", "--frequency", "daily", "--at", "03:00", "--targets", "hetzner", "--quiet")
	if code != 0 || strings.TrimSpace(s.out.String()) != "bp2" {
		t.Fatalf("exit %d out %q err %q", code, s.out.String(), s.errb)
	}
}

func TestCronAddRunDelete(t *testing.T) {
	f := newFakeAPI(t)
	f.fixtures()
	f.json("GET /api/v1/environments/e1/cron-jobs", 200, page(map[string]any{"id": "cj1", "name": "cleanup", "schedule": "0 3 * * *", "command": "php artisan x", "enabled": true}))
	f.handle("POST /api/v1/environments/e1/cron-jobs", func(w http.ResponseWriter, b map[string]any) {
		if b["schedule"] != "0 3 * * *" || b["command"] != "php artisan x" {
			t.Errorf("body: %v", b)
		}
		writeJSON(w, 201, map[string]any{"id": "cj2", "name": "cleanup2"})
	})
	f.json("POST /api/v1/environments/e1/cron-jobs/cj1/run", 200, map[string]any{"status": "succeeded", "exitCode": 0, "output": "ok\x1b[31m"})
	f.handle("DELETE /api/v1/environments/e1/cron-jobs/cj1", func(w http.ResponseWriter, b map[string]any) {
		w.WriteHeader(204)
	})
	run := func(args ...string) *session {
		s := newSession(t, f, sessionOpts{})
		if code := s.run(append(args, "-p", "shop", "-e", "production")...); code != 0 {
			t.Fatalf("%v: exit %d: %s", args, code, s.errb)
		}
		return s
	}
	if s := run("cron", "add", "cleanup2", "--schedule", "0 3 * * *", "--command", "php artisan x", "--quiet"); strings.TrimSpace(s.out.String()) != "cj2" {
		t.Fatalf("add out %q", s.out.String())
	}
	if s := run("cron", "list"); !strings.Contains(s.out.String(), "cleanup") {
		t.Fatalf("list out %q", s.out.String())
	}
	if s := run("cron", "run", "cleanup"); !strings.Contains(s.out.String(), "succeeded") || strings.Contains(s.out.String(), "\x1b") {
		t.Fatalf("run out %q", s.out.String())
	}
	if s := run("cron", "delete", "cleanup"); !strings.Contains(s.out.String(), "Done") {
		t.Fatalf("delete out %q", s.out.String())
	}
}

func TestSSHAddShowsPasswordOnce(t *testing.T) {
	f := newFakeAPI(t)
	f.fixtures()
	key := filepath.Join(t.TempDir(), "id.pub")
	_ = os.WriteFile(key, []byte("ssh-ed25519 AAAA test\n"), 0o600)
	f.handle("POST /api/v1/environments/e1/ssh-users", func(w http.ResponseWriter, b map[string]any) {
		keys := b["publicKeys"].([]any)
		if b["username"] != "deploy" || len(keys) != 1 {
			t.Errorf("body: %v", b)
		}
		writeJSON(w, 201, map[string]any{"id": "u1", "username": "deploy", "password": "s3cret-generated"})
	})
	s := newSession(t, f, sessionOpts{})
	if code := s.run("ssh", "add", "deploy", "-p", "shop", "-e", "production", "--key-file", key); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	if !strings.Contains(s.out.String(), "password=s3cret-generated") {
		t.Fatalf("out %q", s.out.String())
	}
	s = newSession(t, f, sessionOpts{})
	if code := s.run("ssh", "add", "deploy", "-p", "shop", "-e", "production"); code != 2 {
		t.Fatalf("missing key/password must be a usage error, got %d", code)
	}
}

func TestPHPSetPlanAndConfirm(t *testing.T) {
	f := newFakeAPI(t)
	f.fixtures()
	n := 0
	f.handle("PUT /api/v1/services/s1/php", func(w http.ResponseWriter, b map[string]any) {
		n++
		if b["version"] != "8.3" || b["memoryLimit"] != "256M" || b["opcache"].(map[string]any)["enabled"] != true {
			t.Errorf("body: %v", b)
		}
		if b["confirm"] == true {
			job202(w, nil)
			return
		}
		writeJSON(w, 200, map[string]any{"action": "php.apply", "steps": []any{map[string]any{"key": "plan.backup_first", "params": map[string]any{}}}})
	})
	f.jobDone(nil)
	s := newSession(t, f, sessionOpts{})
	if code := s.run("php", "set", "web", "-p", "shop", "-e", "production", "--version", "8.3", "memoryLimit=256M", "opcache.enabled=true", "--yes"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	if n != 2 {
		t.Fatalf("calls %d", n)
	}
}

func TestStoreInstallTemplate(t *testing.T) {
	f := newFakeAPI(t)
	f.fixtures()
	f.json("GET /api/v1/store/wordpress", 200, map[string]any{"id": "wordpress", "kind": "template", "name": "WordPress"})
	f.handle("POST /api/v1/environments/e1/services", func(w http.ResponseWriter, b map[string]any) {
		if b["kind"] != "catalog" || b["catalog"].(map[string]any)["catalogId"] != "wordpress" || b["name"] != "blog" {
			t.Errorf("body: %v", b)
		}
		job202(w, map[string]any{"type": "service", "id": "s9"})
	})
	f.jobDone(map[string]any{"type": "service", "id": "s9"})
	s := newSession(t, f, sessionOpts{})
	if code := s.run("store", "install", "wordpress", "-p", "shop", "-e", "production", "--name", "blog", "--quiet"); code != 0 || strings.TrimSpace(s.out.String()) != "s9" {
		t.Fatalf("exit %d out %q err %q", code, s.out.String(), s.errb)
	}
}

func TestStoreInstallExtensionUsesProjectEndpoint(t *testing.T) {
	f := newFakeAPI(t)
	f.fixtures()
	f.json("GET /api/v1/store/linter", 200, map[string]any{"id": "linter", "kind": "extension", "manifest": map[string]any{"permissions": []any{"files.read"}}})
	f.handle("POST /api/v1/projects/p1/extensions", func(w http.ResponseWriter, b map[string]any) {
		if b["storeItemId"] != "linter" || b["acceptPermissions"].([]any)[0] != "files.read" {
			t.Errorf("body: %v", b)
		}
		if b["confirm"] == true {
			job202(w, nil)
			return
		}
		writeJSON(w, 200, map[string]any{"action": "extension.install", "steps": []any{}})
	})
	f.jobDone(nil)
	s := newSession(t, f, sessionOpts{})
	if code := s.run("store", "install", "linter", "-p", "shop", "-e", "production", "-y"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
}

func TestSettingsSetSendsVersionAndChanges(t *testing.T) {
	f := newFakeAPI(t)
	f.json("GET /api/v1/system/settings/general", 200, map[string]any{"version": 4, "brandName": "Old"})
	f.handle("PATCH /api/v1/system/settings/general", func(w http.ResponseWriter, b map[string]any) {
		ch := b["changes"].(map[string]any)
		if b["version"] != float64(4) || ch["brandName"] != "Neu" || ch["limits"].(map[string]any)["max"] != float64(5) {
			t.Errorf("body: %v", b)
		}
		writeJSON(w, 200, map[string]any{"version": 5})
	})
	s := newSession(t, f, sessionOpts{})
	if code := s.run("settings", "set", "general", "brandName=Neu", "limits.max=5"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	s = newSession(t, f, sessionOpts{})
	if code := s.run("settings", "get", "general"); code != 0 || !strings.Contains(s.out.String(), `"brandName": "Old"`) {
		t.Fatalf("get: %d %q", code, s.out.String())
	}
}

func TestStatusShowsHealthAndOverview(t *testing.T) {
	f := newFakeAPI(t)
	f.json("GET /api/v1/health", 200, map[string]any{"status": "ok"})
	f.json("GET /api/v1/overview", 200, map[string]any{"role": "operator"})
	s := newSession(t, f, sessionOpts{})
	if code := s.run("status"); code != 0 || !strings.Contains(s.out.String(), "ok") || !strings.Contains(s.out.String(), "operator") {
		t.Fatalf("status: %d %q", code, s.out.String())
	}
	s = newSession(t, f, sessionOpts{})
	if code := s.run("status", "--json"); code != 0 || !strings.Contains(s.out.String(), `"health"`) {
		t.Fatalf("json: %d %q", code, s.out.String())
	}
}

func TestQuietListPrintsIDsOnly(t *testing.T) {
	f := newFakeAPI(t)
	f.fixtures()
	s := newSession(t, f, sessionOpts{})
	if code := s.run("services", "list", "--quiet"); code != 0 {
		t.Fatalf("exit %d", code)
	}
	if strings.TrimSpace(s.out.String()) != "s1" {
		t.Fatalf("out %q", s.out.String())
	}
}

func TestDeployAndLogsAliases(t *testing.T) {
	f := newFakeAPI(t)
	f.fixtures()
	f.jobOK("POST /api/v1/services/s1/deployments")
	f.json("GET /api/v1/services/s1/logs", 200, map[string]any{"lines": []any{}})
	f.json("GET /api/v1/services/s1", 200, svc1)
	s := newSession(t, f, sessionOpts{})
	if code := s.run("deploy", "web", "-p", "shop", "-e", "production"); code != 0 {
		t.Fatalf("deploy: %d %s", code, s.errb)
	}
	s = newSession(t, f, sessionOpts{})
	if code := s.run("logs", "web", "-p", "shop", "-e", "production"); code != 0 {
		t.Fatalf("logs: %d %s", code, s.errb)
	}
	s = newSession(t, f, sessionOpts{})
	if code := s.run("services", "get", "web", "-p", "shop", "-e", "production"); code != 0 {
		t.Fatalf("services get alias: %d %s", code, s.errb)
	}
}

func TestProblemJSONIsLocalizedByServer(t *testing.T) {
	f := newFakeAPI(t)
	f.handle("GET /api/v1/customers", func(w http.ResponseWriter, _ map[string]any) {
		writeProblem(w, 403, "Dafür fehlt die Berechtigung.", "auth.forbidden")
	})
	s := newSession(t, f, sessionOpts{env: map[string]string{"NEXUS_LANG": "de"}})
	if code := s.run("customers", "list"); code != 1 || !strings.Contains(s.errb.String(), "Dafür fehlt die Berechtigung.") {
		t.Fatalf("exit %d err %q", code, s.errb.String())
	}
	if f.langs[0] != "de" {
		t.Fatalf("Accept-Language = %q", f.langs[0])
	}
}

func TestCompletionBashAndZshFromTable(t *testing.T) {
	s := newSession(t, nil, sessionOpts{})
	if code := s.run("completion", "bash"); code != 0 {
		t.Fatalf("bash: %d %s", code, s.errb)
	}
	out := s.out.String()
	for _, want := range []string{"complete -F _nexus nexus", "dns", "cron", "policies", "--quiet", "services) COMPREPLY"} {
		if !strings.Contains(out, want) {
			t.Errorf("bash completion lacks %q", want)
		}
	}
	s = newSession(t, nil, sessionOpts{})
	if code := s.run("completion", "zsh"); code != 0 || !strings.Contains(s.out.String(), "#compdef nexus") {
		t.Fatalf("zsh: %d %q", code, s.out.String())
	}
	s = newSession(t, nil, sessionOpts{})
	if code := s.run("completion", "fish"); code != 2 {
		t.Fatalf("unknown shell must be usage error, got %d", code)
	}
}

func TestParseKV(t *testing.T) {
	o, err := parseKV([]string{"a=1", "b=true", "c=text", "d.e=null", "f=[1,2]"})
	if err != nil {
		t.Fatal(err)
	}
	if o["a"] != float64(1) || o["b"] != true || o["c"] != "text" || o["d"].(obj)["e"] != nil {
		t.Fatalf("%v", o)
	}
	if _, err := parseKV([]string{"novalue"}); err == nil {
		t.Fatal("expected error")
	}
}
