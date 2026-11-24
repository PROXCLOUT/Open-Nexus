package ops

import (
	"regexp"
	"sort"
	"strconv"
)

// PHP settings of a website service (contracts/nexusd-ops.md, "php.config.set").
//
// The control plane sends typed values; nexusd writes the pool and ini
// drop-in itself from a fixed allowlist, checks the result with the fixed
// argv `php-fpm<ver> -t` and reloads gracefully (`systemctl reload`). A
// check that fails leaves the previous configuration active. Never offered:
// php-cgi (CVE-2024-4577 class), free ini lines, `open_basedir` (fixed to the
// cell's web root) and `disable_functions` as an ini value (own list, the
// platform base list is always added).

var (
	phpVersionRe  = regexp.MustCompile(`^8\.[1-5]$`)
	phpSizeRe     = regexp.MustCompile(`^[0-9]{1,5}M$`)
	phpTimezoneRe = regexp.MustCompile(`^(UTC|[A-Za-z]+(/[A-Za-z0-9_+-]+){1,2})$`)
	phpCharsetRe  = regexp.MustCompile(`^[A-Za-z0-9-]{1,30}$`)
	phpCacheRe    = regexp.MustCompile(`^[0-9]{1,4}[KM]$`)
	phpExtRe      = regexp.MustCompile(`^[a-z][a-z0-9_]{1,29}$`)
	phpFuncRe     = regexp.MustCompile(`^[a-z_][a-z0-9_]{1,63}$`)
)

// Limits of one call.
const (
	MaxPhpExtensions       = 64
	MaxPhpDisableFunctions = 200
)

type phpDirective func(v string) bool

func phpInt(min, max int) phpDirective {
	return func(v string) bool {
		n, err := strconv.Atoi(v)
		return err == nil && strconv.Itoa(n) == v && n >= min && n <= max
	}
}

func phpRe(re *regexp.Regexp) phpDirective { return re.MatchString }

func phpEnum(values ...string) phpDirective {
	return func(v string) bool {
		for _, e := range values {
			if v == e {
				return true
			}
		}
		return false
	}
}

var phpBool = phpEnum("0", "1")

// phpDirectives is the allowlist of ini keys (key -> value check). Everything else is rejected.
var phpDirectives = map[string]phpDirective{
	"memory_limit":                phpRe(phpSizeRe),
	"upload_max_filesize":         phpRe(phpSizeRe),
	"post_max_size":               phpRe(phpSizeRe),
	"max_execution_time":          phpInt(1, 600),
	"max_input_vars":              phpInt(100, 100000),
	"max_input_time":              phpInt(-1, 600),
	"max_file_uploads":            phpInt(1, 1000),
	"display_errors":              phpBool,
	"log_errors":                  phpBool,
	"error_reporting":             phpInt(0, 32767),
	"date.timezone":               phpRe(phpTimezoneRe),
	"opcache.enable":              phpBool,
	"opcache.validate_timestamps": phpBool,
	"opcache.memory_consumption":  phpInt(32, 1024),
	"session.gc_maxlifetime":      phpInt(60, 604800),
	"session.cookie_samesite":     phpEnum("Lax", "Strict", "None"),
	"session.use_strict_mode":     phpBool,
	"allow_url_fopen":             phpBool,
	"short_open_tag":              phpBool,
	"default_charset":             phpRe(phpCharsetRe),
	"realpath_cache_size":         phpRe(phpCacheRe),
	"realpath_cache_ttl":          phpInt(0, 86400),
	"output_buffering":            phpInt(0, 65536),
	"zlib.output_compression":     phpBool,
}

// PhpDirectiveNames returns the allowed ini keys, sorted.
func PhpDirectiveNames() []string {
	out := make([]string, 0, len(phpDirectives))
	for k := range phpDirectives {
		out = append(out, k)
	}
	sort.Strings(out)
	return out
}

// PhpFpm is the pool configuration.
type PhpFpm struct {
	Pm          string `json:"pm"` // dynamic | ondemand | static
	MaxChildren int    `json:"maxChildren"`
	MaxRequests int    `json:"maxRequests"`
}

// PhpConfigSetArgs are the arguments of php.config.set.
type PhpConfigSetArgs struct {
	Cell             string            `json:"cell"`
	Service          string            `json:"service"`
	Version          string            `json:"version"`
	Ini              map[string]string `json:"ini"`
	Fpm              PhpFpm            `json:"fpm"`
	Extensions       []string          `json:"extensions"`
	DisableFunctions []string          `json:"disableFunctions"`
}

// Validate checks names, version, every ini key against the allowlist, the pool and the lists.
func (a PhpConfigSetArgs) Validate() error {
	if err := (ServiceRef{Cell: a.Cell, Service: a.Service}).Validate(); err != nil {
		return err
	}
	if !phpVersionRe.MatchString(a.Version) {
		return invalid("version must be 8.1 to 8.5")
	}
	if len(a.Ini) > len(phpDirectives) {
		return invalid("too many ini keys")
	}
	for k, v := range a.Ini {
		check, ok := phpDirectives[k]
		if !ok {
			return invalid("ini key %q is not allowed", k)
		}
		if !check(v) {
			return invalid("invalid value for ini key %q", k)
		}
	}
	switch a.Fpm.Pm {
	case "dynamic", "ondemand", "static":
	default:
		return invalid("fpm.pm must be dynamic, ondemand or static")
	}
	if a.Fpm.MaxChildren < 1 || a.Fpm.MaxChildren > 200 {
		return invalid("fpm.maxChildren must be 1-200")
	}
	if a.Fpm.MaxRequests < 0 || a.Fpm.MaxRequests > 10000 {
		return invalid("fpm.maxRequests must be 0-10000")
	}
	if len(a.Extensions) > MaxPhpExtensions {
		return invalid("at most %d extensions", MaxPhpExtensions)
	}
	for _, e := range a.Extensions {
		if !phpExtRe.MatchString(e) {
			return invalid("invalid extension name")
		}
	}
	if len(a.DisableFunctions) > MaxPhpDisableFunctions {
		return invalid("at most %d disabled functions", MaxPhpDisableFunctions)
	}
	for _, f := range a.DisableFunctions {
		if !phpFuncRe.MatchString(f) {
			return invalid("invalid function name")
		}
	}
	return nil
}

// PhpConfigSetResult is the result of php.config.set.
type PhpConfigSetResult struct {
	Version   string `json:"version"` // exact patch version now active, e.g. 8.3.28
	Handler   string `json:"handler"` // always php-fpm
	Validated bool   `json:"validated"`
	Reload    string `json:"reload"` // graceful
	AppliedAt string `json:"appliedAt"`
}

func init() {
	def[PhpConfigSetArgs]("php.config.set", Spec{Resource: func(a any) (string, string) { return "service", a.(PhpConfigSetArgs).Service }})
}
