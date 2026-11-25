package fake

import (
	"context"
	"fmt"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// WordPress toolkit (wp.*): a simulated WordPress per installation, memory only. It never runs anything; it answers
// like WP-CLI would for the same state, so the control plane and its tests can walk the whole flow (detect, update,
// harden, maintenance, search-replace) without a cell. A service created from the catalog template `wordpress`
// carries one installation at ops.WpDefaultPath; SeedWordpress adds more (tests, dev).

// WpDefaultPath is where the fake finds the WordPress of a catalog service.
const WpDefaultPath = "/var/www/html"

type wpSite struct {
	Version     string
	CoreUpdate  string
	SiteURL     string
	Locale      string
	Multisite   bool
	Maintenance bool
	Plugins     map[string]*wpComp
	Themes      map[string]*wpComp
	Hardening   map[string]string // check id -> ok | fail
	Admins      []string
	Rows        map[string]int // table -> number of rows holding the search text (search-replace)
	ChecksumsOK bool
	Prefix      string
	Passwords   int
	NoIndex     bool // blog_public=0 (wp.clone)
	MailOff     bool // mail blocked (wp.clone)
}

type wpComp struct {
	Version, Update, Tested string
	Active, Broken          bool
}

// FailWpUpdate names components ("plugin:<slug>", "core") whose update fails (test hook).
func (b *Backend) FailWpUpdate(keys ...string) {
	b.mu.Lock()
	defer b.mu.Unlock()
	b.wpFail = map[string]bool{}
	for _, k := range keys {
		b.wpFail[k] = true
	}
}

// SeedWordpress registers a simulated installation (tests and development); version "" = 6.4.2.
func (b *Backend) SeedWordpress(cell, service, path, version string) {
	b.mu.Lock()
	defer b.mu.Unlock()
	b.seedWp(cell, service, path, version)
}

func wpKey(cell, service, path string) string { return cell + "|" + service + "|" + path }

func (b *Backend) seedWp(cell, service, path, version string) *wpSite {
	if b.wp == nil {
		b.wp = map[string]*wpSite{}
	}
	if version == "" {
		version = "6.4.2"
	}
	s := &wpSite{
		Version: version, CoreUpdate: "6.7.1", SiteURL: "https://example.test", Locale: "de_DE", ChecksumsOK: true, Prefix: "wp_",
		Plugins: map[string]*wpComp{
			"akismet":        {Version: "5.3", Update: "5.3.5", Tested: "6.7", Active: true},
			"contact-form-7": {Version: "5.8.4", Update: "5.9.0", Tested: "6.4", Active: true},
			"woocommerce":    {Version: "8.4.0", Update: "9.0.0", Tested: "6.4", Active: true},
			"hello":          {Version: "1.7.2", Active: false},
		},
		Themes: map[string]*wpComp{
			"twentytwentyfour":  {Version: "1.0", Update: "1.2", Active: true},
			"twentytwentythree": {Version: "1.3"},
		},
		Hardening: map[string]string{"file_permissions": "fail", "disallow_file_edit": "fail", "xmlrpc_disabled": "fail", "user_enumeration": "fail",
			"config_protected": "ok", "debug_off": "ok", "default_admin": "fail", "table_prefix": "fail"},
		Admins: []string{"admin", "redaktion"},
		Rows:   map[string]int{"wp_options": 3, "wp_posts": 12, "wp_postmeta": 4},
	}
	if version == s.CoreUpdate {
		s.CoreUpdate = ""
	}
	b.wp[wpKey(cell, service, path)] = s
	return s
}

// wpSites returns the sites of a service; a catalog `wordpress` service gets its default site on first use.
func (b *Backend) wpSites(cell, service string) (map[string]*wpSite, error) {
	svc, err := b.svc(cell, service)
	if err != nil {
		return nil, err
	}
	if svc.Catalog == "wordpress" {
		if _, ok := b.wp[wpKey(cell, service, WpDefaultPath)]; !ok {
			b.seedWp(cell, service, WpDefaultPath, "")
		}
	}
	out := map[string]*wpSite{}
	prefix := cell + "|" + service + "|"
	for k, s := range b.wp {
		if strings.HasPrefix(k, prefix) {
			out[strings.TrimPrefix(k, prefix)] = s
		}
	}
	return out, nil
}

func (b *Backend) wpSite(base ops.WpBase) (*wpSite, error) {
	if _, err := b.active(base.Cell); err != nil {
		return nil, err
	}
	sites, err := b.wpSites(base.Cell, base.Service)
	if err != nil {
		return nil, err
	}
	s, ok := sites[base.Path]
	if !ok {
		return nil, ops.Errorf(ops.CodeWpInstallNotFound, "no WordPress at %s", base.Path)
	}
	return s, nil
}

func wpUpdateType(from, to string) string {
	a, b := strings.Split(from, "."), strings.Split(to, ".")
	for len(a) < 3 {
		a = append(a, "0")
	}
	for len(b) < 3 {
		b = append(b, "0")
	}
	if a[0] != b[0] || a[1] != b[1] {
		return "major"
	}
	return "minor"
}

func strPtr(s string) *string {
	if s == "" {
		return nil
	}
	return &s
}

func sortedKeys(m map[string]*wpComp) []string {
	out := make([]string, 0, len(m))
	for k := range m {
		out = append(out, k)
	}
	sort.Strings(out)
	return out
}

func (s *wpSite) components(m map[string]*wpComp) []ops.WpComponent {
	out := []ops.WpComponent{}
	for _, k := range sortedKeys(m) {
		c := m[k]
		out = append(out, ops.WpComponent{Slug: k, Version: c.Version, Active: c.Active, UpdateVersion: strPtr(c.Update), Tested: strPtr(c.Tested)})
	}
	return out
}

func (s *wpSite) hardening() []ops.WpHardeningStatus {
	out := []ops.WpHardeningStatus{}
	for _, id := range ops.WpHardeningChecks {
		out = append(out, ops.WpHardeningStatus{ID: id, Status: s.Hardening[id]})
	}
	return out
}

// WpInventory lists the installations of the service (all, or the named paths).
func (b *Backend) WpInventory(_ context.Context, a ops.WpInventoryArgs) (ops.WpInventoryResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	if _, err := b.active(a.Cell); err != nil {
		return ops.WpInventoryResult{}, err
	}
	sites, err := b.wpSites(a.Cell, a.Service)
	if err != nil {
		return ops.WpInventoryResult{}, err
	}
	paths := a.Paths
	if len(paths) == 0 {
		for p := range sites {
			paths = append(paths, p)
		}
		sort.Strings(paths)
	}
	res := ops.WpInventoryResult{Installs: []ops.WpInstall{}, ScannedAt: b.now().UTC().Format(time.RFC3339)}
	for _, p := range paths {
		s, ok := sites[p]
		if !ok {
			continue
		}
		checks := "ok"
		if !s.ChecksumsOK {
			checks = "fail"
		}
		core := ops.WpCoreUpdate{UpdateVersion: strPtr(s.CoreUpdate)}
		if s.CoreUpdate != "" {
			core.UpdateType = wpUpdateType(s.Version, s.CoreUpdate)
		}
		res.Installs = append(res.Installs, ops.WpInstall{Path: p, Version: s.Version, SiteURL: s.SiteURL, Multisite: s.Multisite, Locale: s.Locale,
			Plugins: s.components(s.Plugins), Themes: s.components(s.Themes), Core: core, Hardening: s.hardening(), Maintenance: s.Maintenance, Checksums: checks})
	}
	return res, nil
}

// WpUpdate updates core, plugins or themes, or switches a plugin; dryRun only reports what would change.
func (b *Backend) WpUpdate(_ context.Context, a ops.WpUpdateArgs) (ops.WpUpdateResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	s, err := b.wpSite(a.WpBase)
	if err != nil {
		return ops.WpUpdateResult{}, err
	}
	res := ops.WpUpdateResult{Updated: []ops.WpUpdated{}, Failed: []ops.WpFailed{}}
	pick := func(typ string, m map[string]*wpComp, slugs []string) {
		if len(slugs) == 1 && slugs[0] == "*" {
			slugs = sortedKeys(m)
		}
		for _, slug := range slugs {
			c, ok := m[slug]
			switch {
			case !ok:
				res.Failed = append(res.Failed, ops.WpFailed{Slug: slug, Code: "not_installed"})
			case c.Update == "":
			case b.wpFail[typ+":"+slug]:
				res.Failed = append(res.Failed, ops.WpFailed{Slug: slug, Code: "download_failed"})
			default:
				res.Updated = append(res.Updated, ops.WpUpdated{Type: typ, Slug: slug, From: c.Version, To: c.Update})
				if !a.DryRun {
					c.Version, c.Update = c.Update, ""
				}
			}
		}
	}
	switch a.Mode {
	case ops.WpModeCore:
		target := s.CoreUpdate
		if a.Core != nil && a.Core.Version != "" {
			target = a.Core.Version
		}
		switch {
		case target == "" || target == s.Version:
		case b.wpFail["core"]:
			res.Failed = append(res.Failed, ops.WpFailed{Slug: "core", Code: "download_failed"})
		default:
			res.Updated = append(res.Updated, ops.WpUpdated{Type: "core", Slug: "core", From: s.Version, To: target})
			if !a.DryRun {
				s.Version, s.CoreUpdate, res.DbUpdated = target, "", true
			}
		}
	case ops.WpModePlugins:
		pick("plugin", s.Plugins, a.Plugins)
	case ops.WpModeThemes:
		pick("theme", s.Themes, a.Themes)
	case ops.WpModePluginState:
		c, ok := s.Plugins[a.State.Slug]
		if !ok {
			return res, ops.Errorf(ops.CodeWpCliFailed, "plugin is not installed")
		}
		if !a.DryRun {
			c.Active = a.State.Active
		}
	}
	return res, nil
}

// WpMaintenance switches the maintenance mode.
func (b *Backend) WpMaintenance(_ context.Context, a ops.WpMaintenanceArgs) (ops.WpMaintenanceResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	s, err := b.wpSite(a.WpBase)
	if err != nil {
		return ops.WpMaintenanceResult{}, err
	}
	s.Maintenance = a.Enabled
	return ops.WpMaintenanceResult{Enabled: s.Maintenance}, nil
}

var wpUndo = map[string]string{
	"file_permissions": "restore the previous file permissions", "disallow_file_edit": "set DISALLOW_FILE_EDIT to false", "xmlrpc_disabled": "delete the mu-plugin nexus-xmlrpc-off.php",
	"user_enumeration": "delete the mu-plugin nexus-no-user-enum.php", "config_protected": "chmod 0644 wp-config.php", "debug_off": "set WP_DEBUG to true",
}

// WpHardening checks or applies the hardening checks.
func (b *Backend) WpHardening(_ context.Context, a ops.WpHardeningArgs) (ops.WpHardeningResults, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	s, err := b.wpSite(a.WpBase)
	if err != nil {
		return ops.WpHardeningResults{}, err
	}
	checks := a.Checks
	if len(checks) == 0 {
		checks = ops.WpHardeningChecks
	}
	out := ops.WpHardeningResults{Results: []ops.WpHardeningResult{}}
	for _, id := range checks {
		r := ops.WpHardeningResult{ID: id, Status: s.Hardening[id]}
		if a.Mode == "apply" && ops.WpFixable[id] && s.Hardening[id] != "ok" {
			s.Hardening[id] = "ok"
			r.Status, r.Changed, r.Undo = "ok", true, wpUndo[id]
		}
		out.Results = append(out.Results, r)
	}
	return out, nil
}

// WpResetPassword answers a new password for the (first) administrator; it is not stored anywhere in the fake.
func (b *Backend) WpResetPassword(_ context.Context, a ops.WpResetPasswordArgs) (ops.WpResetPasswordResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	s, err := b.wpSite(a.WpBase)
	if err != nil {
		return ops.WpResetPasswordResult{}, err
	}
	login := a.UserLogin
	if login == "" {
		login = s.Admins[0]
	}
	found := false
	for _, n := range s.Admins {
		found = found || n == login
	}
	if !found {
		return ops.WpResetPasswordResult{}, ops.Errorf(ops.CodeWpCliFailed, "no such user")
	}
	s.Passwords++
	return ops.WpResetPasswordResult{UserLogin: login, Password: "Fake-" + strconv.Itoa(s.Passwords) + "-Pw-correct-horse"}, nil
}

// WpSearchReplace counts (dry run) or applies a replacement of the site address in the simulated tables.
func (b *Backend) WpSearchReplace(_ context.Context, a ops.WpSearchReplaceArgs) (ops.WpSearchReplaceResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	s, err := b.wpSite(a.WpBase)
	if err != nil {
		return ops.WpSearchReplaceResult{}, err
	}
	res := ops.WpSearchReplaceResult{PerTable: []ops.WpTableCount{}}
	if !strings.Contains(s.SiteURL, a.Search) && a.Search != "example.test" {
		return res, nil
	}
	tables := make([]string, 0, len(s.Rows))
	for t := range s.Rows {
		tables = append(tables, t)
	}
	sort.Strings(tables)
	for _, t := range tables {
		n := s.Rows[t]
		if n == 0 {
			continue
		}
		res.PerTable = append(res.PerTable, ops.WpTableCount{Table: t, Count: n})
		res.Matches += n
		res.Replacements += n
	}
	if !a.DryRun {
		s.SiteURL = strings.ReplaceAll(s.SiteURL, a.Search, a.Replace)
		for t := range s.Rows {
			s.Rows[t] = 0
		}
	}
	return res, nil
}

var _ = fmt.Sprintf
