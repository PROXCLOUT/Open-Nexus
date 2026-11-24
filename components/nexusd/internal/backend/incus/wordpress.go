package incus

import (
	"context"
	"encoding/json"
	"fmt"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// WordPress toolkit on Incus (wp.*, ADR-0016). NOT TESTED ON A REAL HOST: only the Incus mock in wordpress_test.go
// exercised it.
//
// This file is the third reviewed place that starts a program INSIDE a cell with a fixed argument vector (next to the
// terminal and store.script.run) and the ONLY one that names the WP-CLI binary. The vector is always
//
//	[<the WP-CLI binary>, "--path=<validated installation path>", <allowlisted subcommand from ops.WpCheck>...]
//
// run as the project user (never root) in the installation directory; no shell, no string concatenation of commands.
// The caller never sends a subcommand: nexusd builds it from typed fields. TestWordpressIsNarrow in internal/nosh
// pins this file.

const wpBinary = "/usr/local/bin/wp"

// wpOut is what one WP-CLI call produced (output cut to ops.MaxWpOutput, secrets scrubbed).
type wpOut struct {
	Code   int
	Stdout string
	Stderr string
}

// wpExec runs one allowlisted WP-CLI call. Anything the allowlist refuses never starts.
func (b *Backend) wpExec(ctx context.Context, cell, path string, args []string) (wpOut, error) {
	if !ops.WpCheck(args) || ops.ValidWpPath(path) != nil {
		return wpOut{}, ops.Errorf(ops.CodeWpArgumentInvalid, "call is not on the allowlist")
	}
	argv := append([]string{wpBinary, "--path=" + path}, args...)
	r, err := b.exec(ctx, cell, argv, execOpts{User: projectUID, Group: projectUID, Cwd: path})
	if err != nil {
		return wpOut{}, err
	}
	return wpOut{Code: r.Code, Stdout: wpCut(r.Stdout), Stderr: wpCut(r.Stderr)}, nil
}

func wpCut(b []byte) string {
	if len(b) > ops.MaxWpOutput {
		b = b[:ops.MaxWpOutput]
	}
	return strings.ToValidUTF8(ops.Scrub(string(b)), "")
}

// wpRun is wpExec that turns a non-zero exit into wp.cli_failed (the message carries no output: it may hold secrets).
func (b *Backend) wpRun(ctx context.Context, cell, path string, args []string) (string, error) {
	r, err := b.wpExec(ctx, cell, path, args)
	if err != nil {
		return "", err
	}
	if r.Code != 0 {
		e := ops.Errorf(ops.CodeWpCliFailed, "wp %s exited with %d", args[firstWord(args)], r.Code)
		e.Params = map[string]any{"code": strconv.Itoa(r.Code)}
		return "", e
	}
	return strings.TrimSpace(r.Stdout), nil
}

func firstWord(args []string) int {
	for i, a := range args {
		if !ops.WpGlobal[a] {
			return i
		}
	}
	return 0
}

// wpInstall verifies that the path holds a WordPress below the project root and returns its real path.
func (b *Backend) wpInstallPath(ctx context.Context, cell, path string) (string, error) {
	if _, err := b.runningCell(ctx, cell); err != nil {
		return "", err
	}
	real, err := b.realpath(ctx, cell, path)
	if err != nil || (real != projectRoot && !strings.HasPrefix(real, projectRoot+"/")) {
		return "", ops.Errorf(ops.CodeWpInstallNotFound, "no WordPress at that path")
	}
	if ops.ValidWpPath(real) != nil {
		return "", ops.Errorf(ops.CodeWpInstallNotFound, "no WordPress at that path")
	}
	r, err := b.exec(ctx, cell, []string{"/usr/bin/test", "-f", real + "/wp-includes/version.php"}, execOpts{User: projectUID, Group: projectUID})
	if err != nil {
		return "", err
	}
	if r.Code != 0 {
		return "", ops.Errorf(ops.CodeWpInstallNotFound, "no WordPress at that path")
	}
	return real, nil
}

// WpInventory finds the installations (version.php below the service root) and reads them with read-only WP-CLI calls.
func (b *Backend) WpInventory(ctx context.Context, a ops.WpInventoryArgs) (ops.WpInventoryResult, error) {
	if _, err := b.runningCell(ctx, a.Cell); err != nil {
		return ops.WpInventoryResult{}, err
	}
	paths := a.Paths
	if len(paths) == 0 {
		svc := a.Service
		root, err := b.filesRoot(ctx, ops.FilesBase{Cell: a.Cell, Service: &svc})
		if err != nil {
			return ops.WpInventoryResult{}, err
		}
		r, err := b.exec(ctx, a.Cell, []string{"/usr/bin/find", root, "-maxdepth", "4", "-type", "f", "-path", "*/wp-includes/version.php", "-print"}, execOpts{User: projectUID, Group: projectUID})
		if err != nil {
			return ops.WpInventoryResult{}, err
		}
		for _, line := range strings.Split(string(r.Stdout), "\n") {
			if p, ok := strings.CutSuffix(strings.TrimSpace(line), "/wp-includes/version.php"); ok && p != "" {
				paths = append(paths, p)
			}
		}
		sort.Strings(paths)
	}
	res := ops.WpInventoryResult{Installs: []ops.WpInstall{}, ScannedAt: time.Now().UTC().Format(time.RFC3339)}
	for _, p := range paths {
		if len(res.Installs) >= ops.MaxWpInstalls {
			break
		}
		real, err := b.wpInstallPath(ctx, a.Cell, p)
		if err != nil {
			continue
		}
		in, err := b.wpReadInstall(ctx, a.Cell, real)
		if err != nil {
			continue // a broken site must not hide the others
		}
		res.Installs = append(res.Installs, in)
	}
	return res, nil
}

type wpListRow struct {
	Name          string `json:"name"`
	Status        string `json:"status"`
	Version       string `json:"version"`
	Update        string `json:"update"`
	UpdateVersion string `json:"update_version"`
}

func (b *Backend) wpList(ctx context.Context, cell, path, kind string) ([]ops.WpComponent, error) {
	out, err := b.wpRun(ctx, cell, path, ops.WpRead(kind, "list", "--fields=name,status,version,update,update_version", "--format=json"))
	if err != nil {
		return nil, err
	}
	var rows []wpListRow
	if err := json.Unmarshal([]byte(out), &rows); err != nil {
		return nil, ops.Errorf(ops.CodeWpCliFailed, "unreadable %s list", kind)
	}
	res := make([]ops.WpComponent, 0, len(rows))
	for _, r := range rows {
		c := ops.WpComponent{Slug: r.Name, Version: r.Version, Active: strings.HasPrefix(r.Status, "active") || r.Status == "must-use"}
		if r.Update == "available" && r.UpdateVersion != "" {
			v := r.UpdateVersion
			c.UpdateVersion = &v
		}
		res = append(res, c)
	}
	return res, nil
}

func (b *Backend) wpOption(ctx context.Context, cell, path, name string) string {
	out, err := b.wpRun(ctx, cell, path, ops.WpRead("option", "get", name))
	if err != nil {
		return ""
	}
	return out
}

func (b *Backend) wpReadInstall(ctx context.Context, cell, path string) (ops.WpInstall, error) {
	version, err := b.wpRun(ctx, cell, path, ops.WpRead("core", "version"))
	if err != nil {
		return ops.WpInstall{}, err
	}
	in := ops.WpInstall{Path: path, Version: version, SiteURL: b.wpOption(ctx, cell, path, "siteurl"), Locale: b.wpOption(ctx, cell, path, "WPLANG"), Checksums: "unknown"}
	if in.Locale == "" {
		in.Locale = "en_US"
	}
	if r, err := b.wpExec(ctx, cell, path, ops.WpRead("core", "is-installed", "--network")); err == nil {
		in.Multisite = r.Code == 0
	}
	if out, err := b.wpRun(ctx, cell, path, ops.WpRead("core", "check-update", "--format=json")); err == nil && strings.HasPrefix(out, "[") {
		var rows []struct {
			Version    string `json:"version"`
			UpdateType string `json:"update_type"`
		}
		if json.Unmarshal([]byte(out), &rows) == nil && len(rows) > 0 {
			v := rows[0].Version
			in.Core = ops.WpCoreUpdate{UpdateVersion: &v, UpdateType: rows[0].UpdateType}
		}
	}
	if in.Plugins, err = b.wpList(ctx, cell, path, "plugin"); err != nil {
		return in, err
	}
	if in.Themes, err = b.wpList(ctx, cell, path, "theme"); err != nil {
		return in, err
	}
	if r, err := b.wpExec(ctx, cell, path, ops.WpRead("maintenance-mode", "status")); err == nil {
		in.Maintenance = strings.Contains(r.Stdout, "is active") && !strings.Contains(r.Stdout, "not active")
	}
	if r, err := b.wpExec(ctx, cell, path, ops.WpRead("core", "verify-checksums")); err == nil {
		in.Checksums = map[bool]string{true: "ok", false: "fail"}[r.Code == 0]
	}
	checks, err := b.wpHardeningRun(ctx, cell, path, ops.WpHardeningChecks, false)
	if err != nil {
		return in, err
	}
	for _, c := range checks {
		in.Hardening = append(in.Hardening, ops.WpHardeningStatus{ID: c.ID, Status: c.Status})
	}
	return in, nil
}

// WpUpdate updates core, plugins or themes, or switches one plugin. A dry run only reports what would change.
func (b *Backend) WpUpdate(ctx context.Context, a ops.WpUpdateArgs) (ops.WpUpdateResult, error) {
	path, err := b.wpInstallPath(ctx, a.Cell, a.Path)
	if err != nil {
		return ops.WpUpdateResult{}, err
	}
	res := ops.WpUpdateResult{Updated: []ops.WpUpdated{}, Failed: []ops.WpFailed{}}
	switch a.Mode {
	case ops.WpModePluginState:
		verb := map[bool]string{true: "activate", false: "deactivate"}[a.State.Active]
		if a.DryRun {
			return res, nil
		}
		_, err := b.wpRun(ctx, a.Cell, path, ops.WpWrite("plugin", verb, a.State.Slug))
		return res, err
	case ops.WpModeCore:
		in, err := b.wpReadCore(ctx, a.Cell, path)
		if err != nil {
			return res, err
		}
		target := in.target
		if a.Core != nil && a.Core.Version != "" {
			target = a.Core.Version
		}
		if target == "" || target == in.version {
			return res, nil
		}
		if a.DryRun {
			res.Updated = append(res.Updated, ops.WpUpdated{Type: "core", Slug: "core", From: in.version, To: target})
			return res, nil
		}
		args := []string{"core", "update"}
		if a.Core != nil && a.Core.Version != "" {
			args = append(args, "--version="+a.Core.Version)
		}
		if _, err := b.wpRun(ctx, a.Cell, path, ops.WpWrite(args...)); err != nil {
			res.Failed = append(res.Failed, ops.WpFailed{Slug: "core", Code: "update_failed"})
			return res, nil
		}
		if _, err := b.wpRun(ctx, a.Cell, path, ops.WpWrite("core", "update-db")); err == nil {
			res.DbUpdated = true
		}
		now, err := b.wpRun(ctx, a.Cell, path, ops.WpRead("core", "version"))
		if err != nil {
			return res, err
		}
		if now != in.version {
			res.Updated = append(res.Updated, ops.WpUpdated{Type: "core", Slug: "core", From: in.version, To: now})
		} else {
			res.Failed = append(res.Failed, ops.WpFailed{Slug: "core", Code: "update_failed"})
		}
		return res, nil
	}
	kind, slugs := "plugin", a.Plugins
	if a.Mode == ops.WpModeThemes {
		kind, slugs = "theme", a.Themes
	}
	before, err := b.wpList(ctx, a.Cell, path, kind)
	if err != nil {
		return res, err
	}
	all := len(slugs) == 1 && slugs[0] == "*"
	want := map[string]bool{}
	for _, s := range slugs {
		want[s] = true
	}
	byBefore := map[string]ops.WpComponent{}
	for _, c := range before {
		byBefore[c.Slug] = c
	}
	var todo []string
	for _, c := range before {
		if (all || want[c.Slug]) && c.UpdateVersion != nil {
			todo = append(todo, c.Slug)
		}
	}
	for s := range want {
		if _, ok := byBefore[s]; !ok && !all {
			res.Failed = append(res.Failed, ops.WpFailed{Slug: s, Code: "not_installed"})
		}
	}
	sort.Strings(todo)
	if a.DryRun || len(todo) == 0 {
		for _, s := range todo {
			res.Updated = append(res.Updated, ops.WpUpdated{Type: kind, Slug: s, From: byBefore[s].Version, To: *byBefore[s].UpdateVersion})
		}
		return res, nil
	}
	_, _ = b.wpRun(ctx, a.Cell, path, ops.WpWrite(append([]string{kind, "update"}, todo...)...)) // the result is read back below, not parsed from the output
	after, err := b.wpList(ctx, a.Cell, path, kind)
	if err != nil {
		return res, err
	}
	byAfter := map[string]ops.WpComponent{}
	for _, c := range after {
		byAfter[c.Slug] = c
	}
	for _, s := range todo {
		if n, ok := byAfter[s]; ok && n.Version != byBefore[s].Version {
			res.Updated = append(res.Updated, ops.WpUpdated{Type: kind, Slug: s, From: byBefore[s].Version, To: n.Version})
		} else {
			res.Failed = append(res.Failed, ops.WpFailed{Slug: s, Code: "update_failed"})
		}
	}
	return res, nil
}

type wpCore struct{ version, target string }

func (b *Backend) wpReadCore(ctx context.Context, cell, path string) (wpCore, error) {
	v, err := b.wpRun(ctx, cell, path, ops.WpRead("core", "version"))
	if err != nil {
		return wpCore{}, err
	}
	c := wpCore{version: v}
	if out, err := b.wpRun(ctx, cell, path, ops.WpRead("core", "check-update", "--format=json")); err == nil && strings.HasPrefix(out, "[") {
		var rows []struct {
			Version string `json:"version"`
		}
		if json.Unmarshal([]byte(out), &rows) == nil && len(rows) > 0 {
			c.target = rows[0].Version
		}
	}
	return c, nil
}

// WpMaintenance switches the maintenance mode.
func (b *Backend) WpMaintenance(ctx context.Context, a ops.WpMaintenanceArgs) (ops.WpMaintenanceResult, error) {
	path, err := b.wpInstallPath(ctx, a.Cell, a.Path)
	if err != nil {
		return ops.WpMaintenanceResult{}, err
	}
	verb := map[bool]string{true: "activate", false: "deactivate"}[a.Enabled]
	if r, err := b.wpExec(ctx, a.Cell, path, ops.WpWrite("maintenance-mode", verb)); err != nil {
		return ops.WpMaintenanceResult{}, err
	} else if r.Code != 0 && !strings.Contains(r.Stdout+r.Stderr, "already") {
		e := ops.Errorf(ops.CodeWpCliFailed, "maintenance-mode exited with %d", r.Code)
		e.Params = map[string]any{"code": strconv.Itoa(r.Code)}
		return ops.WpMaintenanceResult{}, e
	}
	_, _ = b.wpRun(ctx, a.Cell, path, ops.WpWrite("cache", "flush")) // best effort: the cache must not hide the maintenance page
	return ops.WpMaintenanceResult{Enabled: a.Enabled}, nil
}

// WpResetPassword resets the password of an administrator. The password is in the result only: not in an argument,
// an event or a log line (the output is never echoed into errors).
func (b *Backend) WpResetPassword(ctx context.Context, a ops.WpResetPasswordArgs) (ops.WpResetPasswordResult, error) {
	path, err := b.wpInstallPath(ctx, a.Cell, a.Path)
	if err != nil {
		return ops.WpResetPasswordResult{}, err
	}
	login := a.UserLogin
	if login == "" {
		out, err := b.wpRun(ctx, a.Cell, path, ops.WpRead("user", "list", "--role=administrator", "--field=user_login", "--format=json"))
		if err != nil {
			return ops.WpResetPasswordResult{}, err
		}
		var names []string
		if json.Unmarshal([]byte(out), &names) != nil || len(names) == 0 {
			return ops.WpResetPasswordResult{}, ops.Errorf(ops.CodeWpCliFailed, "no administrator found")
		}
		login = names[0]
	}
	pw, err := b.wpRun(ctx, a.Cell, path, ops.WpWrite("user", "reset-password", login, "--skip-email", "--porcelain"))
	if err != nil {
		return ops.WpResetPasswordResult{}, err
	}
	if pw = strings.TrimSpace(pw); pw == "" || strings.ContainsAny(pw, " \n") {
		return ops.WpResetPasswordResult{}, ops.Errorf(ops.CodeWpCliFailed, "no password produced")
	}
	_, _ = b.wpRun(ctx, a.Cell, path, ops.WpWrite("user", "session", "destroy", login, "--all"))
	return ops.WpResetPasswordResult{UserLogin: login, Password: pw}, nil
}

// WpSearchReplace runs a serialisation-safe search-replace; a protected snapshot was taken before (registry Protect).
func (b *Backend) WpSearchReplace(ctx context.Context, a ops.WpSearchReplaceArgs) (ops.WpSearchReplaceResult, error) {
	path, err := b.wpInstallPath(ctx, a.Cell, a.Path)
	if err != nil {
		return ops.WpSearchReplaceResult{}, err
	}
	args := []string{"search-replace", a.Search, a.Replace, "--skip-columns=guid", "--precise", "--report-changed-only"}
	if a.DryRun {
		args = append(args, "--dry-run")
	}
	args = append(args, map[string]string{"prefix": "--all-tables-with-prefix", "all": "--all-tables"}[a.Tables])
	out, err := b.wpRun(ctx, a.Cell, path, ops.WpWrite(args...))
	if err != nil {
		return ops.WpSearchReplaceResult{}, err
	}
	res := ops.WpSearchReplaceResult{PerTable: []ops.WpTableCount{}}
	perTable := map[string]int{}
	for _, line := range strings.Split(out, "\n") {
		f := strings.Split(line, "|")
		if len(f) < 5 || strings.Contains(f[1], "Table") {
			continue
		}
		if n, err := strconv.Atoi(strings.TrimSpace(f[3])); err == nil {
			perTable[strings.TrimSpace(f[1])] += n
		}
	}
	names := make([]string, 0, len(perTable))
	for t := range perTable {
		names = append(names, t)
	}
	sort.Strings(names)
	for _, t := range names {
		res.PerTable = append(res.PerTable, ops.WpTableCount{Table: t, Count: perTable[t]})
		res.Replacements += perTable[t]
	}
	res.Matches = res.Replacements
	return res, nil
}

// The two files of the hardening are fixed text: nothing of them comes from a caller.
const (
	muXmlrpcFile  = "nexus-xmlrpc-off.php"
	muUserEnum    = "nexus-no-user-enum.php"
	muXmlrpcBody  = "<?php\n// Managed by OpenNexus OS (WordPress hardening): XML-RPC is off. Delete this file to undo.\nadd_filter( 'xmlrpc_enabled', '__return_false' );\n"
	muUserEnumBod = "<?php\n// Managed by OpenNexus OS (WordPress hardening): no user enumeration. Delete this file to undo.\n" +
		"add_filter( 'rest_endpoints', function ( $endpoints ) {\n\tunset( $endpoints['/wp/v2/users'], $endpoints['/wp/v2/users/(?P<id>[\\d]+)'] );\n\treturn $endpoints;\n} );\n" +
		"add_action( 'template_redirect', function () {\n\tif ( ! is_admin() && isset( $_GET['author'] ) ) {\n\t\twp_safe_redirect( home_url(), 301 );\n\t\texit;\n\t}\n} );\n"
)

// WpHardening checks or applies the hardening checks.
func (b *Backend) WpHardening(ctx context.Context, a ops.WpHardeningArgs) (ops.WpHardeningResults, error) {
	path, err := b.wpInstallPath(ctx, a.Cell, a.Path)
	if err != nil {
		return ops.WpHardeningResults{}, err
	}
	checks := a.Checks
	if len(checks) == 0 {
		checks = ops.WpHardeningChecks
	}
	rows, err := b.wpHardeningRun(ctx, a.Cell, path, checks, a.Mode == "apply")
	return ops.WpHardeningResults{Results: rows}, err
}

func (b *Backend) fileMode(ctx context.Context, cell, file string) (int, bool) {
	r, err := b.exec(ctx, cell, []string{"/usr/bin/stat", "-c", "%a", file}, execOpts{User: projectUID, Group: projectUID})
	if err != nil || r.Code != 0 {
		return 0, false
	}
	m, err := strconv.ParseInt(strings.TrimSpace(string(r.Stdout)), 8, 32)
	return int(m), err == nil
}

func (b *Backend) fileExists(ctx context.Context, cell, file string) bool {
	r, err := b.exec(ctx, cell, []string{"/usr/bin/test", "-f", file}, execOpts{User: projectUID, Group: projectUID})
	return err == nil && r.Code == 0
}

func (b *Backend) wpHardeningRun(ctx context.Context, cell, path string, ids []string, apply bool) ([]ops.WpHardeningResult, error) {
	out := []ops.WpHardeningResult{}
	cfg := path + "/wp-config.php"
	mu := path + "/wp-content/mu-plugins/"
	for _, id := range ids {
		r := ops.WpHardeningResult{ID: id, Status: "unknown"}
		changed := func(undo string) { r.Changed, r.Status, r.Undo = true, "ok", undo }
		ok := func(v bool) string { return map[bool]string{true: "ok", false: "fail"}[v] }
		switch id {
		case "file_permissions":
			f, err := b.exec(ctx, cell, []string{"/usr/bin/find", path, "-maxdepth", "3", "-not", "-type", "l", "-perm", "-o+w", "-print", "-quit"}, execOpts{User: projectUID, Group: projectUID})
			if err == nil && f.Code == 0 {
				r.Status = ok(strings.TrimSpace(string(f.Stdout)) == "")
				if r.Status == "fail" && apply {
					if _, err := b.run(ctx, cell, []string{"/usr/bin/chmod", "-R", "o-w", "--", path}, execOpts{User: projectUID, Group: projectUID}); err != nil {
						return out, err
					}
					changed("make the files writable for everybody again is not offered; restore the files from the snapshot")
				}
			}
		case "config_protected":
			if m, found := b.fileMode(ctx, cell, cfg); found {
				r.Status = ok(m&0o007 == 0)
				if r.Status == "fail" && apply {
					if _, err := b.run(ctx, cell, []string{"/usr/bin/chmod", "0640", "--", cfg}, execOpts{User: projectUID, Group: projectUID}); err != nil {
						return out, err
					}
					changed("chmod 0644 wp-config.php")
				}
			}
		case "disallow_file_edit", "debug_off":
			name := "DISALLOW_FILE_EDIT"
			if id == "debug_off" {
				name = "WP_DEBUG"
			}
			v, err := b.wpExec(ctx, cell, path, ops.WpRead("config", "get", name))
			if err != nil {
				return out, err
			}
			val := strings.ToLower(strings.TrimSpace(v.Stdout))
			isOn := v.Code == 0 && (val == "1" || val == "true")
			if id == "disallow_file_edit" {
				r.Status = ok(isOn)
			} else {
				r.Status = ok(!isOn)
			}
			if r.Status == "fail" && apply {
				target := map[string]string{"disallow_file_edit": "true", "debug_off": "false"}[id]
				if _, err := b.wpRun(ctx, cell, path, ops.WpWrite("config", "set", name, target, "--raw")); err != nil {
					return out, err
				}
				changed("set " + name + " back to " + map[string]string{"true": "false", "false": "true"}[target])
			}
		case "xmlrpc_disabled", "user_enumeration":
			file, body := muXmlrpcFile, muXmlrpcBody
			if id == "user_enumeration" {
				file, body = muUserEnum, muUserEnumBod
			}
			r.Status = ok(b.fileExists(ctx, cell, mu+file))
			if r.Status == "fail" && apply {
				if _, err := b.run(ctx, cell, []string{"/usr/bin/mkdir", "-p", "--", path + "/wp-content/mu-plugins"}, execOpts{User: projectUID, Group: projectUID}); err != nil {
					return out, err
				}
				if err := b.putFile(ctx, cell, mu+file, []byte(body), "0644", projectUID, projectUID); err != nil {
					return out, err
				}
				changed("delete the file wp-content/mu-plugins/" + file)
			}
		case "default_admin":
			v, err := b.wpExec(ctx, cell, path, ops.WpRead("user", "list", "--role=administrator", "--field=user_login", "--format=json"))
			if err == nil && v.Code == 0 {
				var names []string
				if json.Unmarshal([]byte(v.Stdout), &names) == nil {
					bad := false
					for _, n := range names {
						bad = bad || strings.EqualFold(n, "admin")
					}
					r.Status = ok(!bad)
				}
			}
		case "table_prefix":
			v, err := b.wpExec(ctx, cell, path, ops.WpRead("config", "get", "table_prefix"))
			if err == nil && v.Code == 0 {
				r.Status = ok(strings.TrimSpace(v.Stdout) != "wp_")
			}
		default:
			return out, ops.Errorf(ops.CodeWpArgumentInvalid, "unknown check")
		}
		out = append(out, r)
	}
	return out, nil
}

var _ = fmt.Sprintf
