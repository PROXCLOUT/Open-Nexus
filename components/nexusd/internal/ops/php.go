package ops

import (
	"github.com/opennexus/opennexus-os/components/nexusd/internal/nodeapp"
	"regexp"
	"slices"
	"sort"
	"strconv"
	"strings"
)

// PhpExtensionAllowlist is the allowlist of the runtime store entry (mirrors the control plane's RuntimeCatalog::PHP_EXTENSIONS).
var PhpExtensionAllowlist = []string{"bcmath", "curl", "gd", "intl", "mbstring", "mysqli", "opcache", "pdo_mysql", "pdo_pgsql", "pgsql", "redis", "sodium", "xml", "zip", "imagick", "apcu"}

// CodeRuntimeExtensionForbidden: the extension is not in the allowlist of the runtime (400).
const CodeRuntimeExtensionForbidden = "runtime.extension_forbidden"

// CodeRuntimeVersionUnavailable: the version is not in the node store (404).
const CodeRuntimeVersionUnavailable = "runtime.version_unavailable"

// PhpOpcache are the OPcache switches of a deploy.
type PhpOpcache struct {
	Enabled            bool `json:"enabled"`
	ValidateTimestamps bool `json:"validateTimestamps"`
}

// PhpDeploySettings are the typed ini values of a deploy (the same checks as php.config.set).
type PhpDeploySettings struct {
	MemoryLimit       string     `json:"memoryLimit"`
	UploadMaxFilesize string     `json:"uploadMaxFilesize"`
	PostMaxSize       string     `json:"postMaxSize"`
	MaxExecutionTime  int        `json:"maxExecutionTime"`
	MaxInputVars      int        `json:"maxInputVars"`
	Opcache           PhpOpcache `json:"opcache"`
}

// PhpDeploy is the `php` field of workload.deploy (kind website, runtime php|php-legacy; null otherwise).
type PhpDeploy struct {
	Version    string            `json:"version"`
	Engine     string            `json:"engine"` // frankenphp | php-fpm | apache-fpm
	WorkerMode bool              `json:"workerMode"`
	Settings   PhpDeploySettings `json:"settings"`
	Extensions []string          `json:"extensions"`
	// Node is an optional Node.js major version ("22") for build scripts of the website (npm run build); "" = none. It is installed as
	// root of the cell from the official tarball with a pinned SHA-256 (NodeToolsReleases), never through a shell pipe.
	Node string `json:"node,omitempty"`
}

// Validate checks the version, engine, every value like php.config.set and the extension allowlist.
func (p PhpDeploy) Validate() error {
	if !phpVersionRe.MatchString(p.Version) {
		return invalid("php.version must be 8.1 to 8.5")
	}
	switch p.Engine {
	case "frankenphp", "php-fpm", "apache-fpm":
	default:
		return invalid("php.engine must be frankenphp, php-fpm or apache-fpm")
	}
	if p.WorkerMode && p.Engine != "frankenphp" {
		return invalid("php.workerMode is only possible with frankenphp")
	}
	s := p.Settings
	for _, c := range []struct{ key, val string }{
		{"memory_limit", s.MemoryLimit}, {"upload_max_filesize", s.UploadMaxFilesize}, {"post_max_size", s.PostMaxSize},
		{"max_execution_time", strconv.Itoa(s.MaxExecutionTime)}, {"max_input_vars", strconv.Itoa(s.MaxInputVars)},
	} {
		if !phpDirectives[c.key](c.val) {
			return invalid("invalid value for php.settings %s", c.key)
		}
	}
	if len(p.Extensions) > MaxPhpExtensions {
		return invalid("at most %d extensions", MaxPhpExtensions)
	}
	for _, e := range p.Extensions {
		if !phpExtRe.MatchString(e) {
			return invalid("invalid extension name")
		}
		if !slices.Contains(PhpExtensionAllowlist, e) {
			return Errorf(CodeRuntimeExtensionForbidden, "extension %q is not in the allowlist of the runtime", e)
		}
	}
	if p.Node != "" {
		if _, ok := NodeToolsReleases[p.Node]; !ok {
			return Errorf(CodeRuntimeVersionUnavailable, "php.node %q is not offered (known: %s)", p.Node, strings.Join(NodeToolsMajors(), ", "))
		}
	}
	return nil
}

// NodeDeploy is the `node` field of workload.deploy (kind app, runtime node; null otherwise). Commands are argument lists, never shell lines.
type NodeDeploy struct {
	Version          string   `json:"version"`
	PackageManager   string   `json:"packageManager"`
	InstallCommand   []string `json:"installCommand"`
	BuildCommand     []string `json:"buildCommand"`
	StartCommand     []string `json:"startCommand"`
	RequireLockfile  bool     `json:"requireLockfile"`
	WorkingDirectory string   `json:"workingDirectory"`
	NodeEnv          string   `json:"nodeEnv"`
}

var (
	nodeVersionRe = regexp.MustCompile(`^[0-9]{2}$`)
	nodeWorkDirRe = regexp.MustCompile(`^[A-Za-z0-9._/-]{1,255}$`)
)

func validArgv(name string, argv []string, required bool) error {
	if len(argv) == 0 {
		if required {
			return invalid("node.%s is required", name)
		}
		return nil
	}
	if len(argv) > 32 {
		return invalid("node.%s has too many arguments", name)
	}
	for _, a := range argv {
		if a == "" || len(a) > 512 || strings.ContainsAny(a, "\x00\n\r") {
			return invalid("invalid argument in node.%s", name)
		}
	}
	return nil
}

// Validate checks the typed Node.js settings.
func (n NodeDeploy) Validate() error { return n.validate(false, nodeapp.ValidateStart) }

// validateFor picks the rules of the source: an upload may leave the start command empty, a stack app may start `sh <script>`.
func (n NodeDeploy) validateFor(src *Source) error {
	if src != nil && src.Stack {
		if len(n.InstallCommand) > 0 || len(n.BuildCommand) > 0 {
			return opInvalid("node.installCommand and node.buildCommand must be empty for source.stack: the template script builds")
		}
		return n.validate(false, nodeapp.ValidateStackStart)
	}
	return n.validate(src != nil && src.Upload != nil, nodeapp.ValidateStart)
}

// validate: allowEmptyStart is true for uploaded apps, where nexusd detects the start command in the release.
func (n NodeDeploy) validate(allowEmptyStart bool, checkStart func([]string) error) error {
	if !nodeVersionRe.MatchString(n.Version) {
		return invalid("node.version must be a major version like 24")
	}
	if _, offered := NodeToolsReleases[n.Version]; !offered && n.Version != nodeapp.DebianMajor {
		return Errorf(CodeRuntimeVersionUnavailable, "node.version %q is not offered (known: %s)", n.Version, strings.Join(append([]string{nodeapp.DebianMajor}, NodeToolsMajors()...), ", "))
	}
	switch n.PackageManager {
	case "npm", "pnpm", "yarn":
	default:
		return invalid("node.packageManager must be npm, pnpm or yarn")
	}
	switch n.NodeEnv {
	case "production", "development":
	default:
		return invalid("node.nodeEnv must be production or development")
	}
	if !nodeWorkDirRe.MatchString(n.WorkingDirectory) || strings.Contains(n.WorkingDirectory, "..") || strings.HasPrefix(n.WorkingDirectory, "/") {
		return invalid("node.workingDirectory must be a relative path")
	}
	if err := validArgv("installCommand", n.InstallCommand, false); err != nil { // empty: nexusd decides (npm ci only with a lockfile and dependencies)
		return err
	}
	if err := validArgv("buildCommand", n.BuildCommand, false); err != nil {
		return err
	}
	// empty startCommand: nexusd detects it in the unpacked release (uploaded apps only; checked by the backend)
	if err := validArgv("startCommand", n.StartCommand, !allowEmptyStart); err != nil {
		return err
	}
	if len(n.StartCommand) > 0 {
		if err := checkStart(n.StartCommand); err != nil {
			return invalid("node.startCommand: %v", err)
		}
	}
	return nil
}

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
