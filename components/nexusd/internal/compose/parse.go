package compose

import (
	"fmt"
	"math"
	"net"
	"path"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"
	"unicode/utf8"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

var (
	serviceNameRe = regexp.MustCompile(`^[a-z][a-z0-9-]{0,30}$`)
	aliasRe       = regexp.MustCompile(`^[a-z][a-z0-9-]{0,62}$`)
	envNameRe     = regexp.MustCompile(`^[A-Z_][A-Z0-9_]{0,63}$`) // as ADR-0028 (ops.ValidateImageEnv)
	varNameRe     = regexp.MustCompile(`^[A-Za-z_][A-Za-z0-9_]{0,63}$`)
	buildArgRe    = regexp.MustCompile(`^[A-Za-z_][A-Za-z0-9_]{0,63}$`)
	volNameRe     = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9_.-]{0,62}$`)
	netNameRe     = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9_.-]{0,62}$`)
	relPathRe     = regexp.MustCompile(`^[A-Za-z0-9._@+-]+(?:/[A-Za-z0-9._@+-]+)*$`)
	absPathRe     = regexp.MustCompile(`^/(?:[A-Za-z0-9._@%+=,-]+(?:/[A-Za-z0-9._@%+=,-]+)*)?$`)
	targetRe      = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$`)
	userRe        = regexp.MustCompile(`^([0-9]{1,5})(?::([0-9]{1,5}))?$`)
	sizeRe        = regexp.MustCompile(`^([0-9]{1,4}) ?(G|GB|GiB)?$`)
	memRe         = regexp.MustCompile(`^([0-9]{1,15}) ?([kKmMgG]?)(i?[bB])?$`)
	httpPathRe    = regexp.MustCompile(`^/[A-Za-z0-9._~!*'();:@&=+,/?%-]{0,254}$`)
)

// bail carries an args.invalid (or other hard) error out of the recursive parse; Parse recovers it. Any other panic is a bug
// and is re-raised (the fuzz test finds it).
type bail struct{ err error }

type parser struct {
	res   *Result
	stack *Stack
	// network named by each service (for the cross check)
	svcNet map[string]string
}

func invalidAt(p, format string, a ...any) *ops.Error {
	e := ops.Errorf(ops.CodeArgsInvalid, "%s: %s", p, fmt.Sprintf(format, a...))
	e.Params = map[string]any{"path": p}
	return e
}

func (p *parser) fail(at, format string, a ...any) { panic(bail{invalidAt(at, format, a...)}) }

func (p *parser) violate(rule, service, at string) {
	p.res.Violations = append(p.res.Violations, ops.Violation{Rule: rule, Service: service, Path: at})
}

func (p *parser) ignore(at string) { p.stack.Ignored = append(p.stack.Ignored, at) }

// Parse reads a Compose file into the strict model. The error is args.invalid (unreadable YAML, malformed value, limit) or a
// specific code (image.registry_forbidden, container.volume_invalid); policy findings are in Result.Violations, all of them
// collected (the panel shows every finding at once). A Result is returned only when err is nil.
func Parse(spec string) (res *Result, err error) {
	if len(spec) == 0 || len(spec) > MaxSpecBytes {
		return nil, ops.Errorf(ops.CodeArgsInvalid, "compose file must be 1 byte to 256 KiB")
	}
	if !utf8.ValidString(spec) || strings.ContainsRune(spec, 0) {
		return nil, ops.Errorf(ops.CodeArgsInvalid, "compose file is not valid UTF-8 text")
	}
	root, perr := ops.ParseYAML(spec)
	if perr != nil {
		return nil, ops.Errorf(ops.CodeArgsInvalid, "compose file not readable: %v", perr)
	}
	top, ok := root.(map[string]any)
	if !ok {
		return nil, ops.Errorf(ops.CodeArgsInvalid, "compose file must be a mapping")
	}
	p := &parser{res: &Result{Violations: []ops.Violation{}}, stack: &Stack{Services: []*Service{}, Volumes: []*Volume{}, Ignored: []string{}, StartOrder: []string{}}, svcNet: map[string]string{}}
	p.res.Stack = p.stack
	defer func() {
		if r := recover(); r != nil {
			b, ok := r.(bail)
			if !ok {
				panic(r)
			}
			res, err = nil, b.err
		}
	}()
	p.parseTop(top)
	return p.res, nil
}

// Check is Parse in the shape of compose.check (contracts/nexusd-ops.md: compose.check uses the strict model).
func Check(spec string) (ops.ComposeCheckResult, error) {
	r, err := Parse(spec)
	if err != nil {
		return ops.ComposeCheckResult{}, err
	}
	return r.CheckResult(), nil
}

// sortedKeys returns the keys in order, without keys that contain "$": scanDollar has already reported those
// (compose.interpolation_forbidden), and skipping them keeps the finding from turning into an args.invalid further down.
func sortedKeys(m map[string]any) []string {
	out := make([]string, 0, len(m))
	for k := range m {
		if !strings.Contains(k, "$") {
			out = append(out, k)
		}
	}
	sort.Strings(out)
	return out
}

func allKeys(m map[string]any) []string {
	out := make([]string, 0, len(m))
	for k := range m {
		out = append(out, k)
	}
	sort.Strings(out)
	return out
}

// isNull: the YAML reader gives "" for an empty value; "null" and "~" are the YAML spellings of null.
func isNull(v any) bool {
	s, ok := v.(string)
	return ok && (s == "" || s == "null" || s == "~" || s == "Null" || s == "NULL")
}

func serviceOf(at string) string {
	if rest, ok := strings.CutPrefix(at, "services."); ok {
		name, _, _ := strings.Cut(rest, ".")
		return name
	}
	return ""
}

// scanDollar records compose.interpolation_forbidden for every "$" outside the values of services.<name>.environment
// (ADR-0030 section 3: variables come only from the stack's variable store and only into environment).
func (p *parser) scanDollar(v any, at string) {
	switch t := v.(type) {
	case map[string]any:
		for _, k := range allKeys(t) {
			sub := k
			if at != "" {
				sub = at + "." + k
			}
			if at == "" && strings.HasPrefix(k, "x-") && k != "x-opennexus" {
				continue // ignored extensions are never read
			}
			if strings.Contains(k, "$") {
				p.violate(RuleInterpolation, serviceOf(sub), sub)
				continue
			}
			if strings.HasPrefix(sub, "services.") && strings.Count(sub, ".") == 2 && k == "environment" {
				continue // values are checked by environment(); names must match envNameRe anyway
			}
			p.scanDollar(t[k], sub)
		}
	case []any:
		for i, e := range t {
			p.scanDollar(e, fmt.Sprintf("%s[%d]", at, i))
		}
	case string:
		if strings.Contains(t, "$") {
			p.violate(RuleInterpolation, serviceOf(at), at)
		}
	}
}

// str returns a scalar. ok is false for a value with "$" (already a violation of scanDollar): the caller skips it.
func (p *parser) str(v any, at string) (string, bool) {
	s, isStr := v.(string)
	if !isStr {
		p.fail(at, "expected a single value")
	}
	if strings.Contains(s, "$") {
		return "", false
	}
	if len(s) > MaxArgLen {
		p.fail(at, "value is too long")
	}
	return s, true
}

func (p *parser) mapping(v any, at string) map[string]any {
	if isNull(v) {
		return map[string]any{}
	}
	m, ok := v.(map[string]any)
	if !ok {
		p.fail(at, "expected a mapping")
	}
	return m
}

func (p *parser) list(v any, at string) []any {
	if isNull(v) {
		return nil
	}
	l, ok := v.([]any)
	if !ok {
		p.fail(at, "expected a list")
	}
	return l
}

func truthy(s string) (val, ok bool) {
	switch strings.ToLower(strings.TrimSpace(s)) {
	case "true", "yes", "on", "y":
		return true, true
	case "false", "no", "off", "n":
		return false, true
	}
	return false, false
}

func (p *parser) boolean(v any, at string) (bool, bool) {
	s, ok := p.str(v, at)
	if !ok {
		return false, false
	}
	b, ok := truthy(s)
	if !ok {
		p.fail(at, "expected true or false")
	}
	return b, true
}

func (p *parser) parseTop(top map[string]any) {
	p.scanDollar(top, "")
	for _, k := range sortedKeys(top) {
		switch {
		case k == "services" || k == "volumes" || k == "networks" || k == "x-opennexus":
		case k == "version" || k == "name":
			p.ignore(k)
		case strings.HasPrefix(k, "x-"):
			p.ignore(k)
		default: // secrets, configs, include and everything unknown
			p.violate(RuleUnsupportedKey, "", k)
		}
	}
	services, ok := top["services"].(map[string]any)
	if !ok || len(sortedKeys(services)) == 0 {
		p.fail("services", "at least one service is required")
	}
	if len(services) > MaxServices {
		p.fail("services", "at most %d services per stack", MaxServices)
	}
	for _, name := range sortedKeys(services) {
		if !serviceNameRe.MatchString(name) {
			p.fail("services."+name, "service names are lower-case letters, digits and -, starting with a letter, at most 31 characters")
		}
		p.stack.Services = append(p.stack.Services, p.service(name, services[name]))
	}
	if v, ok := top["volumes"]; ok {
		p.topVolumes(p.mapping(v, "volumes"))
	}
	if v, ok := top["networks"]; ok {
		p.topNetworks(p.mapping(v, "networks"))
	}
	if v, ok := top["x-opennexus"]; ok {
		p.xOpenNexus(p.mapping(v, "x-opennexus"))
	}
	p.crossCheck()
}

func (p *parser) service(name string, raw any) *Service {
	base := "services." + name
	cfg, ok := raw.(map[string]any)
	if !ok {
		p.fail(base, "a service must be a mapping")
	}
	sv := &Service{Name: name, Restart: "no", Environment: []EnvVar{}, Ports: []Port{}, Expose: []Port{}, Mounts: []Mount{}, DependsOn: []Dependency{}, Aliases: []string{}}
	sourceSeen := false
	var memDeploy, memLimit int64
	for _, k := range sortedKeys(cfg) {
		v, at := cfg[k], base+"."+k
		if rule, ok := serviceKeyRule[k]; ok {
			p.violate(rule, name, at)
			continue
		}
		if ignoredServiceKeys[k] {
			p.ignore(at)
			continue
		}
		switch k {
		case "image":
			sourceSeen = true
			if s, ok := p.str(v, at); ok {
				if s == "" || len(s) > 255 {
					p.fail(at, "image must be 1 to 255 characters")
				}
				sv.Image = s
			}
		case "build":
			sourceSeen = true // a refused build still counts: report the violation, not "needs image or build"
			p.build(sv, v, at)
		case "command":
			sv.Command, sv.HasCommand = p.argv(sv, v, at)
		case "entrypoint":
			sv.Entrypoint, sv.HasEntry = p.argv(sv, v, at)
		case "environment":
			p.environment(sv, v, at)
		case "env_file":
			p.envFiles(sv, v, at)
		case "ports":
			p.ports(sv, v, at, false)
		case "expose":
			p.ports(sv, v, at, true)
		case "volumes":
			p.mounts(sv, v, at)
		case "depends_on":
			p.dependsOn(sv, v, at)
		case "healthcheck":
			p.healthcheck(sv, v, at)
		case "restart":
			p.restart(sv, v, at)
		case "user":
			p.user(sv, v, at)
		case "working_dir":
			if s, ok := p.str(v, at); ok {
				if len(s) > 255 || !absPathRe.MatchString(s) || path.Clean(s) != s {
					p.fail(at, "working_dir must be an absolute, normalized path")
				}
				sv.WorkingDir = s
			}
		case "networks":
			p.serviceNetworks(sv, v, at)
		case "deploy":
			memDeploy = p.deploy(sv, v, at)
		case "mem_limit":
			if s, ok := p.str(v, at); ok {
				memLimit = p.memory(s, at)
			}
		case "cpus":
			if s, ok := p.str(v, at); ok {
				p.setCPUs(sv, s, at)
			}
		case "stop_grace_period":
			if s, ok := p.str(v, at); ok {
				d := p.duration(s, at)
				if d > MaxStopGrace {
					p.fail(at, "stop_grace_period is at most 120s")
				}
				sv.StopGrace = d
			}
		case "stop_signal":
			if s, ok := p.str(v, at); ok {
				sig := strings.ToUpper(strings.TrimSpace(s))
				if !strings.HasPrefix(sig, "SIG") {
					sig = "SIG" + sig
				}
				if !stopSignals[sig] {
					p.fail(at, "stop_signal must be one of SIGTERM, SIGINT, SIGQUIT, SIGHUP, SIGUSR1, SIGUSR2, SIGWINCH")
				}
				sv.StopSignal = sig
			}
		case "platform":
			if s, ok := p.str(v, at); ok && s != "linux/amd64" {
				p.violate(RulePlatform, name, at)
			}
		case "privileged":
			if b, ok := p.boolean(v, at); ok && b {
				p.violate(RuleNoPrivileged, name, at)
			}
		case "cap_add":
			if l, isList := v.([]any); !isNull(v) && (!isList || len(l) > 0) {
				p.violate(RuleNoAddedCaps, name, at)
			}
		case "scale":
			if s, ok := p.str(v, at); ok {
				if n, err := strconv.Atoi(s); err != nil || n < 0 {
					p.fail(at, "scale must be a number")
				} else if n != 1 {
					p.violate(RuleReplicas, name, at)
				}
			}
		default: // includes service-level x-* extensions: only the top level may carry them
			p.violate(RuleUnsupportedKey, name, at)
		}
	}
	if memDeploy != 0 && memLimit != 0 && memDeploy != memLimit {
		p.fail(base, "mem_limit and deploy.resources.limits.memory differ")
	}
	if memDeploy != 0 {
		sv.MemoryBytes = memDeploy
	} else if memLimit != 0 {
		sv.MemoryBytes = memLimit
	}
	if sv.Build == nil && sv.Image != "" {
		ref, err := ParseImageRef(sv.Image)
		if err != nil {
			e, _ := err.(*ops.Error)
			if e != nil && e.Code == ops.CodeArgsInvalid {
				p.fail(base+".image", "%s", e.Message)
			}
			panic(bail{err})
		}
		sv.ImageRef = ref
	}
	if sv.Build == nil && sv.Image == "" && !sourceSeen {
		p.fail(base, "a service needs image or build")
	}
	return sv
}

// ParseImageRef splits "registry/repo[:tag][@sha256:...]" and checks it against the registry allowlist of nexusd (ADR-0028
// section 3). Without tag and digest the tag is "latest" (Compose); the deploy resolves every tag to a digest.
func ParseImageRef(s string) (*Image, error) {
	name, digest, _ := strings.Cut(s, "@")
	tag := ""
	if i := strings.LastIndex(name, ":"); i >= 0 && !strings.Contains(name[i+1:], "/") {
		name, tag = name[:i], name[i+1:]
	}
	if tag == "" && digest == "" {
		tag = "latest"
	}
	ref, err := ops.ParseImage(name, tag, digest)
	if err != nil {
		return nil, err
	}
	if !ops.RegistryAllowed(ref.Registry, ops.DefaultRegistryAllowlist) {
		e := ops.Errorf(ops.CodeImageRegistryForbidden, "registry %q is not on the allowlist", ref.Registry)
		e.Params = map[string]any{"host": ref.Registry}
		return nil, e
	}
	return &Image{Registry: ref.Registry, Repo: ref.Repo, Tag: ref.Tag, Digest: ref.Digest}, nil
}

// relPath checks a relative path inside the repository. ok is false for an absolute, escaping or remote path (the caller reports
// compose.build_override); a path with other characters is args.invalid.
func (p *parser) relPath(s, at string) (string, bool) {
	if s == "" || s == "." || s == "./" {
		return ".", true
	}
	if strings.Contains(s, "://") || strings.HasPrefix(s, "git@") || strings.HasPrefix(s, "/") || strings.HasPrefix(s, "~") || strings.Contains(s, `\`) {
		return "", false
	}
	c := path.Clean(s)
	if c == ".." || strings.HasPrefix(c, "../") {
		return "", false
	}
	if c == "." {
		return c, true
	}
	if len(c) > 255 || !relPathRe.MatchString(c) {
		p.fail(at, "path may contain letters, digits and . _ @ + - only")
	}
	return c, true
}

func (p *parser) build(sv *Service, v any, at string) {
	b := &Build{Dockerfile: "Dockerfile", Args: map[string]string{}}
	switch t := v.(type) {
	case string:
		s, ok := p.str(t, at)
		if !ok {
			return
		}
		c, ok := p.relPath(s, at)
		if !ok {
			p.violate(RuleBuildOverride, sv.Name, at)
			return
		}
		b.Context = c
	case map[string]any:
		b.Context = "."
		for _, k := range sortedKeys(t) {
			kv, kat := t[k], at+"."+k
			if rule, ok := buildKeyRule[k]; ok {
				p.violate(rule, sv.Name, kat)
				continue
			}
			switch k {
			case "context":
				if s, ok := p.str(kv, kat); ok {
					c, ok := p.relPath(s, kat)
					if !ok {
						p.violate(RuleBuildOverride, sv.Name, kat)
						continue
					}
					b.Context = c
				}
			case "dockerfile":
				if s, ok := p.str(kv, kat); ok {
					c, ok := p.relPath(s, kat)
					if !ok || c == "." {
						p.violate(RuleBuildOverride, sv.Name, kat)
						continue
					}
					b.Dockerfile = c
				}
			case "args":
				p.buildArgs(b, sv, kv, kat)
			case "target":
				if s, ok := p.str(kv, kat); ok {
					if !targetRe.MatchString(s) {
						p.fail(kat, "invalid build target")
					}
					b.Target = s
				}
			default: // dockerfile_inline, cache_from, labels, tags, platforms, ...
				p.violate(RuleUnsupportedKey, sv.Name, kat)
			}
		}
	default:
		p.fail(at, "build must be a path or a mapping")
	}
	sv.Build = b
}

func (p *parser) buildArgs(b *Build, sv *Service, v any, at string) {
	set := func(k, val, kat string) {
		if !buildArgRe.MatchString(k) {
			p.fail(kat, "invalid build argument name")
		}
		if _, dup := b.Args[k]; dup {
			p.fail(kat, "duplicate build argument %s", k)
		}
		if strings.ContainsAny(val, "\x00\r\n") {
			p.fail(kat, "build argument values are single lines")
		}
		b.Args[k] = val
	}
	switch t := v.(type) {
	case map[string]any:
		for _, k := range sortedKeys(t) {
			if s, ok := p.str(t[k], at+"."+k); ok {
				set(k, s, at+"."+k)
			}
		}
	case []any:
		for i, e := range t {
			eat := fmt.Sprintf("%s[%d]", at, i)
			s, ok := p.str(e, eat)
			if !ok {
				continue
			}
			k, val, has := strings.Cut(s, "=")
			if !has {
				p.fail(eat, "build arguments need a value (KEY=value); nothing is taken from the server's environment")
			}
			set(k, val, eat)
		}
	default:
		if !isNull(v) {
			p.fail(at, "args must be a mapping or a list")
		}
	}
	if len(b.Args) > MaxBuildArgs {
		p.fail(at, "at most %d build arguments", MaxBuildArgs)
	}
}

// argv reads command or entrypoint: list form only (compose.command_string for the string form, which Compose would split like a
// shell). An empty list is kept (it clears the image's value).
func (p *parser) argv(sv *Service, v any, at string) ([]string, bool) {
	if isNull(v) {
		return nil, false
	}
	switch t := v.(type) {
	case string:
		p.violate(RuleCommandString, sv.Name, at)
		return nil, false
	case []any:
		return p.vector(t, at), true
	}
	p.fail(at, "expected a list of arguments")
	return nil, false
}

func (p *parser) vector(l []any, at string) []string {
	if len(l) > MaxArgs {
		p.fail(at, "at most %d arguments", MaxArgs)
	}
	out := make([]string, 0, len(l))
	total := 0
	for i, e := range l {
		s, ok := p.str(e, fmt.Sprintf("%s[%d]", at, i))
		if !ok {
			continue
		}
		total += len(s)
		out = append(out, s)
	}
	if total > MaxArgsTotal {
		p.fail(at, "arguments are too long")
	}
	return out
}

func (p *parser) environment(sv *Service, v any, at string) {
	seen := map[string]bool{}
	add := func(name, value string, ref bool, eat string) {
		if !envNameRe.MatchString(name) {
			p.fail(eat, "variable names are upper-case letters, digits and _, starting with a letter or _")
		}
		if seen[name] {
			p.fail(eat, "duplicate variable %s", name)
		}
		seen[name] = true
		if len(value) > MaxEnvValue || strings.ContainsAny(value, "\x00\r\n") || !utf8.ValidString(value) {
			p.fail(eat, "variable values are single lines of at most %d bytes", MaxEnvValue)
		}
		if err := checkInterpolation(value); err != nil {
			p.violate(RuleInterpolation, sv.Name, eat)
		}
		sv.Environment = append(sv.Environment, EnvVar{Name: name, Value: value, Ref: ref})
	}
	switch t := v.(type) {
	case map[string]any:
		for _, k := range sortedKeys(t) {
			eat := at + "." + k
			s, isStr := t[k].(string)
			if !isStr {
				p.fail(eat, "expected a single value")
			}
			if s == "null" || s == "~" {
				s = ""
			}
			add(k, s, false, eat)
		}
	case []any:
		for i, e := range t {
			eat := fmt.Sprintf("%s[%d]", at, i)
			s, isStr := e.(string)
			if !isStr {
				p.fail(eat, "expected KEY=value")
			}
			k, val, has := strings.Cut(s, "=")
			add(k, val, !has, eat)
		}
	default:
		if !isNull(v) {
			p.fail(at, "environment must be a mapping or a list")
		}
	}
	if len(sv.Environment) > MaxEnv {
		p.fail(at, "at most %d variables per service", MaxEnv)
	}
}

// checkInterpolation accepts plain text, "$$" (a literal $), ${NAME} and ${NAME:-default} (default without $ and }).
func checkInterpolation(s string) error {
	_, err := Interpolate(s, func(string) (string, bool) { return "", true })
	return err
}

// Interpolate resolves ${NAME} and ${NAME:-default} in an environment value from the stack's variable store (lookup); "$$" is a
// literal "$". Every other use of "$" is an error (compose.interpolation_forbidden). A name that lookup does not know is
// empty, as in Compose, unless a default is given. Deploys do not use this form: they call InterpolateStrict.
func Interpolate(s string, lookup func(string) (string, bool)) (string, error) {
	out, _, err := interpolate(s, lookup)
	return out, err
}

// InterpolateStrict is Interpolate that also returns the names the value needs but the variable store does not hold: `${NAME}`
// without a default whose lookup says "not provided". A variable that is provided with an empty value is NOT missing (the operator
// set it on purpose); `${NAME:-default}` never is. The caller refuses the deploy when the list is not empty (fail closed): a
// forgotten password must not silently become an empty password.
func InterpolateStrict(s string, lookup func(string) (string, bool)) (value string, missing []string, err error) {
	return interpolate(s, lookup)
}

func interpolate(s string, lookup func(string) (string, bool)) (string, []string, error) {
	if !strings.Contains(s, "$") {
		return s, nil, nil
	}
	var b strings.Builder
	var missing []string
	for i := 0; i < len(s); i++ {
		if s[i] != '$' {
			b.WriteByte(s[i])
			continue
		}
		if i+1 < len(s) && s[i+1] == '$' {
			b.WriteByte('$')
			i++
			continue
		}
		if i+1 >= len(s) || s[i+1] != '{' {
			return "", nil, fmt.Errorf("only ${NAME} and ${NAME:-default} are allowed")
		}
		end := strings.IndexByte(s[i+2:], '}')
		if end < 0 {
			return "", nil, fmt.Errorf("unterminated ${")
		}
		expr := s[i+2 : i+2+end]
		name, def, hasDef := strings.Cut(expr, ":-")
		if !varNameRe.MatchString(name) || strings.ContainsAny(def, "${") {
			return "", nil, fmt.Errorf("only ${NAME} and ${NAME:-default} are allowed")
		}
		val, ok := lookup(name)
		if !ok && !hasDef {
			missing = append(missing, name)
		}
		if (!ok || val == "") && hasDef {
			val = def
		}
		b.WriteString(val)
		i += 2 + end
	}
	return b.String(), missing, nil
}

func (p *parser) envFiles(sv *Service, v any, at string) {
	addName := func(s, eat string) {
		s = strings.TrimPrefix(s, "./")
		if s == "" || len(s) > 128 || !relPathRe.MatchString(s) || path.Clean(s) != s || strings.HasPrefix(s, "..") {
			p.fail(eat, "env_file names a variable set of the panel: a relative file name without ..")
		}
		sv.EnvFiles = append(sv.EnvFiles, s)
	}
	switch t := v.(type) {
	case string:
		if s, ok := p.str(t, at); ok {
			addName(s, at)
		}
	case []any:
		for i, e := range t {
			eat := fmt.Sprintf("%s[%d]", at, i)
			if m, isMap := e.(map[string]any); isMap {
				for _, k := range sortedKeys(m) {
					switch k {
					case "path":
						if s, ok := p.str(m[k], eat+".path"); ok {
							addName(s, eat+".path")
						}
					case "required":
						p.boolean(m[k], eat+".required")
					default:
						p.violate(RuleUnsupportedKey, sv.Name, eat+"."+k)
					}
				}
				continue
			}
			if s, ok := p.str(e, eat); ok {
				addName(s, eat)
			}
		}
	default:
		p.fail(at, "env_file must be a name or a list")
	}
	if len(sv.EnvFiles) > MaxEnvFiles {
		p.fail(at, "at most %d variable sets per service", MaxEnvFiles)
	}
}

// portRange parses "80" or "8000-8010".
func (p *parser) portRange(s, at string) (int, int) {
	lo, hi, isRange := strings.Cut(s, "-")
	a, err := strconv.Atoi(lo)
	if err != nil || a < 1 || a > 65535 || lo != strconv.Itoa(a) {
		p.fail(at, "invalid port")
	}
	b := a
	if isRange {
		if b, err = strconv.Atoi(hi); err != nil || b < a || b > 65535 || hi != strconv.Itoa(b) {
			p.fail(at, "invalid port range")
		}
		if b-a+1 > MaxPortRange {
			p.fail(at, "port ranges cover at most %d ports", MaxPortRange)
		}
	}
	return a, b
}

// port parses one port (no range).
func (p *parser) port(s, at string) int {
	if strings.Contains(s, "-") {
		p.fail(at, "expected one port")
	}
	a, _ := p.portRange(s, at)
	return a
}

func hasDBPort(a, b int) bool {
	for port := range dbPorts {
		if port >= a && port <= b {
			return true
		}
	}
	return false
}

func (p *parser) ports(sv *Service, v any, at string, expose bool) {
	for i, e := range p.list(v, at) {
		eat := fmt.Sprintf("%s[%d]", at, i)
		var pt Port
		pt.Proto = "tcp"
		switch t := e.(type) {
		case string:
			s, ok := p.str(t, eat)
			if !ok {
				continue
			}
			spec, proto, hasProto := strings.Cut(s, "/")
			if hasProto {
				if proto != "tcp" && proto != "udp" {
					p.fail(eat, "protocol must be tcp or udp")
				}
				pt.Proto = proto
			}
			if strings.Contains(spec, "[") {
				p.fail(eat, "IPv6 bindings are not supported")
			}
			parts := strings.Split(spec, ":")
			if expose && len(parts) != 1 {
				p.fail(eat, "expose takes container ports only")
			}
			switch len(parts) {
			case 1:
				pt.ContainerFrom, pt.ContainerTo = p.portRange(parts[0], eat)
			case 2:
				pt.HostFrom, pt.HostTo = p.portRange(parts[0], eat)
				pt.ContainerFrom, pt.ContainerTo = p.portRange(parts[1], eat)
			case 3:
				pt.HostIP = parts[0]
				if parts[1] != "" {
					pt.HostFrom, pt.HostTo = p.portRange(parts[1], eat)
				}
				pt.ContainerFrom, pt.ContainerTo = p.portRange(parts[2], eat)
			default:
				p.fail(eat, "expected [[ip:]host:]container[/proto]")
			}
		case map[string]any:
			if expose {
				p.fail(eat, "expose takes container ports only")
			}
			for _, k := range sortedKeys(t) {
				kat := eat + "." + k
				s, ok := p.str(t[k], kat)
				if !ok {
					continue
				}
				switch k {
				case "target":
					pt.ContainerFrom, pt.ContainerTo = p.portRange(s, kat)
				case "published":
					pt.HostFrom, pt.HostTo = p.portRange(s, kat)
				case "host_ip":
					pt.HostIP = s
				case "protocol":
					if s != "tcp" && s != "udp" {
						p.fail(kat, "protocol must be tcp or udp")
					}
					pt.Proto = s
				case "mode", "name", "app_protocol":
					p.ignore(kat)
				default:
					p.violate(RuleUnsupportedKey, sv.Name, kat)
				}
			}
			if pt.ContainerFrom == 0 {
				p.fail(eat, "target is required")
			}
		default:
			p.fail(eat, "expected a port")
		}
		if pt.HostIP != "" {
			ip := net.ParseIP(pt.HostIP)
			if ip == nil || ip.To4() == nil {
				p.fail(eat, "host IP must be an IPv4 address")
			}
			pt.Internal = ip.IsLoopback()
		}
		if pt.HostFrom != 0 && pt.HostTo-pt.HostFrom != pt.ContainerTo-pt.ContainerFrom {
			p.fail(eat, "host and container ranges differ in size")
		}
		if !expose && !pt.Internal && (hasDBPort(pt.ContainerFrom, pt.ContainerTo) || pt.HostFrom != 0 && hasDBPort(pt.HostFrom, pt.HostTo)) {
			p.violate(RuleNoPublicDB, sv.Name, eat)
		}
		if expose {
			sv.Expose = append(sv.Expose, pt)
		} else {
			sv.Ports = append(sv.Ports, pt)
		}
	}
	if len(sv.Ports)+len(sv.Expose) > MaxPorts {
		p.fail(at, "at most %d ports and exposed ports per service", MaxPorts)
	}
}

// bindLike: a mount source that is a path, not a volume name (Compose's own rule: "." "/" "~" start a bind mount).
func bindLike(src string) bool {
	return strings.ContainsAny(src, "/~\\") || strings.HasPrefix(src, ".")
}

func (p *parser) mounts(sv *Service, v any, at string) {
	var paths []ops.ImageVolume
	for i, e := range p.list(v, at) {
		eat := fmt.Sprintf("%s[%d]", at, i)
		var m Mount
		switch t := e.(type) {
		case string:
			s, ok := p.str(t, eat)
			if !ok {
				continue
			}
			parts := strings.Split(s, ":")
			if len(parts) == 1 {
				if bindLike(parts[0]) && !strings.HasPrefix(parts[0], "/") {
					p.violate(RuleNoHostMounts, sv.Name, eat)
					continue
				}
				p.fail(eat, "anonymous volumes are not supported: declare a named volume (name:/path)")
			}
			if len(parts) > 3 {
				p.fail(eat, "expected name:/path[:ro]")
			}
			if bindLike(parts[0]) {
				p.violate(RuleNoHostMounts, sv.Name, eat)
				continue
			}
			m.Volume, m.Path = parts[0], parts[1]
			if len(parts) == 3 {
				switch parts[2] {
				case "ro":
					m.ReadOnly = true
				case "rw":
				default:
					p.fail(eat, "mount options are ro or rw only")
				}
			}
		case map[string]any:
			typ := "volume"
			if tv, ok := t["type"]; ok {
				if s, ok := p.str(tv, eat+".type"); ok {
					typ = s
				}
			}
			if typ != "volume" {
				p.violate(RuleNoHostMounts, sv.Name, eat) // bind, tmpfs, npipe, cluster, image
				continue
			}
			for _, k := range sortedKeys(t) {
				kat := eat + "." + k
				switch k {
				case "type":
				case "source":
					if s, ok := p.str(t[k], kat); ok {
						m.Volume = s
					}
				case "target":
					if s, ok := p.str(t[k], kat); ok {
						m.Path = s
					}
				case "read_only":
					m.ReadOnly, _ = p.boolean(t[k], kat)
				default: // volume.nocopy, subpath, consistency, bind, tmpfs, ...
					p.violate(RuleUnsupportedKey, sv.Name, kat)
				}
			}
			if m.Volume == "" {
				p.fail(eat, "anonymous volumes are not supported: give source")
			}
			if bindLike(m.Volume) {
				p.violate(RuleNoHostMounts, sv.Name, eat)
				continue
			}
		default:
			p.fail(eat, "expected name:/path[:ro]")
		}
		if !volNameRe.MatchString(m.Volume) {
			p.fail(eat, "invalid volume name")
		}
		for _, o := range sv.Mounts {
			if o.Volume == m.Volume {
				p.fail(eat, "volume %s is mounted twice", m.Volume)
			}
		}
		sv.Mounts = append(sv.Mounts, m)
		paths = append(paths, ops.ImageVolume{Name: fmt.Sprintf("v%d", len(paths)), Path: m.Path, SizeGB: 1})
	}
	if len(sv.Mounts) > MaxVolumesPerService {
		p.fail(at, "at most %d volumes per service", MaxVolumesPerService)
	}
	// the path rules of ADR-0028 2.1 (absolute, normalized, no overlap, nothing below /proc /sys /dev /run): container.volume_invalid
	if err := ops.ValidateVolumes(paths); err != nil {
		if e, ok := err.(*ops.Error); ok {
			e.Params = map[string]any{"path": at}
		}
		panic(bail{err})
	}
}

func (p *parser) dependsOn(sv *Service, v any, at string) {
	add := func(name, cond, eat string) {
		for _, d := range sv.DependsOn {
			if d.Service == name {
				p.fail(eat, "duplicate dependency %s", name)
			}
		}
		sv.DependsOn = append(sv.DependsOn, Dependency{Service: name, Condition: cond})
	}
	switch t := v.(type) {
	case []any:
		for i, e := range t {
			eat := fmt.Sprintf("%s[%d]", at, i)
			if s, ok := p.str(e, eat); ok {
				add(s, "service_started", eat)
			}
		}
	case map[string]any:
		for _, name := range sortedKeys(t) {
			eat := at + "." + name
			cond := "service_started"
			dm := p.mapping(t[name], eat)
			for _, k := range sortedKeys(dm) {
				kat := eat + "." + k
				switch k {
				case "condition":
					if s, ok := p.str(dm[k], kat); ok {
						switch s {
						case "service_started", "service_healthy":
							cond = s
						default: // service_completed_successfully: one-shot jobs are not part of the MVP
							p.violate(RuleUnsupportedKey, sv.Name, kat)
						}
					}
				default: // restart, required
					p.violate(RuleUnsupportedKey, sv.Name, kat)
				}
			}
			add(name, cond, eat)
		}
	default:
		if !isNull(v) {
			p.fail(at, "depends_on must be a list or a mapping")
		}
	}
}

func (p *parser) duration(s, at string) time.Duration {
	s = strings.TrimSpace(s)
	d, err := time.ParseDuration(s)
	if err != nil || d < 0 {
		p.fail(at, "expected a duration like 30s or 1m30s")
	}
	return d
}

func (p *parser) healthcheck(sv *Service, v any, at string) {
	m := p.mapping(v, at)
	hc := &Healthcheck{Interval: DefaultHealthInterval, Timeout: DefaultHealthTimeout, Retries: DefaultHealthRetries}
	testSeen := false
	for _, k := range sortedKeys(m) {
		kv, kat := m[k], at+"."+k
		switch k {
		case "test":
			testSeen = true
			switch t := kv.(type) {
			case string:
				if t == "NONE" {
					hc.Disable = true
				} else {
					p.violate(RuleHealthcheckShell, sv.Name, kat) // the string form is CMD-SHELL
				}
			case []any:
				if len(t) == 0 {
					p.fail(kat, "test must not be empty")
				}
				first, ok := p.str(t[0], kat+"[0]")
				if !ok {
					continue
				}
				switch first {
				case "CMD":
					if len(t) < 2 {
						p.fail(kat, "CMD needs a program")
					}
					hc.Test = p.vector(t[1:], kat)
				case "CMD-SHELL":
					p.violate(RuleHealthcheckShell, sv.Name, kat)
				case "NONE":
					hc.Disable = true
				default:
					p.fail(kat, `test starts with "CMD" (exec form) or "NONE"`)
				}
			default:
				p.fail(kat, "test must be a list")
			}
		case "interval", "timeout", "start_period":
			s, ok := p.str(kv, kat)
			if !ok {
				continue
			}
			d := p.duration(s, kat)
			switch k {
			case "interval":
				if d < MinHealthInterval || d > MaxHealthInterval {
					p.fail(kat, "interval must be 1s to 10m")
				}
				hc.Interval = d
			case "timeout":
				if d < MinHealthTimeout || d > MaxHealthTimeout {
					p.fail(kat, "timeout must be 1s to 5m")
				}
				hc.Timeout = d
			default:
				if d > MaxHealthStartPeriod {
					p.fail(kat, "start_period is at most 30m")
				}
				hc.StartPeriod = d
			}
		case "retries":
			if s, ok := p.str(kv, kat); ok {
				n, err := strconv.Atoi(s)
				if err != nil || n < 1 || n > MaxHealthRetries {
					p.fail(kat, "retries must be 1 to %d", MaxHealthRetries)
				}
				hc.Retries = n
			}
		case "disable":
			if b, ok := p.boolean(kv, kat); ok && b {
				hc.Disable = true
			}
		default: // start_interval and anything else
			p.violate(RuleUnsupportedKey, sv.Name, kat)
		}
	}
	if !testSeen && !hc.Disable {
		p.fail(at, "healthcheck needs test or disable: true")
	}
	if hc.Disable {
		hc.Test = nil
	}
	sv.Healthcheck = hc
}

func (p *parser) restart(sv *Service, v any, at string) {
	s, ok := p.str(v, at)
	if !ok {
		return
	}
	switch {
	case s == "no" || s == "always" || s == "unless-stopped" || s == "on-failure":
		sv.Restart = s
	case strings.HasPrefix(s, "on-failure:"):
		n, err := strconv.Atoi(strings.TrimPrefix(s, "on-failure:"))
		if err != nil || n < 1 || n > 100 {
			p.fail(at, "on-failure:<n> with n from 1 to 100")
		}
		sv.Restart, sv.RestartMax = "on-failure", n
	default:
		p.fail(at, "restart must be no, always, on-failure[:n] or unless-stopped")
	}
}

func (p *parser) user(sv *Service, v any, at string) {
	s, ok := p.str(v, at)
	if !ok {
		return
	}
	m := userRe.FindStringSubmatch(s)
	if m == nil {
		p.fail(at, "user must be numeric: uid or uid:gid")
	}
	uid, _ := strconv.Atoi(m[1])
	if uid > 65535 {
		p.fail(at, "uid is at most 65535")
	}
	u := &User{UID: uid}
	if m[2] != "" {
		gid, _ := strconv.Atoi(m[2])
		if gid > 65535 {
			p.fail(at, "gid is at most 65535")
		}
		u.GID = &gid
	}
	sv.User = u
}

func (p *parser) serviceNetworks(sv *Service, v any, at string) {
	var names []string
	switch t := v.(type) {
	case []any:
		for i, e := range t {
			if s, ok := p.str(e, fmt.Sprintf("%s[%d]", at, i)); ok {
				names = append(names, s)
			}
		}
	case map[string]any:
		for _, n := range sortedKeys(t) {
			names = append(names, n)
			nat := at + "." + n
			m := p.mapping(t[n], nat)
			for _, k := range sortedKeys(m) {
				kat := nat + "." + k
				if k != "aliases" { // ipv4_address, ipv6_address, priority, link_local_ips, mac_address, driver_opts, ...
					p.violate(RuleNetworkOverride, sv.Name, kat)
					continue
				}
				for i, a := range p.list(m[k], kat) {
					aat := fmt.Sprintf("%s[%d]", kat, i)
					s, ok := p.str(a, aat)
					if !ok {
						continue
					}
					if !aliasRe.MatchString(s) {
						p.fail(aat, "aliases are DNS names: lower-case letters, digits and -")
					}
					sv.Aliases = append(sv.Aliases, s)
				}
			}
		}
	default:
		if !isNull(v) {
			p.fail(at, "networks must be a list or a mapping")
		}
	}
	if len(sv.Aliases) > MaxAliases {
		p.fail(at, "at most %d aliases per service", MaxAliases)
	}
	if len(names) > 1 {
		p.violate(RuleNetworkOverride, sv.Name, at) // one network per stack
		return
	}
	if len(names) == 1 {
		if !netNameRe.MatchString(names[0]) {
			p.fail(at, "invalid network name")
		}
		p.svcNet[sv.Name] = names[0]
	}
}

// deploy reads deploy.resources.limits and deploy.replicas; it returns the memory limit (0 = none).
func (p *parser) deploy(sv *Service, v any, at string) int64 {
	var mem int64
	m := p.mapping(v, at)
	for _, k := range sortedKeys(m) {
		kat := at + "." + k
		switch k {
		case "replicas":
			if s, ok := p.str(m[k], kat); ok {
				n, err := strconv.Atoi(s)
				if err != nil || n < 0 {
					p.fail(kat, "replicas must be a number")
				}
				if n != 1 {
					p.violate(RuleReplicas, sv.Name, kat)
				}
			}
		case "resources":
			r := p.mapping(m[k], kat)
			for _, rk := range sortedKeys(r) {
				rat := kat + "." + rk
				if rk != "limits" { // reservations and anything else
					p.violate(RuleUnsupportedKey, sv.Name, rat)
					continue
				}
				l := p.mapping(r[rk], rat)
				for _, lk := range sortedKeys(l) {
					lat := rat + "." + lk
					s, ok := p.str(l[lk], lat)
					if !ok {
						continue
					}
					switch lk {
					case "cpus":
						p.setCPUs(sv, s, lat)
					case "memory":
						mem = p.memory(s, lat)
					default: // pids, devices
						p.violate(RuleUnsupportedKey, sv.Name, lat)
					}
				}
			}
		default: // mode, placement, restart_policy, update_config, labels, ...
			p.violate(RuleUnsupportedKey, sv.Name, kat)
		}
	}
	return mem
}

func (p *parser) setCPUs(sv *Service, s, at string) {
	f, err := strconv.ParseFloat(strings.TrimSpace(s), 64)
	if err != nil || math.IsNaN(f) || f < MinCPUs || f > MaxCPUs {
		p.fail(at, "cpus must be 0.01 to 64")
	}
	if sv.CPUs != 0 && sv.CPUs != f {
		p.fail(at, "cpus and deploy.resources.limits.cpus differ")
	}
	sv.CPUs = f
}

// memory parses "512m", "1g", "1GiB", "1073741824" (binary units, as Docker).
func (p *parser) memory(s, at string) int64 {
	m := memRe.FindStringSubmatch(strings.TrimSpace(s))
	if m == nil {
		p.fail(at, "memory like 512m or 2g")
	}
	n, err := strconv.ParseInt(m[1], 10, 64)
	if err != nil {
		p.fail(at, "memory like 512m or 2g")
	}
	shift := map[string]uint{"": 0, "k": 10, "m": 20, "g": 30}[strings.ToLower(m[2])]
	if n > MaxMemoryBytes>>shift {
		p.fail(at, "memory is at most 256 GiB")
	}
	n <<= shift
	if n < MinMemoryBytes || n > MaxMemoryBytes {
		p.fail(at, "memory must be 16 MiB to 256 GiB")
	}
	return n
}

func (p *parser) topVolumes(m map[string]any) {
	for _, name := range sortedKeys(m) {
		at := "volumes." + name
		if !volNameRe.MatchString(name) {
			p.fail(at, "invalid volume name")
		}
		cfg := p.mapping(m[name], at)
		for _, k := range sortedKeys(cfg) {
			kat := at + "." + k
			switch k {
			case "labels":
				p.ignore(kat)
			case "driver_opts":
				opts := p.mapping(cfg[k], kat)
				if _, ok := opts["device"]; ok {
					p.violate(RuleNoHostMounts, "", kat+".device")
				} else {
					p.violate(RuleUnsupportedKey, "", kat)
				}
			default: // driver, external, name
				p.violate(RuleUnsupportedKey, "", kat)
			}
		}
		p.stack.Volumes = append(p.stack.Volumes, &Volume{Name: name, SizeGB: DefaultVolumeSizeGB})
	}
}

func (p *parser) topNetworks(m map[string]any) {
	if len(m) > 1 {
		p.violate(RuleNetworkOverride, "", "networks")
	}
	for _, name := range sortedKeys(m) {
		at := "networks." + name
		if !netNameRe.MatchString(name) {
			p.fail(at, "invalid network name")
		}
		for _, k := range sortedKeys(p.mapping(m[name], at)) {
			if k == "labels" {
				p.ignore(at + "." + k)
				continue
			}
			p.violate(RuleNetworkOverride, "", at+"."+k) // driver, ipam, external, internal, name, enable_ipv6, ...
		}
		if p.stack.Network == "" {
			p.stack.Network = name
		}
	}
}

func (p *parser) xOpenNexus(m map[string]any) {
	for _, k := range sortedKeys(m) {
		at := "x-opennexus." + k
		switch k {
		case "volumes":
			vols := p.mapping(m[k], at)
			for _, name := range sortedKeys(vols) {
				vat := at + "." + name
				vol := p.volume(name)
				if vol == nil {
					p.fail(vat, "no top-level volume %s", name)
				}
				cfg := p.mapping(vols[name], vat)
				for _, vk := range sortedKeys(cfg) {
					kat := vat + "." + vk
					if vk != "size" {
						p.violate(RuleUnsupportedKey, "", kat)
						continue
					}
					s, ok := p.str(cfg[vk], kat)
					if !ok {
						continue
					}
					sm := sizeRe.FindStringSubmatch(s)
					n := 0
					if sm != nil {
						n, _ = strconv.Atoi(sm[1])
					}
					if n < 1 || n > MaxVolumeSizeGB {
						p.fail(kat, "size like 10GiB (1 to %d)", MaxVolumeSizeGB)
					}
					vol.SizeGB, vol.SizeSet = n, true
				}
			}
		case "services":
			svcs := p.mapping(m[k], at)
			for _, name := range sortedKeys(svcs) {
				sat := at + "." + name
				sv := p.stack.Service(name)
				if sv == nil {
					p.fail(sat, "no service %s", name)
				}
				cfg := p.mapping(svcs[name], sat)
				for _, sk := range sortedKeys(cfg) {
					kat := sat + "." + sk
					switch sk {
					case "health":
						sv.Health = p.extHealth(p.mapping(cfg[sk], kat), sv, kat)
					case "web":
						wm := p.mapping(cfg[sk], kat)
						for _, wk := range sortedKeys(wm) {
							wat := kat + "." + wk
							if wk != "port" {
								p.violate(RuleUnsupportedKey, name, wat)
								continue
							}
							if s, ok := p.str(wm[wk], wat); ok {
								sv.WebPort = p.port(s, wat)
							}
						}
					default: // backup.dump is phase 4
						p.violate(RuleUnsupportedKey, name, kat)
					}
				}
			}
		default:
			p.violate(RuleUnsupportedKey, "", at)
		}
	}
}

func (p *parser) extHealth(m map[string]any, sv *Service, at string) *ExtHealth {
	h := &ExtHealth{}
	for _, k := range sortedKeys(m) {
		kat := at + "." + k
		s, ok := p.str(m[k], kat)
		if !ok {
			continue
		}
		switch k {
		case "http":
			if !httpPathRe.MatchString(s) {
				p.fail(kat, "http is a path starting with /")
			}
			h.HTTPPath = s
		case "port":
			h.Port = p.port(s, kat)
		case "tcp":
			h.TCP = p.port(s, kat)
		default:
			p.violate(RuleUnsupportedKey, sv.Name, kat)
		}
	}
	switch {
	case h.HTTPPath != "" && h.Port != 0 && h.TCP == 0:
	case h.TCP != 0 && h.HTTPPath == "" && h.Port == 0:
	default:
		p.fail(at, "health is {http: <path>, port: <n>} or {tcp: <n>}")
	}
	return h
}

func (p *parser) volume(name string) *Volume {
	for _, v := range p.stack.Volumes {
		if v.Name == name {
			return v
		}
	}
	return nil
}
