package cli

import (
	"context"
	"encoding/json"
	"os"
	"path/filepath"
	"reflect"
	"strings"
	"sync/atomic"
	"testing"
	"time"
)

func TestLoginPersistsConfig0600(t *testing.T) {
	f := newFakeAPI(t)
	f.handle("POST /api/v1/auth/login", func(w httpWriter, body map[string]any) {
		if body["email"] != "dev@example.test" || body["password"] != "s3cret" {
			writeProblem(w, 401, "bad", "auth.invalid_credentials")
			return
		}
		writeJSON(w, 200, map[string]any{"token": "T123", "expiresAt": "2030-01-01T00:00:00+00:00"})
	})
	s := newSession(t, nil, sessionOpts{stdin: "s3cret\n"})
	// pre-existing config with loose permissions must end up 0600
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
	fi, err := os.Stat(p)
	if err != nil {
		t.Fatal(err)
	}
	if fi.Mode().Perm() != 0o600 {
		t.Fatalf("config perm = %o", fi.Mode().Perm())
	}
	var c Config
	b, _ := os.ReadFile(p)
	if err := json.Unmarshal(b, &c); err != nil || c.Token != "T123" || c.Server != f.srv.URL {
		t.Fatalf("config = %s (%v)", b, err)
	}
	if strings.Contains(s.out.String(), "s3cret") || strings.Contains(s.errb.String(), "s3cret") {
		t.Fatal("password leaked to output")
	}

	// stored config is used; env overrides it
	f.json("GET /api/v1/me", 200, map[string]any{"id": "u", "email": "dev@example.test", "name": "Dev", "locale": "de"})
	s2 := newSession(t, nil, sessionOpts{env: map[string]string{"XDG_CONFIG_HOME": s.cfgDir}})
	if code := s2.run("whoami"); code != 0 {
		t.Fatalf("whoami exit %d: %s", code, s2.errb)
	}
	if got := f.auths[len(f.auths)-1]; got != "Bearer T123" {
		t.Fatalf("auth = %q", got)
	}
	s3 := newSession(t, nil, sessionOpts{env: map[string]string{"XDG_CONFIG_HOME": s.cfgDir, "NEXUS_TOKEN": "ENV", "NEXUS_SERVER": f.srv.URL}})
	if code := s3.run("whoami"); code != 0 {
		t.Fatal(s3.errb)
	}
	if got := f.auths[len(f.auths)-1]; got != "Bearer ENV" {
		t.Fatalf("env override: auth = %q", got)
	}
}

func TestLoginPromptsAndFailure(t *testing.T) {
	f := newFakeAPI(t)
	f.handle("POST /api/v1/auth/login", func(w httpWriter, body map[string]any) {
		writeProblem(w, 401, "E-mail or password is incorrect.", "auth.invalid_credentials")
	})
	s := newSession(t, nil, sessionOpts{stdin: "a@b.c\nwrong\n", env: map[string]string{"NEXUS_SERVER": f.srv.URL}})
	s.app.ReadSecret = func() (string, error) { return readLine(s.app.reader()) }
	if code := s.run("login"); code != 1 {
		t.Fatalf("exit %d", code)
	}
	if !strings.Contains(s.errb.String(), "E-mail or password is incorrect.") {
		t.Fatalf("stderr: %s", s.errb)
	}
	if _, err := os.Stat(filepath.Join(s.cfgDir, "nexus", "config.json")); err == nil {
		t.Fatal("config must not be written on failed login")
	}
	if strings.Contains(s.errb.String(), "auth.invalid_credentials") {
		t.Fatal("code only with --verbose")
	}
	s.errb.Reset()
	s2 := newSession(t, nil, sessionOpts{stdin: "a@b.c\nwrong\n", env: map[string]string{"NEXUS_SERVER": f.srv.URL}})
	s2.app.ReadSecret = func() (string, error) { return readLine(s2.app.reader()) }
	if code := s2.run("login", "--verbose"); code != 1 || !strings.Contains(s2.errb.String(), "auth.invalid_credentials") {
		t.Fatalf("verbose: %d %s", code, s2.errb)
	}
}

func TestLogoutRevokesAndClears(t *testing.T) {
	f := newFakeAPI(t)
	f.handle("POST /api/v1/auth/logout", func(w httpWriter, _ map[string]any) { w.WriteHeader(204) })
	s := newSession(t, nil, sessionOpts{env: map[string]string{"NEXUS_SERVER": f.srv.URL}})
	if err := s.app.saveConfig(Config{Server: f.srv.URL, Token: "T"}); err != nil {
		t.Fatal(err)
	}
	if code := s.run("logout"); code != 0 {
		t.Fatal(s.errb)
	}
	if f.count("POST /api/v1/auth/logout") != 1 || f.auths[0] != "Bearer T" {
		t.Fatalf("calls %v auths %v", f.callList(), f.auths)
	}
	c, _ := s.app.loadConfig()
	if c.Token != "" || c.Server != f.srv.URL {
		t.Fatalf("config after logout: %+v", c)
	}
}

// deleteSiteAPI serves a site delete with plan/confirm semantics.
func deleteSiteAPI(t *testing.T) *fakeAPI {
	f := newFakeAPI(t)
	f.fixtures()
	f.handle("DELETE /api/v1/sites/s1", func(w httpWriter, body map[string]any) {
		if body["confirm"] != true {
			writeJSON(w, 200, map[string]any{"action": "site.delete", "destructive": true, "steps": []any{map[string]any{"key": "plan.delete_site", "params": map[string]any{"name": "web"}}}})
			return
		}
		writeJSON(w, 202, map[string]any{"id": "j1", "type": "site.delete", "status": "queued", "createdAt": "2026-01-01T00:00:00Z"})
	})
	f.json("GET /api/v1/jobs/j1", 200, map[string]any{"id": "j1", "type": "site.delete", "status": "succeeded", "createdAt": "2026-01-01T00:00:00Z"})
	return f
}

func TestPlanConfirmYesAnswer(t *testing.T) {
	f := deleteSiteAPI(t)
	s := newSession(t, f, sessionOpts{stdin: "y\n", tty: true})
	if code := s.run("sites", "delete", "web"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	calls := f.callList()
	var deletes []string
	for _, c := range calls {
		if strings.HasPrefix(c, "DELETE") {
			deletes = append(deletes, c)
		}
	}
	if len(deletes) != 2 || strings.Contains(deletes[0], "confirm") || !strings.Contains(deletes[1], `"confirm":true`) {
		t.Fatalf("plan/confirm sequence wrong: %v", deletes)
	}
	if !strings.Contains(s.errb.String(), "The website web is deleted.") || !strings.Contains(s.errb.String(), "Proceed? [y/N]") {
		t.Fatalf("plan/prompt not shown: %s", s.errb)
	}
	if !strings.Contains(s.out.String(), "succeeded") && !strings.Contains(s.out.String(), "completed successfully") {
		t.Fatalf("stdout: %s", s.out)
	}
}

func TestPlanConfirmNoAnswerAborts(t *testing.T) {
	for _, in := range []string{"n\n", "\n", "", "nein\n"} {
		f := deleteSiteAPI(t)
		s := newSession(t, f, sessionOpts{stdin: in, tty: true})
		if code := s.run("sites", "delete", "web"); code != ExitAborted {
			t.Fatalf("input %q: exit %d, want 3", in, code)
		}
		for _, c := range f.callList() {
			if strings.Contains(c, `"confirm":true`) {
				t.Fatalf("input %q: confirmed call made: %s", in, c)
			}
		}
	}
}

func TestPlanConfirmYesFlag(t *testing.T) {
	f := deleteSiteAPI(t)
	s := newSession(t, f, sessionOpts{tty: false})
	if code := s.run("sites", "delete", "web", "--yes"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	if f.count("DELETE /api/v1/sites/s1 {\"confirm\":true}") != 1 {
		t.Fatalf("calls: %v", f.callList())
	}
}

func TestPlanConfirmNonTTYRefuses(t *testing.T) {
	f := deleteSiteAPI(t)
	s := newSession(t, f, sessionOpts{stdin: "y\n", tty: false})
	if code := s.run("sites", "delete", "web"); code != ExitUsage {
		t.Fatalf("exit %d, want 2", code)
	}
	if !strings.Contains(s.errb.String(), "--yes") {
		t.Fatalf("error should mention --yes: %s", s.errb)
	}
	for _, c := range f.callList() {
		if strings.Contains(c, `"confirm":true`) {
			t.Fatal("must not confirm without consent")
		}
	}
}

func TestPromptLocalized(t *testing.T) {
	f := deleteSiteAPI(t)
	s := newSession(t, f, sessionOpts{stdin: "j\n", tty: true})
	if code := s.run("sites", "delete", "web", "--lang", "de"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	if !strings.Contains(s.errb.String(), "Fortfahren? [j/N]") || !strings.Contains(s.errb.String(), "Die Website web wird gelöscht.") {
		t.Fatalf("stderr: %s", s.errb)
	}
	if f.langs[0] != "de" {
		t.Fatalf("Accept-Language = %q", f.langs[0])
	}
}

func jobAPI(t *testing.T, statuses []string, errCode string) *fakeAPI {
	f := newFakeAPI(t)
	f.fixtures()
	f.json("POST /api/v1/sites/s1/deployments", 202, map[string]any{"id": "j9", "type": "site.deploy", "status": "queued", "createdAt": "2026-01-01T00:00:00Z"})
	var n int32
	f.handle("GET /api/v1/jobs/j9", func(w httpWriter, _ map[string]any) {
		i := int(atomic.AddInt32(&n, 1)) - 1
		if i >= len(statuses) {
			i = len(statuses) - 1
		}
		job := map[string]any{"id": "j9", "type": "site.deploy", "status": statuses[i], "createdAt": "2026-01-01T00:00:00Z"}
		if statuses[i] == "failed" {
			job["error"] = map[string]any{"code": errCode, "params": map[string]any{}}
		}
		writeJSON(w, 200, job)
	})
	return f
}

func TestDeployWaitsForSuccess(t *testing.T) {
	f := jobAPI(t, []string{"running", "running", "succeeded"}, "")
	s := newSession(t, f, sessionOpts{})
	if code := s.run("deploy", "web", "--ref", "v1"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	if f.count("GET /api/v1/jobs/j9") != 3 || s.sleeps != 3 {
		t.Fatalf("polls=%d sleeps=%d", f.count("GET /api/v1/jobs/j9"), s.sleeps)
	}
	if f.count(`POST /api/v1/sites/s1/deployments {"ref":"v1"}`) != 1 {
		t.Fatalf("calls: %v", f.callList())
	}
}

func TestDeployFailedExit4(t *testing.T) {
	f := jobAPI(t, []string{"running", "failed"}, "nexusd.unavailable")
	s := newSession(t, f, sessionOpts{})
	if code := s.run("deploy", "web"); code != ExitJobFail {
		t.Fatalf("exit %d, want 4", code)
	}
	// job error code is rendered from the catalog
	if !strings.Contains(s.errb.String(), "The host agent is unreachable.") {
		t.Fatalf("stderr: %s", s.errb)
	}
}

func TestDeployNoWait(t *testing.T) {
	f := jobAPI(t, []string{"running"}, "")
	s := newSession(t, f, sessionOpts{})
	if code := s.run("deploy", "web", "--no-wait"); code != 0 {
		t.Fatal(s.errb)
	}
	if f.count("GET /api/v1/jobs/") != 0 || !strings.Contains(s.out.String(), "j9") {
		t.Fatalf("no-wait polled: %v / %s", f.callList(), s.out)
	}
}

func TestJobsShowWait(t *testing.T) {
	f := jobAPI(t, []string{"running", "failed"}, "snapshot.not_found")
	s := newSession(t, f, sessionOpts{})
	if code := s.run("jobs", "show", "j9", "--wait"); code != ExitJobFail {
		t.Fatalf("exit %d", code)
	}
	s2 := newSession(t, f, sessionOpts{})
	if code := s2.run("jobs", "show", "j9"); code != 0 {
		t.Fatalf("plain show must not fail the exit code: %d", code)
	}
}

func TestLogsFollowOnlyNewLines(t *testing.T) {
	f := newFakeAPI(t)
	f.fixtures()
	line := func(i int) map[string]any {
		return map[string]any{"time": "2026-01-01T00:00:0" + string(rune('0'+i)) + "Z", "stream": "stdout", "text": "line " + string(rune('0'+i))}
	}
	var polls int32
	f.handle("GET /api/v1/sites/s1/logs", func(w httpWriter, _ map[string]any) {
		switch atomic.AddInt32(&polls, 1) {
		case 1:
			writeJSON(w, 200, []any{line(1), line(2)})
		case 2:
			writeJSON(w, 200, []any{line(1), line(2), line(3)})
		case 3:
			writeJSON(w, 200, []any{line(2), line(3)}) // window rolled, nothing new
		default:
			writeJSON(w, 200, []any{line(2), line(3), line(4)})
		}
	})
	s := newSession(t, f, sessionOpts{})
	s.app.Sleep = func(context.Context, time.Duration) {
		s.sleeps++
		if s.sleeps >= 4 {
			s.cancel()
		}
	}
	if code := s.run("logs", "web", "-n", "50", "-f"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	var got []string
	for _, l := range strings.Split(strings.TrimSpace(s.out.String()), "\n") {
		got = append(got, l[strings.LastIndex(l, " ")-4:])
	}
	want := []string{"line 1", "line 2", "line 3", "line 4"}
	if !reflect.DeepEqual(got, want) {
		t.Fatalf("got %q want %q\nraw: %s", got, want, s.out)
	}
	if f.count("GET /api/v1/sites/s1/logs?lines=50") != 4 {
		t.Fatalf("calls: %v", f.callList())
	}
}

func TestNewLines(t *testing.T) {
	l := func(s ...string) []LogLine {
		var r []LogLine
		for _, x := range s {
			r = append(r, LogLine{Text: x})
		}
		return r
	}
	cases := []struct{ prev, cur, want []LogLine }{
		{nil, l("a"), l("a")},
		{l("a", "b"), l("a", "b"), nil},
		{l("a", "b"), l("b", "c"), l("c")},
		{l("a", "b"), l("x", "y"), l("x", "y")},
		{l("a", "b"), nil, nil},
	}
	for i, c := range cases {
		got := newLines(c.prev, c.cur)
		if len(got) != len(c.want) || (len(got) > 0 && !reflect.DeepEqual(got, c.want)) {
			t.Errorf("case %d: got %v want %v", i, got, c.want)
		}
	}
}

func TestLogsSanitizesControlChars(t *testing.T) {
	f := newFakeAPI(t)
	f.fixtures()
	f.json("GET /api/v1/sites/s1/logs", 200, []any{map[string]any{"time": "2026-01-01T00:00:00Z", "stream": "stderr", "text": "evil\x1b[2Jtext"}})
	s := newSession(t, f, sessionOpts{})
	if code := s.run("logs", "web"); code != 0 {
		t.Fatal(s.errb)
	}
	if strings.Contains(s.out.String(), "\x1b") || !strings.Contains(s.out.String(), "[stderr]") {
		t.Fatalf("out: %q", s.out)
	}
}

func TestResolveByIDNameSlug(t *testing.T) {
	f := newFakeAPI(t)
	f.fixtures()
	f.json("GET /api/v1/sites/s1", 200, site1)
	for _, ref := range []string{"s1", "web", "WEB"} {
		s := newSession(t, f, sessionOpts{})
		if code := s.run("sites", "show", ref, "--json"); code != 0 {
			t.Fatalf("ref %q: %s", ref, s.errb)
		}
	}
	f.json("GET /api/v1/projects/p1", 200, proj1)
	for _, ref := range []string{"p1", "shop", "Shop"} {
		s := newSession(t, f, sessionOpts{})
		if code := s.run("projects", "show", ref); code != 0 {
			t.Fatalf("ref %q: %s", ref, s.errb)
		}
	}
	s := newSession(t, f, sessionOpts{})
	if code := s.run("sites", "show", "nope"); code != 1 || !strings.Contains(s.errb.String(), `"nope" not found`) {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
}

func TestResolveAmbiguousSiteName(t *testing.T) {
	f := newFakeAPI(t)
	p2 := map[string]any{"id": "p2", "name": "Blog", "slug": "blog"}
	f.json("GET /api/v1/projects", 200, []any{proj1, p2})
	f.json("GET /api/v1/projects/p1/sites", 200, []any{site1})
	f.json("GET /api/v1/projects/p2/sites", 200, []any{map[string]any{"id": "s2", "projectId": "p2", "name": "web"}})
	f.json("GET /api/v1/sites/s2", 200, map[string]any{"id": "s2", "name": "web"})
	s := newSession(t, f, sessionOpts{})
	if code := s.run("sites", "show", "web"); code != 1 || !strings.Contains(s.errb.String(), "ambiguous") || !strings.Contains(s.errb.String(), "s1, s2") {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	// --project disambiguates, an id always works
	s2 := newSession(t, f, sessionOpts{})
	if code := s2.run("sites", "show", "web", "--project", "blog"); code != 0 {
		t.Fatalf("--project: %s", s2.errb)
	}
	s3 := newSession(t, f, sessionOpts{})
	if code := s3.run("sites", "show", "s2"); code != 0 {
		t.Fatalf("id: %s", s3.errb)
	}
}

func TestJSONPassthrough(t *testing.T) {
	f := newFakeAPI(t)
	raw := `[{"id":"p1","name":"Shop","slug":"shop","unknownField":{"x":1},"createdAt":"2026-01-02T03:04:05+00:00"}]`
	f.handle("GET /api/v1/projects", func(w httpWriter, _ map[string]any) {
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(raw))
	})
	s := newSession(t, f, sessionOpts{})
	if code := s.run("projects", "list", "--json"); code != 0 {
		t.Fatal(s.errb)
	}
	var a, b any
	if err := json.Unmarshal(s.out.Bytes(), &a); err != nil {
		t.Fatalf("stdout is not JSON: %v\n%s", err, s.out)
	}
	_ = json.Unmarshal([]byte(raw), &b)
	if !reflect.DeepEqual(a, b) {
		t.Fatalf("json differs (fields must pass through untouched): %s", s.out)
	}
	// human table instead, with local time
	s2 := newSession(t, f, sessionOpts{})
	if code := s2.run("projects", "list"); code != 0 || !strings.Contains(s2.out.String(), "2026-01-02 03:04:05") || !strings.Contains(s2.out.String(), "NAME") {
		t.Fatalf("table: %s", s2.out)
	}
}

func TestMergedJSONAcrossProjects(t *testing.T) {
	f := newFakeAPI(t)
	f.json("GET /api/v1/projects", 200, []any{proj1, map[string]any{"id": "p2", "name": "B", "slug": "b"}})
	f.json("GET /api/v1/projects/p1/sites", 200, []any{site1})
	f.json("GET /api/v1/projects/p2/sites", 200, []any{map[string]any{"id": "s2", "name": "x"}})
	s := newSession(t, f, sessionOpts{})
	if code := s.run("sites", "list", "--json"); code != 0 {
		t.Fatal(s.errb)
	}
	var out []map[string]any
	if err := json.Unmarshal(s.out.Bytes(), &out); err != nil || len(out) != 2 {
		t.Fatalf("merged: %v %s", err, s.out)
	}
}

func TestLanguageDetection(t *testing.T) {
	env := func(m map[string]string) func(string) string { return func(k string) string { return m[k] } }
	cases := []struct {
		flag string
		env  map[string]string
		want string
	}{
		{"", nil, "en"},
		{"", map[string]string{"LANG": "de_DE.UTF-8"}, "de"},
		{"", map[string]string{"LC_ALL": "fr_FR.UTF-8", "LANG": "de_DE.UTF-8"}, "fr"},
		{"", map[string]string{"NEXUS_LANG": "es", "LANG": "de_DE.UTF-8"}, "es"},
		{"de", map[string]string{"NEXUS_LANG": "es"}, "de"},
		{"", map[string]string{"LANG": "it_IT.UTF-8"}, "en"},
		{"", map[string]string{"LANG": "C"}, "en"},
		{"", map[string]string{"LC_ALL": "C", "LANG": "de_DE.UTF-8"}, "de"},
		{"xx", map[string]string{"LANG": "de_DE.UTF-8"}, "en"},
		{"", map[string]string{"LANG": "deutsch"}, "en"},
	}
	for _, c := range cases {
		if got := detectLang(c.flag, env(c.env)); got != c.want {
			t.Errorf("detectLang(%q,%v)=%q want %q", c.flag, c.env, got, c.want)
		}
	}
}

func TestCatalogsComplete(t *testing.T) {
	cat := loadCatalog()
	for k := range cat["de"] {
		if _, ok := cat["en"][k]; !ok {
			t.Errorf("key %q in de but not in en", k)
		}
	}
	for k := range cat["en"] {
		if _, ok := cat["de"][k]; !ok {
			t.Errorf("key %q in en but not in de", k)
		}
	}
	for _, l := range []string{"fr", "es"} {
		for k := range cat[l] {
			if _, ok := cat["en"][k]; !ok {
				t.Errorf("%s: key %q not in en", l, k)
			}
		}
	}
}

func TestMissingKeyFallsBackToEnglish(t *testing.T) {
	s := newSession(t, nil, sessionOpts{})
	s.app.cat = catalog{"en": {"a": "English {x}"}, "fr": {}, "de": {"b": "nur de"}}
	s.app.lang = "fr"
	if got := s.app.T("a", "x", "1"); got != "English 1" {
		t.Fatalf("got %q", got)
	}
	if got := s.app.T("unknown.key"); got != "unknown.key" {
		t.Fatalf("got %q", got)
	}
}

func TestNotificationsRendering(t *testing.T) {
	f := newFakeAPI(t)
	f.json("GET /api/v1/notifications", 200, []any{
		map[string]any{"id": "n1", "key": "update.available", "params": map[string]any{"version": "0.3.0", "channel": "stable"}, "severity": "info", "createdAt": "2026-01-01T10:00:00Z"},
		map[string]any{"id": "n2", "key": "future.thing", "params": map[string]any{"b": 2, "a": "x"}, "severity": "warning", "createdAt": "2026-01-01T11:00:00Z", "readAt": "2026-01-01T12:00:00Z"},
	})
	s := newSession(t, f, sessionOpts{})
	if code := s.run("notifications", "--unread"); code != 0 {
		t.Fatal(s.errb)
	}
	out := s.out.String()
	if !strings.Contains(out, "Version 0.3.0 is available on the stable channel.") {
		t.Fatalf("catalog render missing: %s", out)
	}
	if !strings.Contains(out, "future.thing a=x b=2") {
		t.Fatalf("fallback render missing: %s", out)
	}
	if f.count("GET /api/v1/notifications?unread=true") != 1 {
		t.Fatalf("calls: %v", f.callList())
	}
	s2 := newSession(t, f, sessionOpts{env: map[string]string{"NEXUS_LANG": "de"}})
	_ = s2.run("notifications")
	if !strings.Contains(s2.out.String(), "Version 0.3.0 ist im Kanal stable verfügbar.") {
		t.Fatalf("de: %s", s2.out)
	}
}

func TestUpdatesApplySendsPlannedVersion(t *testing.T) {
	f := newFakeAPI(t)
	f.handle("POST /api/v1/system/updates/apply", func(w httpWriter, body map[string]any) {
		if body["confirm"] != true {
			writeJSON(w, 200, map[string]any{"action": "system.update", "steps": []any{
				map[string]any{"key": "plan.snapshot_before"},
				map[string]any{"key": "plan.apply_update", "params": map[string]any{"version": "0.2.0"}},
				map[string]any{"key": "plan.reboot_required"},
			}})
			return
		}
		if body["version"] != "0.2.0" {
			writeProblem(w, 409, "changed", "update.version_changed")
			return
		}
		writeJSON(w, 202, map[string]any{"id": "ju", "type": "system.update", "status": "queued", "createdAt": "2026-01-01T00:00:00Z"})
	})
	f.json("GET /api/v1/jobs/ju", 200, map[string]any{"id": "ju", "type": "system.update", "status": "succeeded", "createdAt": "2026-01-01T00:00:00Z"})
	s := newSession(t, f, sessionOpts{})
	if code := s.run("system", "updates", "apply", "--yes"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	if f.count(`POST /api/v1/system/updates/apply {"confirm":true,"version":"0.2.0"}`) != 1 {
		t.Fatalf("calls: %v", f.callList())
	}
	if !strings.Contains(s.errb.String(), "The system is updated to version 0.2.0.") {
		t.Fatalf("plan: %s", s.errb)
	}
}

func TestRollbackAndRestoreSendIDs(t *testing.T) {
	f := newFakeAPI(t)
	f.fixtures()
	plan := map[string]any{"action": "x", "steps": []any{map[string]any{"key": "plan.restore_project", "params": map[string]any{"at": "2026-03-04T05:06:07+00:00"}}}}
	f.handle("POST /api/v1/sites/s1/rollback", func(w httpWriter, b map[string]any) {
		if b["confirm"] != true {
			writeJSON(w, 200, plan)
			return
		}
		writeJSON(w, 202, map[string]any{"id": "jr", "status": "succeeded", "type": "t", "createdAt": "2026-01-01T00:00:00Z"})
	})
	f.handle("POST /api/v1/snapshots/snap9/restore", func(w httpWriter, b map[string]any) {
		if b["confirm"] != true {
			writeJSON(w, 200, plan)
			return
		}
		writeJSON(w, 202, map[string]any{"id": "jr", "status": "succeeded", "type": "t", "createdAt": "2026-01-01T00:00:00Z"})
	})
	s := newSession(t, f, sessionOpts{})
	if code := s.run("rollback", "web", "d7", "-y"); code != 0 {
		t.Fatal(s.errb)
	}
	if f.count(`POST /api/v1/sites/s1/rollback {"confirm":true,"deploymentId":"d7"}`) != 1 || f.count(`POST /api/v1/sites/s1/rollback {"deploymentId":"d7"}`) != 1 {
		t.Fatalf("calls: %v", f.callList())
	}
	if !strings.Contains(s.errb.String(), "The state from 2026-03-04 05:06:07 is restored.") {
		t.Fatalf("plan time not localized: %s", s.errb)
	}
	s2 := newSession(t, f, sessionOpts{})
	if code := s2.run("restore", "snap9", "--yes"); code != 0 {
		t.Fatal(s2.errb)
	}
}

func TestUsageErrors(t *testing.T) {
	f := newFakeAPI(t)
	for _, args := range [][]string{{}, {"nope"}, {"deploy"}, {"deploy", "a", "b"}, {"projects", "bogus"}, {"system", "updates", "channel", "wrong"}, {"projects", "list", "--bogus"}} {
		s := newSession(t, f, sessionOpts{})
		if code := s.run(args...); code != ExitUsage {
			t.Errorf("%v: exit %d, want 2 (%s)", args, code, s.errb)
		}
	}
	s := newSession(t, nil, sessionOpts{})
	if code := s.run("--version"); code != 0 || !strings.HasPrefix(s.out.String(), "nexus ") {
		t.Fatal("version")
	}
	if code := s.run("help"); code != 0 {
		t.Fatal("help")
	}
}

func TestAPIErrorTitleAndCode(t *testing.T) {
	f := newFakeAPI(t)
	f.json("GET /api/v1/projects", 403, map[string]any{"status": 403, "title": "Das dürfen Sie nicht.", "code": "auth.forbidden"})
	s := newSession(t, f, sessionOpts{env: map[string]string{"NEXUS_LANG": "de"}})
	if code := s.run("projects", "list"); code != 1 {
		t.Fatal(code)
	}
	if !strings.Contains(s.errb.String(), "Das dürfen Sie nicht.") || strings.Contains(s.errb.String(), "auth.forbidden") {
		t.Fatalf("stderr: %s", s.errb)
	}
	if f.langs[0] != "de" {
		t.Fatalf("Accept-Language = %q", f.langs[0])
	}
	s2 := newSession(t, f, sessionOpts{})
	_ = s2.run("projects", "list", "-v")
	if !strings.Contains(s2.errb.String(), "auth.forbidden") {
		t.Fatalf("verbose: %s", s2.errb)
	}
}

func TestNoServerConfigured(t *testing.T) {
	s := newSession(t, nil, sessionOpts{})
	if code := s.run("projects", "list"); code != ExitUsage || !strings.Contains(s.errb.String(), "nexus login") {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
}
