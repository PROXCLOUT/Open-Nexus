package cli

import (
	"context"
	"encoding/json"
	"strings"
	"testing"
	"time"
)

func lastBody(t *testing.T, f *fakeAPI, prefix string, confirmed bool) map[string]any {
	t.Helper()
	var out map[string]any
	for _, c := range f.callList() {
		if strings.HasPrefix(c, prefix+" ") {
			var b map[string]any
			_ = json.Unmarshal([]byte(strings.TrimPrefix(c, prefix+" ")), &b)
			if !confirmed || b["confirm"] == true {
				out = b
			}
		}
	}
	if out == nil {
		t.Fatalf("no call %q in %v", prefix, f.callList())
	}
	return out
}

func TestEnvsListCloneAndPromote(t *testing.T) {
	f := newFakeAPI(t)
	f.fixtures()
	planHandler(f, "POST /api/v1/projects/p1/environments", map[string]any{"action": "environment.create", "steps": []any{
		map[string]any{"key": "plan.clone_environment", "params": map[string]any{"from": "production", "kind": "staging"}},
		map[string]any{"key": "plan.secrets_not_copied"},
	}})
	planHandler(f, "POST /api/v1/environments/e2/promote", map[string]any{"action": "environment.promote", "steps": []any{
		map[string]any{"key": "plan.promote_environment", "params": map[string]any{"from": "staging", "to": "production", "count": 1}},
	}})
	f.json("GET /api/v1/jobs/j1", 200, map[string]any{"id": "j1", "type": "environment.create", "status": "succeeded", "resource": map[string]any{"type": "environment", "id": "e9"}})

	s := newSession(t, f, sessionOpts{})
	if code := s.run("envs", "list", "shop"); code != 0 {
		t.Fatal(s.errb)
	}
	mustContain(t, "list", s.out.String(), "production", "staging")

	s = newSession(t, f, sessionOpts{})
	if code := s.run("envs", "clone", "shop/production", "--name", "preview-1", "--kind", "preview", "--branch", "feat", "--no-data", "--yes"); code != 0 {
		t.Fatalf("clone exit %d: %s", code, s.errb)
	}
	mustContain(t, "plan", s.errb.String(), "production")
	mustContain(t, "out", s.out.String(), "environment e9")
	b := lastBody(t, f, "POST /api/v1/projects/p1/environments", true)
	if b["cloneFromId"] != "e1" || b["kind"] != "preview" || b["copyData"] != false || b["branch"] != "feat" || b["name"] != "preview-1" {
		t.Fatalf("body = %v", b)
	}

	s = newSession(t, f, sessionOpts{})
	if code := s.run("envs", "promote", "-p", "shop", "staging", "-y"); code != 0 {
		t.Fatalf("promote exit %d: %s", code, s.errb)
	}
	lastBody(t, f, "POST /api/v1/environments/e2/promote", true)
}

func TestServicesListFiltersAndJSON(t *testing.T) {
	f := newFakeAPI(t)
	f.fixtures()
	s := newSession(t, f, sessionOpts{})
	if code := s.run("services", "list", "-e", "shop/production", "--kind", "website"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	mustContain(t, "list", s.out.String(), "web", "website", "running")
	if f.count("GET /api/v1/services?environmentId=e1&kind=website") == 0 {
		t.Fatalf("calls: %v", f.callList())
	}
	s = newSession(t, f, sessionOpts{})
	if code := s.run("services", "list", "--json"); code != 0 {
		t.Fatal(s.errb)
	}
	var env struct {
		Items []map[string]any `json:"items"`
	}
	if err := json.Unmarshal(s.out.Bytes(), &env); err != nil || len(env.Items) != 1 || env.Items[0]["currentDeploymentId"] != "d2" {
		t.Fatalf("json = %s (%v)", s.out, err)
	}
}

func TestServicesAmbiguousName(t *testing.T) {
	f := newFakeAPI(t)
	f.json("GET /api/v1/services", 200, page(
		map[string]any{"id": "s1", "name": "web"}, map[string]any{"id": "s2", "name": "WEB"}))
	s := newSession(t, f, sessionOpts{})
	if code := s.run("services", "show", "web"); code != ExitError {
		t.Fatalf("exit %d", code)
	}
	mustContain(t, "stderr", s.errb.String(), "is ambiguous", "s1", "s2", "--env")
}

func TestServicesDeployWaitsAndFails(t *testing.T) {
	f := newFakeAPI(t)
	f.fixtures()
	n := 0
	f.json("POST /api/v1/services/s1/deployments", 202, map[string]any{"id": "j1", "type": "service.deploy", "status": "queued"})
	f.handle("GET /api/v1/jobs/j1", func(w httpWriter, _ map[string]any) {
		n++
		if n < 2 {
			writeJSON(w, 200, map[string]any{"id": "j1", "status": "running"})
			return
		}
		writeJSON(w, 200, map[string]any{"id": "j1", "type": "service.deploy", "status": "failed", "error": map[string]any{"code": "deployment.health_failed", "params": map[string]any{"x": 1}}})
	})
	s := newSession(t, f, sessionOpts{})
	if code := s.run("services", "deploy", "web", "--ref", "main"); code != ExitJobFail {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	mustContain(t, "stderr", s.errb.String(), "j1", "deployment.health_failed")
	if b := lastBody(t, f, "POST /api/v1/services/s1/deployments", false); b["ref"] != "main" {
		t.Fatalf("body %v", b)
	}
	if s.sleeps == 0 {
		t.Fatal("did not poll")
	}
	// --no-wait prints the job id only
	f2 := newFakeAPI(t)
	f2.fixtures()
	f2.json("POST /api/v1/services/s1/deployments", 202, map[string]any{"id": "j7", "type": "service.deploy", "status": "queued"})
	s = newSession(t, f2, sessionOpts{})
	if code := s.run("services", "deploy", "web", "--no-wait"); code != 0 {
		t.Fatal(s.errb)
	}
	mustContain(t, "out", s.out.String(), "j7")
}

func TestServicesRollbackRendersImpact(t *testing.T) {
	f := newFakeAPI(t)
	f.fixtures()
	f.json("GET /api/v1/services/s1/deployments", 200, page(
		map[string]any{"id": "d2", "status": "succeeded"}, map[string]any{"id": "d1", "status": "succeeded"}))
	bodies := planHandler(f, "POST /api/v1/services/s1/rollback", map[string]any{
		"action": "service.rollback", "destructive": true,
		"steps":  []any{map[string]any{"key": "plan.backup_before"}, map[string]any{"key": "plan.rollback_service", "params": map[string]any{"at": "2026-01-02T03:04:05Z", "revision": "abc123"}}},
		"impact": map[string]any{"since": "2026-01-02T03:04:05Z", "changedFiles": 12, "newFiles": 3, "removedFiles": nil, "newDatabaseRows": 40, "preRestoreBackup": true},
	})
	f.json("GET /api/v1/jobs/j1", 200, map[string]any{"id": "j1", "status": "succeeded"})
	s := newSession(t, f, sessionOpts{stdin: "y\n", tty: true})
	if code := s.run("services", "rollback", "web"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	mustContain(t, "plan", s.errb.String(), "abc123", "12 changed files", "3 new files", "40 new database rows", "Proceed? [y/N]", "cannot be undone")
	if strings.Contains(s.errb.String(), "removed files") {
		t.Fatal("null count rendered")
	}
	last := (*bodies)[len(*bodies)-1]
	if last["deploymentId"] != "d1" || last["confirm"] != true { // previous = first non-current
		t.Fatalf("body %v", last)
	}
}

func TestServicesLogsSinceAndFollow(t *testing.T) {
	f := newFakeAPI(t)
	f.fixtures()
	n := 0
	f.handle("GET /api/v1/services/s1/logs", func(w httpWriter, _ map[string]any) {
		n++
		a := map[string]any{"time": "2026-01-02T03:04:05Z", "stream": "stdout", "text": "one"}
		b := map[string]any{"time": "2026-01-02T03:04:06Z", "stream": "stderr", "text": "two \x1b[31mred"}
		c := map[string]any{"time": "2026-01-02T03:04:07Z", "stream": "stdout", "text": "three"}
		switch n {
		case 1:
			writeJSON(w, 200, map[string]any{"items": []any{a, b}})
		default:
			writeJSON(w, 200, map[string]any{"items": []any{a, b, c}})
		}
	})
	s := newSession(t, f, sessionOpts{})
	s.app.Sleep = func(context.Context, time.Duration) {
		s.sleeps++
		if s.sleeps >= 2 {
			s.cancel()
		}
	}
	if code := s.run("services", "logs", "web", "-f", "--since", "10m", "-n", "50"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	out := s.out.String()
	if strings.Count(out, "one") != 1 || strings.Count(out, "three") != 1 {
		t.Fatalf("duplicates or missing:\n%s", out)
	}
	if strings.Contains(out, "\x1b") {
		t.Fatal("control characters not sanitized")
	}
	var sawSince bool
	for _, c := range f.callList() {
		if strings.Contains(c, "/logs?") && strings.Contains(c, "since=") && strings.Contains(c, "lines=50") {
			sawSince = true
		}
	}
	if !sawSince {
		t.Fatalf("calls: %v", f.callList())
	}
	s = newSession(t, f, sessionOpts{})
	if code := s.run("services", "logs", "web", "--since", "soon"); code != ExitUsage {
		t.Fatalf("exit %d", code)
	}
}

func TestServicesEnvGetSetUnset(t *testing.T) {
	f := newFakeAPI(t)
	f.fixtures()
	secret := "hunter2"
	f.json("GET /api/v1/services/s1/env", 200, page(
		map[string]any{"key": "APP_MODE", "value": "prod", "secret": false, "managed": false},
		map[string]any{"key": "API_KEY", "value": nil, "secret": true, "managed": false},
		map[string]any{"key": "DB_URL", "value": "x", "secret": false, "managed": true},
	))
	f.json("PATCH /api/v1/services/s1/env", 200, map[string]any{"restartRequired": true, "changed": []string{"API_KEY"}})
	s := newSession(t, f, sessionOpts{})
	if code := s.run("services", "env", "get", "web"); code != 0 {
		t.Fatal(s.errb)
	}
	mustContain(t, "get", s.out.String(), "APP_MODE", "prod", "(secret)", "managed by the system")
	s = newSession(t, f, sessionOpts{stdin: secret + "\n"})
	if code := s.run("services", "env", "set", "web", "API_KEY=-", "--secret"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	mustContain(t, "stderr", s.errb.String(), "services restart web")
	b := lastBody(t, f, "PATCH /api/v1/services/s1/env", false)
	set := b["set"].([]any)[0].(map[string]any)
	if set["key"] != "API_KEY" || set["value"] != secret || set["secret"] != true {
		t.Fatalf("body %v", b)
	}
	s = newSession(t, f, sessionOpts{})
	if code := s.run("services", "env", "unset", "web", "OLD"); code != 0 {
		t.Fatal(s.errb)
	}
	if b := lastBody(t, f, "PATCH /api/v1/services/s1/env", false); b["unset"] == nil {
		t.Fatalf("body %v", b)
	}
	s = newSession(t, f, sessionOpts{})
	if code := s.run("services", "env", "set", "web", "lowercase=1"); code != ExitUsage {
		t.Fatalf("exit %d", code)
	}
}

func TestServicesCreateShowsSecretsOnce(t *testing.T) {
	f := newFakeAPI(t)
	f.fixtures()
	f.json("POST /api/v1/environments/e1/services", 202, map[string]any{"id": "j1", "type": "service.create", "status": "queued"})
	f.json("GET /api/v1/jobs/j1", 200, map[string]any{"id": "j1", "type": "service.create", "status": "succeeded",
		"resource": map[string]any{"type": "service", "id": "s9"}, "result": map[string]any{"secrets": map[string]any{"DB_PASSWORD": "pw-123"}}})
	s := newSession(t, f, sessionOpts{})
	if code := s.run("services", "create", "db", "-e", "shop/production", "--kind", "database", "--engine", "postgres", "--version", "16"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	mustContain(t, "out", s.out.String(), "service s9", "DB_PASSWORD=pw-123", "shown only now")
	b := lastBody(t, f, "POST /api/v1/environments/e1/services", false)
	if b["kind"] != "database" || b["database"].(map[string]any)["engine"] != "postgres" {
		t.Fatalf("body %v", b)
	}
	s = newSession(t, f, sessionOpts{})
	if code := s.run("services", "create", "app", "-e", "shop/production", "--kind", "app", "--port", "8080"); code != ExitUsage {
		t.Fatalf("missing source: exit %d", code)
	}
}

func TestDomainsAddVerifyRemove(t *testing.T) {
	f := newFakeAPI(t)
	f.fixtures()
	f.json("POST /api/v1/environments/e1/domains", 201, map[string]any{"id": "dm1", "hostname": "shop.example.org",
		"verification": map[string]any{"status": "pending", "txtName": "_opennexus-challenge.shop.example.org", "txtValue": "tok"},
		"dnsTarget":    map[string]any{"type": "CNAME", "value": "edge.example.net"}})
	f.json("GET /api/v1/domains", 200, page(map[string]any{"id": "dm1", "hostname": "shop.example.org", "verification": map[string]any{"status": "pending"}, "certificate": "pending", "dnsTarget": map[string]any{"type": "CNAME", "value": "edge.example.net"}}))
	f.jobOK("POST /api/v1/domains/dm1/verify")
	s := newSession(t, f, sessionOpts{})
	if code := s.run("domains", "add", "shop.example.org", "-e", "shop/production", "--service", "web"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	mustContain(t, "out", s.out.String(), "_opennexus-challenge.shop.example.org", "tok", "edge.example.net")
	if b := lastBody(t, f, "POST /api/v1/environments/e1/domains", false); b["serviceId"] != "s1" {
		t.Fatalf("body %v", b)
	}
	s = newSession(t, f, sessionOpts{})
	if code := s.run("domains", "verify", "shop.example.org"); code != 0 {
		t.Fatalf("verify exit %d: %s", code, s.errb)
	}
	s = newSession(t, f, sessionOpts{})
	if code := s.run("domains", "list"); code != 0 {
		t.Fatal(s.errb)
	}
	mustContain(t, "list", s.out.String(), "shop.example.org", "pending")
}

func TestBackupsListCreateRestore(t *testing.T) {
	f := newFakeAPI(t)
	f.fixtures()
	size := 2048
	f.json("GET /api/v1/backups", 200, page(map[string]any{"id": "b1", "label": "nightly", "kind": "scheduled", "status": "ready", "sizeBytes": size, "createdAt": "2026-01-02T03:04:05Z"}))
	f.jobOK("POST /api/v1/environments/e1/backups")
	bodies := planHandler(f, "POST /api/v1/backups/b1/restore", map[string]any{
		"action": "backup.restore", "destructive": true,
		"steps":  []any{map[string]any{"key": "plan.backup_before"}, map[string]any{"key": "plan.restore_backup", "params": map[string]any{"at": "2026-01-02T03:04:05Z"}}},
		"impact": map[string]any{"since": "2026-01-02T03:04:05Z", "changedFiles": 1, "preRestoreBackup": true},
	})
	s := newSession(t, f, sessionOpts{})
	if code := s.run("backups", "list", "-e", "shop/production"); code != 0 {
		t.Fatal(s.errb)
	}
	mustContain(t, "list", s.out.String(), "nightly", "2.0 KiB")
	s = newSession(t, f, sessionOpts{})
	if code := s.run("backups", "create", "-e", "shop/production", "--label", "vor Relaunch"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	if b := lastBody(t, f, "POST /api/v1/environments/e1/backups", false); b["label"] != "vor Relaunch" {
		t.Fatalf("body %v", b)
	}
	s = newSession(t, f, sessionOpts{})
	if code := s.run("backups", "restore", "nightly", "--yes"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	mustContain(t, "plan", s.errb.String(), "1 changed files", "automatically")
	if last := (*bodies)[len(*bodies)-1]; last["confirm"] != true || last["mode"] != "in_place" {
		t.Fatalf("body %v", last)
	}
	s = newSession(t, f, sessionOpts{})
	if code := s.run("backups", "restore", "nightly", "--mode", "new_environment", "--yes"); code != ExitUsage {
		t.Fatalf("exit %d", code)
	}
}

func TestJobsListShowWait(t *testing.T) {
	f := newFakeAPI(t)
	f.json("GET /api/v1/jobs", 200, page(map[string]any{"id": "j1", "type": "service.deploy", "status": "running", "createdAt": "2026-01-02T03:04:05Z"}))
	n := 0
	f.handle("GET /api/v1/jobs/j1", func(w httpWriter, _ map[string]any) {
		n++
		st := "running"
		if n > 1 {
			st = "succeeded"
		}
		writeJSON(w, 200, map[string]any{"id": "j1", "type": "service.deploy", "status": st})
	})
	s := newSession(t, f, sessionOpts{})
	if code := s.run("jobs", "list", "--status", "running", "--type", "service.*"); code != 0 {
		t.Fatal(s.errb)
	}
	mustContain(t, "list", s.out.String(), "j1", "service.deploy")
	if f.count("GET /api/v1/jobs?page=1&perPage=100&status=running&type=service.%2A") == 0 {
		t.Fatalf("calls %v", f.callList())
	}
	s = newSession(t, f, sessionOpts{})
	if code := s.run("jobs", "wait", "j1"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	mustContain(t, "out", s.out.String(), "completed successfully")
}

func TestNotificationsRendering(t *testing.T) {
	f := newFakeAPI(t)
	f.json("GET /api/v1/notifications", 200, page(map[string]any{"id": "n1", "key": "update.available", "params": map[string]any{"version": "1.4.0", "channel": "stable"}, "severity": "info", "createdAt": "2026-01-02T03:04:05Z"}))
	f.json("POST /api/v1/notifications/n1/read", 200, map[string]any{})
	s := newSession(t, f, sessionOpts{})
	if code := s.run("notifications", "--unread"); code != 0 {
		t.Fatal(s.errb)
	}
	mustContain(t, "out", s.out.String(), "1.4.0", "stable", "Info")
	s = newSession(t, f, sessionOpts{})
	if code := s.run("notifications", "read", "n1"); code != 0 {
		t.Fatal(s.errb)
	}
}

func TestSystemNodesCellsAudit(t *testing.T) {
	f := newFakeAPI(t)
	f.json("GET /api/v1/system/nodes", 200, page(map[string]any{"id": "n1", "name": "node-1", "status": "online", "roles": []string{"web", "db"}, "version": "1.3.0", "healthy": true, "cells": 4}))
	f.json("GET /api/v1/system/cells", 200, page(map[string]any{"name": "c-01", "desired": "present", "actual": "stopped", "drift": true, "isolation": "standard"}))
	f.json("GET /api/v1/system/audit", 200, page(map[string]any{"timestamp": "2026-01-02T03:04:05Z", "severity": "info", "action": "project.deleted", "result": "success", "actor": map[string]any{"type": "user", "id": "u1"}, "resource": map[string]any{"type": "project", "id": "p1"}}))
	s := newSession(t, f, sessionOpts{})
	if code := s.run("system", "nodes"); code != 0 {
		t.Fatal(s.errb)
	}
	mustContain(t, "nodes", s.out.String(), "node-1", "web,db")
	s = newSession(t, f, sessionOpts{})
	if code := s.run("system", "cells", "--drift"); code != 0 {
		t.Fatal(s.errb)
	}
	mustContain(t, "cells", s.out.String(), "c-01", "yes")
	s = newSession(t, f, sessionOpts{})
	if code := s.run("audit", "--action", "project.*", "--severity", "info"); code != 0 {
		t.Fatal(s.errb)
	}
	mustContain(t, "audit", s.out.String(), "project.deleted", "user:u1", "project p1")
	if f.count("GET /api/v1/system/audit?action=project.%2A") == 0 {
		t.Fatalf("calls %v", f.callList())
	}
}

func TestSystemUpdates(t *testing.T) {
	f := newFakeAPI(t)
	f.json("GET /api/v1/system/updates", 200, map[string]any{"current": "1.3.0", "channel": "stable", "available": map[string]any{"version": "1.4.0", "security": true}})
	f.json("POST /api/v1/system/updates/check", 200, map[string]any{"current": "1.3.0", "channel": "stable"})
	f.json("POST /api/v1/system/updates/postpone", 200, map[string]any{"current": "1.3.0", "channel": "stable", "postponedUntil": "2026-12-01T00:00:00Z"})
	planHandler(f, "POST /api/v1/system/updates/apply", map[string]any{"action": "system.update", "steps": []any{map[string]any{"key": "plan.apply_update", "params": map[string]any{"version": "1.4.0"}}}})
	f.json("GET /api/v1/jobs/j1", 200, map[string]any{"id": "j1", "status": "succeeded"})
	s := newSession(t, f, sessionOpts{})
	if code := s.run("system", "updates"); code != 0 {
		t.Fatal(s.errb)
	}
	mustContain(t, "status", s.out.String(), "1.4.0", "security update")
	s = newSession(t, f, sessionOpts{})
	if code := s.run("system", "updates", "apply", "--yes"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	if b := lastBody(t, f, "POST /api/v1/system/updates/apply", true); b["version"] != "1.4.0" {
		t.Fatalf("body %v", b)
	}
	s = newSession(t, f, sessionOpts{})
	if code := s.run("system", "updates", "postpone", "--until", "7d", "--reason", "freeze"); code != 0 {
		t.Fatalf("exit %d: %s", code, s.errb)
	}
	if b := lastBody(t, f, "POST /api/v1/system/updates/postpone", false); b["until"] == nil || b["reason"] != "freeze" {
		t.Fatalf("body %v", b)
	}
	s = newSession(t, f, sessionOpts{})
	if code := s.run("system", "updates", "postpone", "--until", "never"); code != ExitUsage {
		t.Fatalf("exit %d", code)
	}
}

func TestDocsPrintsURLs(t *testing.T) {
	s := newSession(t, nil, sessionOpts{env: map[string]string{"NEXUS_SERVER": "https://panel.example.org/api/v1/"}})
	if code := s.run("docs"); code != 0 {
		t.Fatal(s.errb)
	}
	if s.out.String() != "https://panel.example.org/docs\nhttps://panel.example.org/llms.txt\n" {
		t.Fatalf("out %q", s.out)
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
	}
	for _, c := range cases {
		if got := detectLang(c.flag, env(c.env)); got != c.want {
			t.Errorf("detectLang(%q,%v)=%q want %q", c.flag, c.env, got, c.want)
		}
	}
}

func TestCatalogsComplete(t *testing.T) {
	cat := loadCatalog()
	for _, l := range []string{"de", "fr", "es"} {
		for k := range cat["en"] {
			if _, ok := cat[l][k]; !ok {
				t.Errorf("%s: key %q missing", l, k)
			}
		}
		for k := range cat[l] {
			if _, ok := cat["en"][k]; !ok {
				t.Errorf("%s: key %q not in en", l, k)
			}
		}
	}
}

func TestGermanPlanAndPrompt(t *testing.T) {
	f := newFakeAPI(t)
	f.fixtures()
	planHandler(f, "DELETE /api/v1/services/s1", map[string]any{"action": "service.delete", "destructive": true, "steps": []any{
		map[string]any{"key": "plan.backup_before"}, map[string]any{"key": "plan.delete_service", "params": map[string]any{"name": "web"}}}})
	s := newSession(t, f, sessionOpts{stdin: "n\n", tty: true, env: map[string]string{"NEXUS_LANG": "de"}})
	if code := s.run("services", "delete", "web"); code != ExitAborted {
		t.Fatalf("exit %d", code)
	}
	mustContain(t, "stderr", s.errb.String(), "Folgendes wird passieren:", "Der Service web wird gelöscht.", "Fortfahren? [j/N]", "Abgebrochen.")
}

func TestUsageAndErrors(t *testing.T) {
	s := newSession(t, nil, sessionOpts{})
	if code := s.run("nope"); code != ExitUsage {
		t.Fatalf("exit %d", code)
	}
	s = newSession(t, nil, sessionOpts{})
	if code := s.run("projects", "list"); code != ExitUsage {
		t.Fatalf("no server exit %d", code)
	}
	mustContain(t, "stderr", s.errb.String(), "No server configured")
	f := newFakeAPI(t)
	f.json("GET /api/v1/me", 401, map[string]any{"status": 401, "title": "Please sign in.", "code": "auth.unauthorized"})
	s = newSession(t, f, sessionOpts{})
	if code := s.run("whoami", "-v"); code != ExitError {
		t.Fatalf("exit %d", code)
	}
	mustContain(t, "stderr", s.errb.String(), "Please sign in.", "auth.unauthorized", "nexus login")
}
