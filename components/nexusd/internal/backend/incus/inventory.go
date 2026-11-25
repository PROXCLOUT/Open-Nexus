package incus

import (
	"context"
	"encoding/json"
	"fmt"
	"net/url"
	"sort"
	"strings"
	"time"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// inventory.collect on Incus: read only; names, versions and file paths, never contents. NOT TESTED ON A REAL HOST (the
// Incus mock only).
//
//   - apt:      dpkg-query with the fixed argument vector of the contract, run in the cell (no shell).
//   - npm and composer: package-lock.json and composer.lock below the service directories are found with a fixed `find`
//     vector, read through the Incus file API (at most lockFileLimit bytes each) and parsed here; no npm or composer
//     process runs. yarn.lock and pnpm-lock.yaml are not read yet.
//   - wordpress: wp.inventory (WP-CLI read calls) per service.
//   - sbom:     the image digest of a platform cell (no SBOM documents are stored on a node yet).
//   - scope node: the immutable host image has no package manager; its packages belong to the image SBOM, so the node
//     answers an empty list.

const (
	lockFileLimit = 8 << 20 // bytes of one lock file
	maxLockFiles  = 50
)

var dpkgQuery = []string{"/usr/bin/dpkg-query", "-W", `-f=${Package}\t${Version}\t${source:Package}\t${source:Version}\n`}

// InventoryCollect gathers the components of a cell or platform cell.
func (b *Backend) InventoryCollect(ctx context.Context, a ops.InventoryCollectArgs) (ops.InventoryCollectResult, error) {
	res := ops.InventoryCollectResult{CollectedAt: time.Now().UTC().Format(time.RFC3339), Components: []ops.InventoryComponent{}, SBOMRefs: []ops.InventorySBOMRef{}}
	if a.Scope == "node" {
		return res, nil
	}
	var in instance
	var err error
	if a.Scope == "cell" {
		in, err = b.runningCell(ctx, a.Cell)
	} else {
		if in, err = b.instance(ctx, "p-"+a.Role); err == nil && in.Status != "Running" {
			err = ops.Errorf(ops.CodeBackend, "platform cell p-%s is not running", a.Role)
		}
	}
	if err != nil {
		return res, err
	}
	var comps []ops.InventoryComponent
	if a.Has("apt") {
		debs, err := b.invDebs(ctx, in.Name)
		if err != nil {
			return res, err
		}
		comps = append(comps, debs...)
	}
	if a.Scope == "cell" {
		svcs := serviceNames(in)
		if a.Has("npm") || a.Has("composer") {
			locks, truncated := b.invLocks(ctx, in, svcs, a)
			comps = append(comps, locks...)
			res.Truncated = res.Truncated || truncated
		}
		if a.Has("wordpress") {
			comps = append(comps, b.invWordpress(ctx, in.Name, svcs)...)
		}
	}
	if a.Scope == "platform_cell" && a.Has("sbom") && in.Config[keyPlatDigest] != "" {
		res.SBOMRefs = append(res.SBOMRefs, ops.InventorySBOMRef{Kind: "image", Digest: in.Config[keyPlatDigest]})
	}
	sort.SliceStable(comps, func(i, j int) bool {
		x, y := comps[i], comps[j]
		if x.Ecosystem != y.Ecosystem {
			return x.Ecosystem < y.Ecosystem
		}
		if x.Name != y.Name {
			return x.Name < y.Name
		}
		if x.Version != y.Version {
			return x.Version < y.Version
		}
		return deref(x.Path) < deref(y.Path)
	})
	if len(comps) > ops.MaxInventoryComponents {
		comps, res.Truncated = comps[:ops.MaxInventoryComponents], true
	}
	res.Components = append(res.Components, comps...)
	return res, nil
}

func deref(s *string) string {
	if s == nil {
		return ""
	}
	return *s
}

func serviceNames(in instance) []string {
	var out []string
	for k := range in.Config {
		if s, ok := strings.CutPrefix(k, keySvcPre); ok && ops.ValidService(s) == nil {
			out = append(out, s)
		}
	}
	sort.Strings(out)
	return out
}

// purlEscape percent-encodes everything except the unreserved characters of RFC 3986 (as the purl spec asks).
func purlEscape(s string) string {
	var sb strings.Builder
	for i := 0; i < len(s); i++ {
		c := s[i]
		if c >= 'a' && c <= 'z' || c >= 'A' && c <= 'Z' || c >= '0' && c <= '9' || c == '.' || c == '-' || c == '_' || c == '~' {
			sb.WriteByte(c)
		} else {
			fmt.Fprintf(&sb, "%%%02X", c)
		}
	}
	return sb.String()
}

// purl builds pkg:<typ>/<namespace segments>/<name>@<version>.
func purl(typ, version string, segs ...string) string {
	for i, s := range segs {
		segs[i] = purlEscape(s)
	}
	return "pkg:" + typ + "/" + strings.Join(segs, "/") + "@" + purlEscape(version)
}

// invRelease reads VERSION_CODENAME and VERSION_ID of the cell (file API, no process).
func (b *Backend) invRelease(ctx context.Context, cell string) (codename, id string) {
	data, err := b.readFile(ctx, cell, "/etc/os-release")
	if err != nil {
		return "", ""
	}
	for _, l := range strings.Split(string(data), "\n") {
		k, v, ok := strings.Cut(l, "=")
		v = strings.Trim(strings.TrimSpace(v), `"`)
		switch {
		case ok && k == "VERSION_CODENAME":
			codename = v
		case ok && k == "VERSION_ID":
			id = v
		}
	}
	return
}

func (b *Backend) invDebs(ctx context.Context, cell string) ([]ops.InventoryComponent, error) {
	r, err := b.run(ctx, cell, dpkgQuery, execOpts{})
	if err != nil {
		return nil, ops.Errorf(ops.CodeBackend, "dpkg-query failed in %s", cell)
	}
	codename, id := b.invRelease(ctx, cell)
	var rel *string
	if codename != "" {
		rel = &codename
	}
	var out []ops.InventoryComponent
	for _, line := range strings.Split(string(r.Stdout), "\n") {
		f := strings.Split(line, "\t")
		if len(f) != 4 || f[0] == "" || f[1] == "" {
			continue // removed packages with leftover configuration have no version
		}
		c := ops.InventoryComponent{Ecosystem: "debian", Name: f[0], Version: f[1], Source: "apt", DebianRelease: rel}
		c.Purl = purl("deb", f[1], "debian", f[0])
		if id != "" {
			c.Purl += "?distro=debian-" + purlEscape(id)
		}
		if f[2] != "" {
			sp := f[2]
			c.SourcePackage = &sp
		}
		out = append(out, c)
	}
	return out, nil
}

// invLocks finds and parses the lock files of the services.
func (b *Backend) invLocks(ctx context.Context, in instance, svcs []string, a ops.InventoryCollectArgs) ([]ops.InventoryComponent, bool) {
	var out []ops.InventoryComponent
	truncated := false
	seenRoot := map[string]bool{}
	files := 0
	for _, svc := range svcs {
		m, ok := b.meta(in, svc)
		if !ok {
			continue
		}
		root := projectRoot + "/.releases/" + svc + "/current"
		if m.Kind == "website" {
			root = projectRoot + "/www"
		}
		real, err := b.realpath(ctx, in.Name, root)
		if err != nil || (real != projectRoot && !strings.HasPrefix(real, projectRoot+"/")) || ops.ValidWpPath(real) != nil || seenRoot[real] {
			continue
		}
		seenRoot[real] = true
		r, err := b.exec(ctx, in.Name, []string{"/usr/bin/find", real, "-maxdepth", "4", "(", "-name", "package-lock.json", "-o", "-name", "composer.lock", ")",
			"-type", "f", "-not", "-path", "*/node_modules/*", "-not", "-path", "*/vendor/*", "-print"}, execOpts{User: projectUID, Group: projectUID})
		if err != nil || r.Code != 0 {
			continue
		}
		paths := strings.Split(strings.TrimSpace(string(r.Stdout)), "\n")
		sort.Strings(paths)
		for _, p := range paths {
			if files >= maxLockFiles {
				truncated = true
				break
			}
			if !strings.HasPrefix(p, real+"/") || ops.ValidWpPath(p) != nil {
				continue
			}
			base := p[strings.LastIndex(p, "/")+1:]
			if base == "package-lock.json" && !a.Has("npm") || base == "composer.lock" && !a.Has("composer") {
				continue
			}
			files++
			data, err := b.getRaw(ctx, "/1.0/instances/"+url.PathEscape(in.Name)+"/files?path="+url.QueryEscape(p), lockFileLimit)
			if err != nil {
				truncated = truncated || strings.Contains(err.Error(), "more than")
				continue
			}
			path := p
			if base == "package-lock.json" {
				for _, nv := range parseNpmLock(data) {
					out = append(out, ops.InventoryComponent{Ecosystem: "npm", Name: nv[0], Version: nv[1], Purl: purl("npm", nv[1], strings.Split(nv[0], "/")...), Source: "npm_lock", Path: &path})
				}
			} else {
				for _, nv := range parseComposerLock(data) {
					out = append(out, ops.InventoryComponent{Ecosystem: "packagist", Name: nv[0], Version: nv[1], Purl: purl("composer", nv[1], strings.Split(nv[0], "/")...), Source: "composer_lock", Path: &path})
				}
			}
		}
	}
	return out, truncated
}

// parseNpmLock reads lockfileVersion 1 (dependencies) and 2/3 (packages); invalid input yields nothing.
func parseNpmLock(data []byte) [][2]string {
	var lock struct {
		Packages map[string]struct {
			Name    string `json:"name"`
			Version string `json:"version"`
			Link    bool   `json:"link"`
		} `json:"packages"`
		Dependencies map[string]npmDep `json:"dependencies"`
	}
	if json.Unmarshal(data, &lock) != nil {
		return nil
	}
	seen := map[[2]string]bool{}
	var out [][2]string
	add := func(name, version string) {
		k := [2]string{name, version}
		if name != "" && version != "" && !seen[k] {
			seen[k] = true
			out = append(out, k)
		}
	}
	for key, p := range lock.Packages {
		if key == "" || p.Link {
			continue
		}
		name := p.Name
		if i := strings.LastIndex(key, "node_modules/"); name == "" && i >= 0 {
			name = key[i+len("node_modules/"):]
		}
		add(name, p.Version)
	}
	var walk func(m map[string]npmDep, depth int)
	walk = func(m map[string]npmDep, depth int) {
		if depth > 32 {
			return
		}
		for name, d := range m {
			add(name, d.Version)
			walk(d.Dependencies, depth+1)
		}
	}
	walk(lock.Dependencies, 0)
	sort.Slice(out, func(i, j int) bool {
		if out[i][0] != out[j][0] {
			return out[i][0] < out[j][0]
		}
		return out[i][1] < out[j][1]
	})
	return out
}

type npmDep struct {
	Version      string            `json:"version"`
	Dependencies map[string]npmDep `json:"dependencies"`
}

// parseComposerLock reads packages and packages-dev; a leading "v" of a version is dropped (Packagist advisories use
// the bare number).
func parseComposerLock(data []byte) [][2]string {
	type pkg struct {
		Name    string `json:"name"`
		Version string `json:"version"`
	}
	var lock struct {
		Packages    []pkg `json:"packages"`
		PackagesDev []pkg `json:"packages-dev"`
	}
	if json.Unmarshal(data, &lock) != nil {
		return nil
	}
	var out [][2]string
	for _, p := range append(lock.Packages, lock.PackagesDev...) {
		v := p.Version
		if len(v) > 1 && v[0] == 'v' && v[1] >= '0' && v[1] <= '9' {
			v = v[1:]
		}
		if p.Name != "" && v != "" {
			out = append(out, [2]string{p.Name, v})
		}
	}
	return out
}

// invWordpress lists core, plugins and themes of every WordPress of the cell (a service without one is skipped).
func (b *Backend) invWordpress(ctx context.Context, cell string, svcs []string) []ops.InventoryComponent {
	var out []ops.InventoryComponent
	for _, svc := range svcs {
		inv, err := b.WpInventory(ctx, ops.WpInventoryArgs{Cell: cell, Service: svc})
		if err != nil {
			continue
		}
		for _, w := range inv.Installs {
			path := w.Path
			add := func(name, version string) {
				out = append(out, ops.InventoryComponent{Ecosystem: "wordpress", Name: name, Version: version,
					Purl: "pkg:generic/wordpress-" + strings.ReplaceAll(purlEscape(name), "%2F", "/") + "@" + purlEscape(version), Source: "wp", Path: &path})
			}
			add("core", w.Version)
			for _, p := range w.Plugins {
				add("plugin/"+p.Slug, p.Version)
			}
			for _, t := range w.Themes {
				add("theme/"+t.Slug, t.Version)
			}
		}
	}
	return out
}
