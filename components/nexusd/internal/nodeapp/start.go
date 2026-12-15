package nodeapp

import (
	"encoding/json"
	"fmt"
	"path"
	"regexp"
	"sort"
	"strconv"
	"strings"
)

// Offered majors of Node.js: "20" is the Debian package of the cell, the others come from the pinned nodejs.org release table
// (ops.NodeToolsReleases, checked by the backend).
const (
	DebianMajor    = "20"
	DefaultVersion = DebianMajor
)

// Detection is the result of the start command detection.
type Detection struct {
	Start      []string `json:"start"`      // nil if nothing (or more than one candidate) was found
	Source     string   `json:"source"`     // packageStart | packageMain | wellKnown | distServer | none | ambiguous
	Candidates []string `json:"candidates"` // files that could be the entry, sorted
	// NodeHint is the lowest offered Node.js major that satisfies engines.node of package.json ("" if none is given).
	NodeHint        string `json:"nodeHint"`
	HasPackageJSON  bool   `json:"hasPackageJson"`
	HasDependencies bool   `json:"hasDependencies"`
}

var entryNames = []string{"server.mjs", "server.js", "index.mjs", "index.js", "main.mjs", "main.js", "app.mjs", "app.js"}
var entryDirs = []string{"", "dist/", "build/", "apps/server/dist/", "server/dist/", "packages/server/dist/"}
var distServer = []string{"server.mjs", "server.js", "server.cjs"}

func isScript(p string) bool {
	switch path.Ext(p) {
	case ".js", ".mjs", ".cjs":
		return true
	}
	return false
}

// Detect finds the start command of an unpacked release. files are the relative paths of its regular files; pkg is the
// content of package.json (nil if absent). The order is fixed (documented in the handbook):
//  1. package.json scripts.start  -> npm start
//  2. package.json main (or exports as a string / ".") pointing to an existing .js/.mjs/.cjs file -> node <file>
//  3. well-known entry files: server, index, main, app (.mjs before .js) at the root, then dist/, build/, apps/server/dist/,
//     server/dist/, packages/server/dist/ (directory first, then the name)
//  4. exactly one file matching **\/dist/server.{mjs,js,cjs} (at most 4 directories deep, never in node_modules)
//  5. otherwise nothing: Start is nil and Candidates lists what could be meant.
func Detect(files []string, pkg []byte) Detection {
	set := map[string]bool{}
	for _, f := range files {
		set[Clean(f)] = true
	}
	d := Detection{Source: "none"}
	var p struct {
		Main         string            `json:"main"`
		Exports      json.RawMessage   `json:"exports"`
		Scripts      map[string]string `json:"scripts"`
		Dependencies map[string]any    `json:"dependencies"`
		Engines      map[string]string `json:"engines"`
	}
	if pkg != nil {
		if json.Unmarshal(pkg, &p) == nil {
			d.HasPackageJSON = true
		}
		d.HasDependencies = len(p.Dependencies) > 0
		d.NodeHint = NodeHint(p.Engines["node"])
	}
	d.Candidates = candidates(set)
	if d.HasPackageJSON && strings.TrimSpace(p.Scripts["start"]) != "" {
		d.Start, d.Source = []string{"npm", "start"}, "packageStart"
		return d
	}
	if d.HasPackageJSON {
		for _, m := range mainCandidates(p.Main, p.Exports) {
			if c := Clean(strings.TrimPrefix(m, "./")); c != "" && isScript(c) && set[c] {
				d.Start, d.Source = []string{"node", c}, "packageMain"
				return d
			}
		}
	}
	for _, dir := range entryDirs {
		for _, n := range entryNames {
			if set[dir+n] {
				d.Start, d.Source = []string{"node", dir + n}, "wellKnown"
				return d
			}
		}
	}
	var dist []string
	for f := range set {
		if distServerMatch(f) {
			dist = append(dist, f)
		}
	}
	sort.Strings(dist)
	if len(dist) == 1 {
		d.Start, d.Source = []string{"node", dist[0]}, "distServer"
		return d
	}
	if len(dist) > 1 {
		d.Source = "ambiguous"
	}
	return d
}

func distServerMatch(f string) bool {
	segs := strings.Split(f, "/")
	if len(segs) < 2 || len(segs) > 5 || segs[len(segs)-2] != "dist" {
		return false
	}
	for _, s := range segs[:len(segs)-1] {
		if s == "node_modules" {
			return false
		}
	}
	for _, n := range distServer {
		if segs[len(segs)-1] == n {
			return true
		}
	}
	return false
}

func mainCandidates(main string, exports json.RawMessage) []string {
	var out []string
	if main != "" {
		out = append(out, main)
	}
	var s string
	if json.Unmarshal(exports, &s) == nil && s != "" {
		out = append(out, s)
	}
	var m map[string]json.RawMessage
	if json.Unmarshal(exports, &m) == nil {
		if json.Unmarshal(m["."], &s) == nil && s != "" {
			out = append(out, s)
		}
	}
	return out
}

func candidates(set map[string]bool) []string {
	var out []string
	for f := range set {
		segs := strings.Split(f, "/")
		if len(segs) > 5 {
			continue
		}
		skip := false
		for _, s := range segs[:len(segs)-1] {
			if s == "node_modules" {
				skip = true
			}
		}
		if skip || !isScript(f) {
			continue
		}
		base := segs[len(segs)-1]
		known := false
		for _, n := range entryNames {
			known = known || n == base
		}
		if known || distServerMatch(f) {
			out = append(out, f)
		}
	}
	sort.Strings(out)
	if len(out) > 20 {
		out = out[:20]
	}
	return out
}

var (
	startArg   = regexp.MustCompile(`^[A-Za-z0-9._:/@=,+-]{1,200}$`)
	semverTok  = regexp.MustCompile(`^(>=|<=|>|<|\^|~|=)?v?([0-9]+)(\.[0-9xX*]+)*$`)
	nodeBadFlg = map[string]bool{"-e": true, "--eval": true, "-p": true, "--print": true, "-i": true, "--interactive": true}
)

// ValidateStart checks a start command: an argument list (never a shell line), the program node, npm or npx, plain
// arguments only, and for node a script path that stays inside the release. The file's existence is checked by the caller.
func ValidateStart(argv []string) error {
	if len(argv) == 0 || len(argv) > 32 {
		return fmt.Errorf("the start command needs 1 to 32 words")
	}
	switch argv[0] {
	case "node", "npm", "npx":
	default:
		return fmt.Errorf("the start command must begin with node, npm or npx")
	}
	for _, a := range argv {
		if !startArg.MatchString(a) {
			return fmt.Errorf("the start command contains a character that is not allowed (no quotes, no shell operators)")
		}
	}
	if argv[0] != "node" {
		return nil
	}
	if s := StartScript(argv); s != "" {
		if strings.HasPrefix(s, "/") || strings.HasPrefix(s, "-") {
			return fmt.Errorf("the start script must be a relative path inside the app")
		}
		for _, seg := range strings.Split(s, "/") {
			if seg == ".." {
				return fmt.Errorf("the start script must stay inside the app")
			}
		}
		return nil
	}
	return fmt.Errorf("node needs a script file to start")
}

// StartScript returns the script path of a node command ("" if none).
func StartScript(argv []string) string {
	if len(argv) == 0 || argv[0] != "node" {
		return ""
	}
	for _, a := range argv[1:] {
		if nodeBadFlg[a] {
			return ""
		}
		if !strings.HasPrefix(a, "-") {
			return a
		}
	}
	return ""
}

// NodeHint maps an engines.node range to the lowest offered major (20, 22, 24) that satisfies it; "" if it cannot be read.
func NodeHint(rng string) string {
	rng = strings.TrimSpace(rng)
	if rng == "" {
		return ""
	}
	for _, major := range []int{20, 22, 24} {
		for _, alt := range strings.Split(rng, "||") {
			if satisfies(major, alt) {
				return strconv.Itoa(major)
			}
		}
	}
	return ""
}

func satisfies(major int, alt string) bool {
	toks := strings.Fields(strings.ReplaceAll(alt, ",", " "))
	if len(toks) == 0 {
		return false
	}
	for _, t := range toks {
		m := semverTok.FindStringSubmatch(t)
		if m == nil {
			return false // ranges like "1 - 2" are not interpreted
		}
		n, _ := strconv.Atoi(m[2])
		ok := false
		switch m[1] {
		case ">=":
			ok = major >= n
		case ">":
			ok = major > n
		case "<=":
			ok = major <= n
		case "<":
			ok = major < n
		default:
			ok = major == n
		}
		if !ok {
			return false
		}
	}
	return true
}

// StackRoot is the project directory of the cell; a stack app's code lives below it (built by the install script of the template).
const StackRoot = "/srv/project"

var stackScriptPath = regexp.MustCompile(`^/srv/project/[A-Za-z0-9._/-]{1,200}\.sh$`)

// ValidateStackStart checks the start command of an app of a store stack (code built in the cell by the template's own script).
// Besides the commands ValidateStart accepts it allows exactly one more form: `sh <absolute script under /srv/project>`. No option
// (so no -c), no second word, no ".." and no "//": the shell only ever runs a file inside the project directory, which the
// project user owns anyway (the same user runs the app). The existence of the file is checked by the backend.
func ValidateStackStart(argv []string) error {
	if len(argv) > 0 && argv[0] == "sh" {
		if len(argv) != 2 {
			return fmt.Errorf("sh takes exactly one script path")
		}
		p := argv[1]
		if !stackScriptPath.MatchString(p) || strings.Contains(p, "..") || strings.Contains(p, "//") {
			return fmt.Errorf("the script must be an absolute .sh path below %s", StackRoot)
		}
		return nil
	}
	return ValidateStart(argv)
}
