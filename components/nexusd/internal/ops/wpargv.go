package ops

import (
	"regexp"
	"strings"
)

// WP-CLI allowlist (contracts/nexusd-ops.md, "WordPress"): the ONLY subcommands nexusd ever hands to WP-CLI. The
// control plane never sends a command; nexusd builds the argument vector itself from typed, validated fields and
// checks it once more with WpCheck right before the process starts (defence in depth). No shell: the vector goes
// straight to the Incus exec API. `eval`, `eval-file`, `shell`, `db`, `package`, `--exec`, `--require`, `--ssh`,
// `--http`, `--url` and installs from free URLs are not in the list and cannot be added by a caller.

// WpPathRe is the pattern of an installation path inside the cell.
var WpPathRe = regexp.MustCompile(`^/[A-Za-z0-9._/-]{1,255}$`)

var (
	wpSlugRe    = regexp.MustCompile(`^[a-z0-9][a-z0-9_-]{0,99}$`)
	wpVersionRe = regexp.MustCompile(`^[0-9A-Za-z.+_-]{1,40}$`)
	wpSearchRe  = regexp.MustCompile(`^[A-Za-z0-9._~:/?#@!$&()*+,;=%-]{1,255}$`)
	wpReplaceRe = regexp.MustCompile(`^[A-Za-z0-9._~:/?#@!$&()*+,;=%-]{0,255}$`)
	wpLoginRe   = regexp.MustCompile(`^[A-Za-z0-9 ._@-]{1,60}$`)
	wpFieldsRe  = regexp.MustCompile(`^[A-Za-z_]+(,[A-Za-z_]+){0,9}$`)
	wpJSONRe    = regexp.MustCompile(`^json$`)
	wpUserRe    = regexp.MustCompile(`^user_login$`)
)

// WpOptions are the options `option get` may read.
var WpOptions = map[string]bool{"siteurl": true, "home": true, "blogname": true, "blog_public": true, "WPLANG": true}

// WpConfigGet are the constants `config get` may read; WpConfigSet those `config set` may write (value true|false only).
var (
	WpConfigGet = map[string]bool{"DISALLOW_FILE_EDIT": true, "WP_DEBUG": true, "table_prefix": true}
	WpConfigSet = map[string]bool{"DISALLOW_FILE_EDIT": true, "WP_DEBUG": true}
)

// wpUserFields are the columns `user list --fields` may name: never user_pass, activation key or session tokens.
var wpUserFields = map[string]bool{"ID": true, "user_login": true, "display_name": true, "user_email": true, "roles": true, "user_registered": true}

type wpRule struct {
	words      []string                  // leading words, exact
	flags      map[string]bool           // exact flags without value
	valueFlags map[string]*regexp.Regexp // `--name=` -> pattern of the value
	check      func(rest []string) bool  // checks ALL positional arguments (nil: use max and positional)
	max        int                       // maximum number of positional arguments
	positional *regexp.Regexp            // pattern of every positional argument
}

func flagSet(n ...string) map[string]bool {
	m := map[string]bool{}
	for _, s := range n {
		m[s] = true
	}
	return m
}

var wpListFlags = map[string]*regexp.Regexp{"--fields": wpFieldsRe, "--format": wpJSONRe}

var wpRules = []wpRule{
	{words: []string{"core", "version"}},
	{words: []string{"core", "check-update"}, valueFlags: wpListFlags},
	{words: []string{"core", "update"}, valueFlags: map[string]*regexp.Regexp{"--version": wpVersionRe}},
	{words: []string{"core", "update-db"}},
	{words: []string{"core", "is-installed"}, flags: flagSet("--network")},
	{words: []string{"core", "verify-checksums"}},
	{words: []string{"plugin", "list"}, valueFlags: wpListFlags},
	{words: []string{"plugin", "update"}, flags: flagSet("--all"), positional: wpSlugRe, max: 200},
	{words: []string{"plugin", "activate"}, positional: wpSlugRe, max: 1},
	{words: []string{"plugin", "deactivate"}, positional: wpSlugRe, max: 1},
	{words: []string{"plugin", "verify-checksums"}, flags: flagSet("--all"), positional: wpSlugRe, max: 1},
	{words: []string{"theme", "list"}, valueFlags: wpListFlags},
	{words: []string{"theme", "update"}, flags: flagSet("--all"), positional: wpSlugRe, max: 50},
	{words: []string{"option", "get"}, check: func(r []string) bool { return len(r) == 1 && WpOptions[r[0]] }},
	{words: []string{"option", "update"}, check: func(r []string) bool { return len(r) == 2 && r[0] == "blog_public" && r[1] == "0" }}, // wp.clone: discourage indexing, nothing else is writable
	{words: []string{"config", "get"}, check: func(r []string) bool { return len(r) == 1 && WpConfigGet[r[0]] }},
	{words: []string{"config", "set"}, flags: flagSet("--raw"), check: func(r []string) bool {
		return len(r) == 2 && WpConfigSet[r[0]] && (r[1] == "true" || r[1] == "false")
	}},
	{words: []string{"user", "list"}, flags: flagSet("--role=administrator"), valueFlags: map[string]*regexp.Regexp{"--fields": wpFieldsRe, "--field": wpUserRe, "--format": wpJSONRe}},
	{words: []string{"user", "reset-password"}, flags: flagSet("--skip-email", "--porcelain"), positional: wpLoginRe, max: 1},
	{words: []string{"user", "session", "destroy"}, flags: flagSet("--all"), positional: wpLoginRe, max: 1},
	{words: []string{"maintenance-mode", "status"}},
	{words: []string{"maintenance-mode", "activate"}},
	{words: []string{"maintenance-mode", "deactivate"}},
	{words: []string{"cache", "flush"}},
	{words: []string{"search-replace"}, flags: flagSet("--skip-columns=guid", "--precise", "--report-changed-only", "--dry-run", "--all-tables", "--all-tables-with-prefix"),
		check: func(r []string) bool {
			return len(r) == 2 && wpSearchRe.MatchString(r[0]) && wpReplaceRe.MatchString(r[1]) && r[0][0] != '-' && (r[1] == "" || r[1][0] != '-')
		}},
}

// WpGlobal are the global flags the builders put in front of the subcommand.
var WpGlobal = map[string]bool{"--skip-plugins": true, "--skip-themes": true, "--no-color": true}

// WpCheck reports whether the arguments AFTER `--path=<p>` form an allowlisted WP-CLI call.
func WpCheck(args []string) bool {
	i := 0
	for i < len(args) && WpGlobal[args[i]] {
		i++
	}
	args = args[i:]
	for _, r := range wpRules {
		if len(args) < len(r.words) || strings.Join(args[:len(r.words)], "\x00") != strings.Join(r.words, "\x00") {
			continue
		}
		return r.accepts(args[len(r.words):])
	}
	return false
}

func (r wpRule) accepts(rest []string) bool {
	var pos []string
	for _, a := range rest {
		switch {
		case r.flags[a]:
		case strings.HasPrefix(a, "--"):
			name, val, ok := strings.Cut(a, "=")
			re := r.valueFlags[name]
			if !ok || re == nil || !re.MatchString(val) {
				return false
			}
			if name == "--fields" && r.words[0] == "user" && !wpUserFieldsOK(val) {
				return false
			}
		default:
			pos = append(pos, a)
		}
	}
	if r.check != nil {
		return r.check(pos)
	}
	if len(pos) > r.max {
		return false
	}
	for _, p := range pos {
		if r.positional == nil || !r.positional.MatchString(p) || strings.HasPrefix(p, "-") {
			return false
		}
	}
	return true
}

func wpUserFieldsOK(v string) bool {
	for _, f := range strings.Split(v, ",") {
		if !wpUserFields[f] {
			return false
		}
	}
	return true
}

// WpRead builds a read-only call: no plugin or theme code of the site runs.
func WpRead(sub ...string) []string {
	return append([]string{"--skip-plugins", "--skip-themes", "--no-color"}, sub...)
}

// WpWrite builds a call that changes the site (plugins load, as updates need them).
func WpWrite(sub ...string) []string { return append([]string{"--no-color"}, sub...) }
