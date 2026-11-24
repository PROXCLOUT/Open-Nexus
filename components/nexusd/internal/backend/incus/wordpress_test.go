package incus

import (
	"context"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// A scripted WP-CLI: what the mock answers for one argument vector (after `wp --path=...`). Not a real WordPress.
func wpMock(m *mockIncus, extra func(sub string) (int, string, bool)) {
	m.exec = func(argv []string) (int, string) {
		switch argv[0] {
		case "/usr/bin/realpath":
			return 0, argv[len(argv)-1] + "\n"
		case "/usr/bin/test":
			if strings.Contains(argv[len(argv)-1], "/mu-plugins/") {
				return 1, "" // the hardening files are not there yet
			}
			return 0, ""
		case "/usr/bin/mkdir":
			return 0, ""
		case "/usr/bin/find":
			if argv[len(argv)-1] == "-print" {
				return 0, "/srv/project/www/wp-includes/version.php\n"
			}
			return 0, "" // nothing world-writable
		case "/usr/bin/stat":
			return 0, "640\n"
		case "/usr/local/bin/wp":
			sub := strings.Join(argv[2:], " ")
			sub = strings.TrimPrefix(sub, "--skip-plugins --skip-themes ")
			sub = strings.TrimPrefix(sub, "--no-color ")
			if extra != nil {
				if code, out, ok := extra(sub); ok {
					return code, out
				}
			}
			switch {
			case sub == "core version":
				return 0, "6.4.2\n"
			case strings.HasPrefix(sub, "core check-update"):
				return 0, `[{"version":"6.7.1","update_type":"major"}]`
			case sub == "core is-installed --network":
				return 1, ""
			case strings.HasPrefix(sub, "plugin list"):
				return 0, `[{"name":"akismet","status":"active","version":"5.3","update":"available","update_version":"5.3.5"},{"name":"hello","status":"inactive","version":"1.7","update":"none","update_version":""}]`
			case strings.HasPrefix(sub, "theme list"):
				return 0, `[{"name":"twentytwentyfour","status":"active","version":"1.0","update":"none","update_version":""}]`
			case sub == "option get siteurl":
				return 0, "https://example.test\n"
			case sub == "option get WPLANG":
				return 0, "de_DE\n"
			case sub == "maintenance-mode status":
				return 0, "Maintenance mode is not active.\n"
			case sub == "core verify-checksums":
				return 0, "Success: WordPress installation verifies against checksums.\n"
			case sub == "config get DISALLOW_FILE_EDIT":
				return 1, ""
			case sub == "config get WP_DEBUG":
				return 0, "false\n"
			case sub == "config get table_prefix":
				return 0, "wp_\n"
			case strings.HasPrefix(sub, "user list"):
				return 0, `["admin"]`
			}
		}
		return 0, ""
	}
}

func wpArgs() ops.WpBase {
	return ops.WpBase{Cell: cellA, Service: svcA, Path: "/srv/project/www"}
}

func wpCalls(m *mockIncus) [][]string {
	var out [][]string
	for _, e := range m.execs {
		if e[1] == "/usr/local/bin/wp" {
			out = append(out, e[1:])
		}
	}
	return out
}

func TestWpInventoryShape(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	m.instances[cellA]["config"].(map[string]string)[svcKey(svcA)] = `{"kind":"website","port":80,"units":["caddy.service"]}`
	wpMock(m, nil)
	res, err := b.WpInventory(context.Background(), ops.WpInventoryArgs{Cell: cellA, Service: svcA})
	if err != nil || len(res.Installs) != 1 {
		t.Fatalf("%+v %v", res, err)
	}
	in := res.Installs[0]
	if in.Path != "/srv/project/www" || in.Version != "6.4.2" || in.Core.UpdateVersion == nil || *in.Core.UpdateVersion != "6.7.1" || in.Core.UpdateType != "major" ||
		len(in.Plugins) != 2 || in.Plugins[0].UpdateVersion == nil || !in.Plugins[0].Active || in.Plugins[1].Active || in.Checksums != "ok" || in.Locale != "de_DE" {
		t.Fatalf("%+v", in)
	}
	status := map[string]string{}
	for _, h := range in.Hardening {
		status[h.ID] = h.Status
	}
	if status["disallow_file_edit"] != "fail" || status["debug_off"] != "ok" || status["xmlrpc_disabled"] != "ok" && status["xmlrpc_disabled"] != "fail" || status["default_admin"] != "fail" {
		t.Errorf("hardening: %v", status)
	}
	calls := wpCalls(m)
	if len(calls) < 8 {
		t.Fatalf("calls: %v", calls)
	}
	for i, c := range calls {
		if c[0] != "/usr/local/bin/wp" || c[1] != "--path=/srv/project/www" || !ops.WpCheck(c[2:]) {
			t.Errorf("call %d is not on the allowlist: %q", i, c)
		}
	}
	for i, o := range m.execOpts {
		if m.execs[i][1] == "/usr/local/bin/wp" && (int(o["user"].(float64)) != projectUID || projectUID == 0 || o["cwd"] != "/srv/project/www") {
			t.Errorf("WP-CLI must run as the project user in the installation directory: %v", o)
		}
	}
}

func TestWpUpdateReadsTheResultBack(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	updated := false
	wpMock(m, func(sub string) (int, string, bool) {
		switch {
		case strings.HasPrefix(sub, "plugin update"):
			updated = true
			return 0, "Success: Updated 1 of 1 plugins.\n", true
		case strings.HasPrefix(sub, "plugin list") && updated:
			return 0, `[{"name":"akismet","status":"active","version":"5.3.5","update":"none","update_version":""},{"name":"hello","status":"inactive","version":"1.7","update":"none","update_version":""}]`, true
		}
		return 0, "", false
	})
	a := ops.WpUpdateArgs{WpBase: wpArgs(), Mode: ops.WpModePlugins, Plugins: []string{"*"}}
	r, err := b.WpUpdate(context.Background(), a)
	if err != nil || len(r.Updated) != 1 || r.Updated[0].Slug != "akismet" || r.Updated[0].From != "5.3" || r.Updated[0].To != "5.3.5" || len(r.Failed) != 0 {
		t.Fatalf("%+v %v", r, err)
	}
	var upd []string
	for _, c := range wpCalls(m) {
		if strings.Contains(strings.Join(c, " "), "plugin update") {
			upd = c
		}
	}
	if strings.Join(upd, " ") != "/usr/local/bin/wp --path=/srv/project/www --no-color plugin update akismet" {
		t.Errorf("only the plugin that has an update is named: %q", upd)
	}
	// a plugin that does not move is reported as failed
	updated = false
	m.execs, m.execOpts = nil, nil
	wpMock(m, func(sub string) (int, string, bool) {
		if strings.HasPrefix(sub, "plugin update") {
			return 1, "Error: download failed", true
		}
		return 0, "", false
	})
	r, err = b.WpUpdate(context.Background(), a)
	if err != nil || len(r.Updated) != 0 || len(r.Failed) != 1 || r.Failed[0].Code != "update_failed" {
		t.Fatalf("%+v %v", r, err)
	}
	// dry run starts no update
	m.execs, m.execOpts = nil, nil
	a.DryRun = true
	r, _ = b.WpUpdate(context.Background(), a)
	if len(r.Updated) != 1 {
		t.Fatalf("%+v", r)
	}
	for _, c := range wpCalls(m) {
		if strings.Contains(strings.Join(c, " "), " update ") {
			t.Errorf("dry run must not update: %q", c)
		}
	}
}

func TestWpRefusesPathsOutsideTheProject(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	wpMock(m, nil)
	for _, p := range []string{"/etc", "/srv/projectx", "/home/project/x"} {
		a := wpArgs()
		a.Path = p
		if _, err := b.WpMaintenance(context.Background(), ops.WpMaintenanceArgs{WpBase: a, Enabled: true}); err == nil || err.(*ops.Error).Code != ops.CodeWpInstallNotFound {
			t.Errorf("%s: %v", p, err)
		}
	}
	if len(wpCalls(m)) != 0 {
		t.Errorf("WP-CLI must not start for a foreign path: %v", wpCalls(m))
	}
}

func TestWpHardeningApplyUsesFixedFilesAndConfig(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	wpMock(m, nil)
	r, err := b.WpHardening(context.Background(), ops.WpHardeningArgs{WpBase: wpArgs(), Mode: "apply", Checks: []string{"disallow_file_edit", "xmlrpc_disabled", "user_enumeration", "config_protected"}})
	if err != nil {
		t.Fatal(err)
	}
	got := map[string]ops.WpHardeningResult{}
	for _, x := range r.Results {
		got[x.ID] = x
	}
	if !got["disallow_file_edit"].Changed || !got["xmlrpc_disabled"].Changed || !got["user_enumeration"].Changed || got["config_protected"].Changed {
		t.Fatalf("%+v", r.Results)
	}
	if !m.saw("/usr/local/bin/wp --path=/srv/project/www --no-color config set DISALLOW_FILE_EDIT true --raw") {
		t.Errorf("config set: %v", m.execLog())
	}
	mu := string(m.files[cellA+"\x00/srv/project/www/wp-content/mu-plugins/nexus-xmlrpc-off.php"])
	if !strings.Contains(mu, "xmlrpc_enabled") || !strings.HasPrefix(mu, "<?php") {
		t.Errorf("mu-plugin: %q", mu)
	}
	if h := m.fileHdr[cellA+"\x00/srv/project/www/wp-content/mu-plugins/nexus-no-user-enum.php"]; h.Get("X-Incus-uid") != "1000" || h.Get("X-Incus-mode") != "0644" {
		t.Errorf("mu-plugin owner: %v", h)
	}
}

func TestWpResetPasswordKeepsThePasswordOutOfErrors(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	wpMock(m, func(sub string) (int, string, bool) {
		if strings.HasPrefix(sub, "user reset-password") {
			return 0, "Zx9-secret-Pw\n", true
		}
		return 0, "", false
	})
	r, err := b.WpResetPassword(context.Background(), ops.WpResetPasswordArgs{WpBase: wpArgs()})
	if err != nil || r.UserLogin != "admin" || r.Password != "Zx9-secret-Pw" {
		t.Fatalf("%+v %v", r, err)
	}
	if !m.saw("user session destroy admin --all") {
		t.Errorf("sessions must end: %v", m.execLog())
	}
	wpMock(m, func(sub string) (int, string, bool) {
		if strings.HasPrefix(sub, "user reset-password") {
			return 1, "Zx9-secret-Pw\n", true
		}
		return 0, "", false
	})
	_, err = b.WpResetPassword(context.Background(), ops.WpResetPasswordArgs{WpBase: wpArgs()})
	if err == nil || strings.Contains(err.Error(), "Zx9") || err.(*ops.Error).Code != ops.CodeWpCliFailed {
		t.Errorf("an error must not carry the output: %v", err)
	}
}

func TestWpSearchReplaceParsesTheTable(t *testing.T) {
	m, b := newMock(t)
	createCell(t, b, cellA)
	wpMock(m, func(sub string) (int, string, bool) {
		if strings.HasPrefix(sub, "search-replace") {
			return 0, "+------------+--------------+--------------+------+\n| Table      | Column       | Replacements | Type |\n+------------+--------------+--------------+------+\n| wp_options | option_value | 3            | PHP  |\n| wp_posts   | post_content | 9            | SQL  |\n+------------+--------------+--------------+------+\nSuccess: Made 12 replacements.\n", true
		}
		return 0, "", false
	})
	r, err := b.WpSearchReplace(context.Background(), ops.WpSearchReplaceArgs{WpBase: wpArgs(), Search: "http://a.example.com", Replace: "https://b.example.com", Tables: "prefix"})
	if err != nil || r.Replacements != 12 || len(r.PerTable) != 2 || r.PerTable[0].Table != "wp_options" || r.PerTable[0].Count != 3 {
		t.Fatalf("%+v %v", r, err)
	}
	if !m.saw("search-replace http://a.example.com https://b.example.com --skip-columns=guid --precise --report-changed-only --all-tables-with-prefix") {
		t.Errorf("%v", m.execLog())
	}
}
