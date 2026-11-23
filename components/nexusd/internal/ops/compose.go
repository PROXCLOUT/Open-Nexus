package ops

import (
	"fmt"
	"path"
	"sort"
	"strconv"
	"strings"
)

// Compose rule ids (contracts/security-rules.md). nexusd enforces them
// itself, independent of the control plane.
const (
	RuleNoPrivileged  = "compose.no_privileged"
	RuleNoHostNetwork = "compose.no_host_network"
	RuleNoHostMounts  = "compose.no_host_mounts"
	RuleNoAddedCaps   = "compose.no_added_caps"
	RuleNoPublicDB    = "compose.no_public_db_ports"
)

// ComposeRules lists all compose rule ids.
var ComposeRules = []string{RuleNoPrivileged, RuleNoHostNetwork, RuleNoHostMounts, RuleNoAddedCaps, RuleNoPublicDB}

// MaxComposeSpec is the size limit of compose.check specs.
const MaxComposeSpec = 256 << 10

// ValidRuleIDs checks a list of exception rule ids.
func ValidRuleIDs(ids []string) error {
	if len(ids) > len(ComposeRules) {
		return invalid("too many policy exceptions")
	}
	for _, id := range ids {
		found := false
		for _, r := range ComposeRules {
			found = found || r == id
		}
		if !found {
			return invalid("unknown rule id in exceptions")
		}
	}
	return nil
}

// Violation is one finding of compose.check.
type Violation struct {
	Rule    string `json:"rule"`
	Service string `json:"service"`
	Path    string `json:"path"`
}

// ComposeCheckResult is the result of compose.check.
type ComposeCheckResult struct {
	OK         bool        `json:"ok"`
	Violations []Violation `json:"violations"`
}

// ComposeCheckArgs are the arguments of compose.check.
type ComposeCheckArgs struct {
	Spec       string   `json:"spec"`
	Exceptions []string `json:"exceptions"`
}

// Validate checks size and exception ids.
func (a ComposeCheckArgs) Validate() error {
	if a.Spec == "" || len(a.Spec) > MaxComposeSpec {
		return invalid("spec must be 1 byte to 256 KiB")
	}
	return ValidRuleIDs(a.Exceptions)
}

// dbPorts are well-known database ports that must not be published.
var dbPorts = map[int]bool{
	3306: true, 33060: true, 5432: true, 6379: true, 27017: true, 27018: true, 1433: true, 1521: true,
	9042: true, 11211: true, 5984: true, 9200: true, 26257: true, 8529: true,
}

// CheckCompose parses a Compose file and applies the five fixed rules.
// Unparseable input is an error (args.invalid), never "no violation".
func CheckCompose(spec string, exceptions []string) (ComposeCheckResult, error) {
	root, err := parseYAML(spec)
	if err != nil {
		return ComposeCheckResult{}, invalid("compose spec not readable: %v", err)
	}
	top, ok := root.(map[string]any)
	if !ok {
		return ComposeCheckResult{}, invalid("compose spec must be a mapping")
	}
	skip := map[string]bool{}
	for _, e := range exceptions {
		skip[e] = true
	}
	res := ComposeCheckResult{Violations: []Violation{}}
	add := func(rule, svc, p string) {
		if !skip[rule] {
			res.Violations = append(res.Violations, Violation{Rule: rule, Service: svc, Path: p})
		}
	}
	services, _ := top["services"].(map[string]any)
	names := make([]string, 0, len(services))
	for n := range services {
		names = append(names, n)
	}
	sort.Strings(names)
	for _, n := range names {
		cfg, ok := services[n].(map[string]any)
		if !ok {
			return ComposeCheckResult{}, invalid("compose service %q must be a mapping", n)
		}
		base := "services." + n
		if truthy(cfg["privileged"]) {
			add(RuleNoPrivileged, n, base+".privileged")
		}
		if s, _ := cfg["network_mode"].(string); strings.EqualFold(strings.TrimSpace(s), "host") {
			add(RuleNoHostNetwork, n, base+".network_mode")
		}
		if hasEntries(cfg["cap_add"]) {
			add(RuleNoAddedCaps, n, base+".cap_add")
		}
		for i, v := range asList(cfg["volumes"]) {
			if hostMount(v) {
				add(RuleNoHostMounts, n, fmt.Sprintf("%s.volumes[%d]", base, i))
			}
		}
		for i, v := range asList(cfg["devices"]) {
			if s, ok := v.(string); ok && strings.HasPrefix(strings.SplitN(s, ":", 2)[0], "/") {
				add(RuleNoHostMounts, n, fmt.Sprintf("%s.devices[%d]", base, i))
			}
		}
		for i, v := range asList(cfg["ports"]) {
			if publishesDB(v) {
				add(RuleNoPublicDB, n, fmt.Sprintf("%s.ports[%d]", base, i))
			}
		}
	}
	// Named volumes that are bind mounts in disguise.
	if vols, ok := top["volumes"].(map[string]any); ok {
		vn := make([]string, 0, len(vols))
		for n := range vols {
			vn = append(vn, n)
		}
		sort.Strings(vn)
		for _, n := range vn {
			v, _ := vols[n].(map[string]any)
			opts, _ := v["driver_opts"].(map[string]any)
			if dev, _ := opts["device"].(string); dev != "" && outsideProject(dev) {
				add(RuleNoHostMounts, "", "volumes."+n+".driver_opts.device")
			}
		}
	}
	res.OK = len(res.Violations) == 0
	return res, nil
}

func truthy(v any) bool {
	s, ok := v.(string)
	if !ok {
		return false
	}
	switch strings.ToLower(strings.TrimSpace(s)) {
	case "true", "yes", "on", "y", "1":
		return true
	}
	return false
}

func hasEntries(v any) bool {
	switch t := v.(type) {
	case []any:
		return len(t) > 0
	case string:
		return strings.TrimSpace(t) != ""
	case map[string]any:
		return len(t) > 0
	}
	return false
}

func asList(v any) []any {
	switch t := v.(type) {
	case []any:
		return t
	case string:
		if t != "" {
			return []any{t}
		}
	}
	return nil
}

// outsideProject reports whether a bind source leaves the project directory:
// absolute paths, home, variables (unknown at check time) and ".." escapes.
func outsideProject(src string) bool {
	if src == "" {
		return false
	}
	if src[0] == '/' || src[0] == '~' || strings.Contains(src, "$") || strings.Contains(src, "\\") {
		return true
	}
	c := path.Clean(src)
	return c == ".." || strings.HasPrefix(c, "../")
}

// isBindSource tells a bind source from a named volume.
func isBindSource(src string) bool {
	return strings.ContainsAny(src, "/~$\\") || src == "." || src == ".."
}

func hostMount(v any) bool {
	switch t := v.(type) {
	case string:
		parts := strings.Split(t, ":")
		if len(parts) < 2 {
			return false // anonymous volume
		}
		src := parts[0]
		return isBindSource(src) && outsideProject(src)
	case map[string]any:
		typ, _ := t["type"].(string)
		src, _ := t["source"].(string)
		if typ == "volume" || typ == "tmpfs" || typ == "npipe" && src == "" {
			return false
		}
		if typ == "bind" || isBindSource(src) {
			return outsideProject(src) || src == ""
		}
	}
	return false
}

func publishesDB(v any) bool {
	switch t := v.(type) {
	case string:
		s := strings.TrimSpace(t)
		if i := strings.IndexByte(s, '/'); i >= 0 {
			s = s[:i] // protocol suffix
		}
		// the last one or two ":"-separated parts are [host-port:]container-port
		parts := strings.Split(s, ":")
		for k := 1; k <= 2 && k <= len(parts); k++ {
			if portSpecHasDB(parts[len(parts)-k]) {
				return true
			}
		}
	case map[string]any:
		for _, key := range []string{"target", "published"} {
			if s, ok := t[key].(string); ok && portSpecHasDB(s) {
				return true
			}
		}
	}
	return false
}

// portSpecHasDB handles "3306" and "3300-3310".
func portSpecHasDB(s string) bool {
	lo, hi, found := strings.Cut(strings.TrimSpace(s), "-")
	a, err := strconv.Atoi(lo)
	if err != nil {
		return false
	}
	b := a
	if found {
		if b, err = strconv.Atoi(hi); err != nil {
			return false
		}
	}
	if b < a || b-a > 65535 {
		return true // malformed range: fail closed
	}
	for p := range dbPorts {
		if p >= a && p <= b {
			return true
		}
	}
	return false
}
