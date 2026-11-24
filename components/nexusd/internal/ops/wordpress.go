package ops

import "strings"

// WordPress toolkit (contracts/nexusd-ops.md, "WordPress", ADR-0016): WP-CLI runs INSIDE the cell as the project
// user with an argument vector nexusd builds itself (see wpargv.go). Codes and limits.
const (
	CodeWpArgumentInvalid = "wp.argument_invalid"  // 400
	CodeWpInstallNotFound = "wp.install_not_found" // 404
	CodeWpCliFailed       = "wp.cli_failed"        // 409, params.code shortened
	MaxWpInstalls         = 20                     // installations one inventory returns
	MaxWpPlugins          = 200                    // plugins per update call
	MaxWpThemes           = 50                     // themes per update call
	MaxWpOutput           = 256 << 10              // bytes of one WP-CLI output that nexusd looks at
	WpModeCore            = "core"
	WpModePlugins         = "plugins"
	WpModeThemes          = "themes"
	WpModePluginState     = "plugin_state"
)

func init() {
	securityStatus[CodeWpArgumentInvalid] = 400
	securityStatus[CodeWpInstallNotFound] = 404
	securityStatus[CodeWpCliFailed] = 409
}

// WpHardeningChecks are the ids of the hardening checks, in display order.
var WpHardeningChecks = []string{"file_permissions", "disallow_file_edit", "xmlrpc_disabled", "user_enumeration", "config_protected", "debug_off", "default_admin", "table_prefix"}

// WpFixable are the checks `apply` can fix; the other ones are advice only.
var WpFixable = map[string]bool{"file_permissions": true, "disallow_file_edit": true, "xmlrpc_disabled": true, "user_enumeration": true, "config_protected": true, "debug_off": true}

// WpBase addresses one WordPress installation in a service of a cell.
type WpBase struct {
	Cell    string `json:"cell"`
	Service string `json:"service"`
	Path    string `json:"path"`
}

// Validate checks cell, service and path (absolute, no `..`, no `//`).
func (a WpBase) Validate() error {
	if err := ValidName(a.Cell); err != nil {
		return err
	}
	if err := ValidService(a.Service); err != nil {
		return err
	}
	return ValidWpPath(a.Path)
}

// ValidWpPath checks an installation path.
func ValidWpPath(p string) error {
	if !WpPathRe.MatchString(p) || strings.Contains(p, "..") || strings.Contains(p, "//") || strings.HasSuffix(p, "/") && p != "/" {
		return Errorf(CodeWpArgumentInvalid, "invalid installation path")
	}
	for _, seg := range strings.Split(p[1:], "/") {
		if seg == "." || seg == "" {
			return Errorf(CodeWpArgumentInvalid, "invalid installation path")
		}
	}
	return nil
}

// WpInventoryArgs are the arguments of wp.inventory.
type WpInventoryArgs struct {
	Cell    string   `json:"cell"`
	Service string   `json:"service"`
	Paths   []string `json:"paths"`
}

// Validate checks the fields; at most MaxWpInstalls paths.
func (a WpInventoryArgs) Validate() error {
	if err := ValidName(a.Cell); err != nil {
		return err
	}
	if err := ValidService(a.Service); err != nil {
		return err
	}
	if len(a.Paths) > MaxWpInstalls {
		return invalid("at most %d paths", MaxWpInstalls)
	}
	for _, p := range a.Paths {
		if err := ValidWpPath(p); err != nil {
			return err
		}
	}
	return nil
}

// WpComponent is a plugin or theme.
type WpComponent struct {
	Slug          string  `json:"slug"`
	Version       string  `json:"version"`
	Active        bool    `json:"active"`
	UpdateVersion *string `json:"updateVersion"`
	Tested        *string `json:"tested"`
}

// WpHardeningStatus is one check result of the inventory.
type WpHardeningStatus struct {
	ID     string `json:"id"`
	Status string `json:"status"` // ok | fail | unknown | not_applicable
}

// WpInstall is one detected installation.
type WpInstall struct {
	Path        string              `json:"path"`
	Version     string              `json:"version"`
	SiteURL     string              `json:"siteUrl"`
	Multisite   bool                `json:"multisite"`
	Locale      string              `json:"locale"`
	Plugins     []WpComponent       `json:"plugins"`
	Themes      []WpComponent       `json:"themes"`
	Core        WpCoreUpdate        `json:"core"`
	Hardening   []WpHardeningStatus `json:"hardening"`
	Maintenance bool                `json:"maintenance"`
	Checksums   string              `json:"checksums"` // ok | fail | unknown (core files against the official checksums)
}

// WpCoreUpdate is the core update state.
type WpCoreUpdate struct {
	UpdateVersion *string `json:"updateVersion"`
	UpdateType    string  `json:"updateType"` // major | minor | patch | "" (none)
}

// WpInventoryResult is the result of wp.inventory.
type WpInventoryResult struct {
	Installs  []WpInstall `json:"installs"`
	ScannedAt string      `json:"scannedAt"`
}

// WpCoreTarget is the optional target version of a core update.
type WpCoreTarget struct {
	Version string `json:"version"`
}

// WpPluginState is the target of `plugin_state`.
type WpPluginState struct {
	Slug   string `json:"slug"`
	Active bool   `json:"active"`
}

// WpUpdateArgs are the arguments of wp.update.
type WpUpdateArgs struct {
	WpBase
	Mode    string         `json:"mode"`
	Core    *WpCoreTarget  `json:"core"`
	Plugins []string       `json:"plugins"`
	Themes  []string       `json:"themes"`
	State   *WpPluginState `json:"state"`
	DryRun  bool           `json:"dryRun"`
}

// Validate checks the mode and exactly the fields it needs.
func (a WpUpdateArgs) Validate() error {
	if err := a.WpBase.Validate(); err != nil {
		return err
	}
	for _, s := range append(append([]string{}, a.Plugins...), a.Themes...) {
		if s != "*" && !wpSlugRe.MatchString(s) {
			return Errorf(CodeWpArgumentInvalid, "invalid slug")
		}
	}
	switch a.Mode {
	case WpModeCore:
		if a.Core != nil && a.Core.Version != "" && !wpVersionRe.MatchString(a.Core.Version) {
			return Errorf(CodeWpArgumentInvalid, "invalid core version")
		}
		if len(a.Plugins)+len(a.Themes) > 0 || a.State != nil {
			return invalid("mode core takes no plugins, themes or state")
		}
	case WpModePlugins:
		if len(a.Plugins) < 1 || len(a.Plugins) > MaxWpPlugins || len(a.Themes) > 0 || a.State != nil || a.Core != nil {
			return invalid("mode plugins takes 1-%d plugins", MaxWpPlugins)
		}
	case WpModeThemes:
		if len(a.Themes) < 1 || len(a.Themes) > MaxWpThemes || len(a.Plugins) > 0 || a.State != nil || a.Core != nil {
			return invalid("mode themes takes 1-%d themes", MaxWpThemes)
		}
	case WpModePluginState:
		if a.State == nil || !wpSlugRe.MatchString(a.State.Slug) || len(a.Plugins)+len(a.Themes) > 0 || a.Core != nil {
			return invalid("mode plugin_state takes state{slug, active}")
		}
	default:
		return invalid("mode must be core, plugins, themes or plugin_state")
	}
	return nil
}

// WpUpdated is one component that moved to a new version.
type WpUpdated struct {
	Type string `json:"type"` // core | plugin | theme
	Slug string `json:"slug"`
	From string `json:"from"`
	To   string `json:"to"`
}

// WpFailed is one component that could not be updated.
type WpFailed struct {
	Slug string `json:"slug"`
	Code string `json:"code"`
}

// WpUpdateResult is the result of wp.update.
type WpUpdateResult struct {
	Updated   []WpUpdated `json:"updated"`
	Failed    []WpFailed  `json:"failed"`
	DbUpdated bool        `json:"dbUpdated"`
}

// WpMaintenanceArgs are the arguments of wp.maintenance.
type WpMaintenanceArgs struct {
	WpBase
	Enabled bool `json:"enabled"`
}

// WpMaintenanceResult is the result of wp.maintenance.
type WpMaintenanceResult struct {
	Enabled bool `json:"enabled"`
}

// WpHardeningArgs are the arguments of wp.hardening.
type WpHardeningArgs struct {
	WpBase
	Checks []string `json:"checks"`
	Mode   string   `json:"mode"` // check | apply
}

// Validate checks base, mode and check ids.
func (a WpHardeningArgs) Validate() error {
	if err := a.WpBase.Validate(); err != nil {
		return err
	}
	if a.Mode != "check" && a.Mode != "apply" {
		return invalid("mode must be check or apply")
	}
	if len(a.Checks) > len(WpHardeningChecks) {
		return invalid("too many checks")
	}
	for _, c := range a.Checks {
		known := false
		for _, k := range WpHardeningChecks {
			known = known || k == c
		}
		if !known || a.Mode == "apply" && !WpFixable[c] {
			return Errorf(CodeWpArgumentInvalid, "unknown or advice-only check")
		}
	}
	return nil
}

// WpHardeningResult is one result row; Undo names the opposite action ("" when nothing changed).
type WpHardeningResult struct {
	ID      string `json:"id"`
	Status  string `json:"status"`
	Changed bool   `json:"changed"`
	Undo    string `json:"undo"`
}

// WpHardeningResults is the result of wp.hardening.
type WpHardeningResults struct {
	Results []WpHardeningResult `json:"results"`
}

// WpResetPasswordArgs are the arguments of wp.admin.reset_password.
type WpResetPasswordArgs struct {
	WpBase
	UserLogin string `json:"userLogin"`
}

// Validate checks the optional login.
func (a WpResetPasswordArgs) Validate() error {
	if err := a.WpBase.Validate(); err != nil {
		return err
	}
	if a.UserLogin != "" && (!wpLoginRe.MatchString(a.UserLogin) || strings.HasPrefix(a.UserLogin, "-")) {
		return Errorf(CodeWpArgumentInvalid, "invalid login")
	}
	return nil
}

// WpResetPasswordResult carries the new password; it exists only in this result.
type WpResetPasswordResult struct {
	UserLogin string `json:"userLogin"`
	Password  string `json:"password"`
}

// WpSearchReplaceArgs are the arguments of wp.search_replace.
type WpSearchReplaceArgs struct {
	WpBase
	Search  string `json:"search"`
	Replace string `json:"replace"`
	Tables  string `json:"tables"` // prefix | all
	DryRun  bool   `json:"dryRun"`
}

// Validate checks the fixed patterns: no leading `-`, no free text.
func (a WpSearchReplaceArgs) Validate() error {
	if err := a.WpBase.Validate(); err != nil {
		return err
	}
	if !wpSearchRe.MatchString(a.Search) || a.Search[0] == '-' || !wpReplaceRe.MatchString(a.Replace) || strings.HasPrefix(a.Replace, "-") || a.Search == a.Replace {
		return Errorf(CodeWpArgumentInvalid, "search and replace must follow the fixed pattern")
	}
	if a.Tables != "prefix" && a.Tables != "all" {
		return invalid("tables must be prefix or all")
	}
	return nil
}

// WpTableCount is the number of replacements in one table.
type WpTableCount struct {
	Table string `json:"table"`
	Count int    `json:"count"`
}

// WpSearchReplaceResult is the result of wp.search_replace.
type WpSearchReplaceResult struct {
	Matches      int            `json:"matches"`
	Replacements int            `json:"replacements"`
	PerTable     []WpTableCount `json:"perTable"`
}

func init() {
	wp := func(a any) string {
		switch v := a.(type) {
		case WpInventoryArgs:
			return v.Cell
		case WpUpdateArgs:
			return v.Cell
		case WpMaintenanceArgs:
			return v.Cell
		case WpHardeningArgs:
			return v.Cell
		case WpResetPasswordArgs:
			return v.Cell
		case WpSearchReplaceArgs:
			return v.Cell
		}
		return ""
	}
	res := cellRes(wp)
	def[WpInventoryArgs]("wp.inventory", Spec{Resource: res})
	// Updates and searches can take minutes: they do not hold the global lock.
	def[WpUpdateArgs]("wp.update", Spec{Resource: res, Async: true})
	def[WpMaintenanceArgs]("wp.maintenance", Spec{Resource: res})
	def[WpHardeningArgs]("wp.hardening", Spec{Resource: res})
	def[WpResetPasswordArgs]("wp.admin.reset_password", Spec{Resource: res})
	// A real replacement takes a protected snapshot first (ADR-0017); the dry run changes nothing.
	def[WpSearchReplaceArgs]("wp.search_replace", Spec{Resource: res, Async: true, Protect: func(a any) string {
		if v := a.(WpSearchReplaceArgs); !v.DryRun {
			return v.Cell
		}
		return ""
	}})
}
