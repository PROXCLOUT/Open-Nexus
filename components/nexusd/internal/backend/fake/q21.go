package fake

import (
	"context"
	"sort"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// node.ports.set, inventory.collect and wp.clone of the simulation (memory only, nothing is opened or read).

// NodePortsSet stores the whole list (the arguments were validated by the pipeline) and returns it normalised.
func (b *Backend) NodePortsSet(_ context.Context, a ops.NodePortsSetArgs) (ops.NodePortsSetResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	b.ports = a.Normalize()
	return ops.NodePortsSetResult{Forwards: append([]ops.PortForward{}, b.ports...), AppliedAt: b.ts()}, nil
}

// PortForwards reports the last node.ports.set (tests).
func (b *Backend) PortForwards() []ops.PortForward {
	b.mu.Lock()
	defer b.mu.Unlock()
	return append([]ops.PortForward{}, b.ports...)
}

func q21Str(s string) *string { return &s }

// fakeDebs are the packages every simulated cell "has".
var fakeDebs = [][3]string{{"bash", "5.2.37-2", "bash"}, {"libc6", "2.41-12", "glibc"}, {"openssl", "3.5.1-1", "openssl"}}

// InventoryCollect lists a few simulated Debian packages and the components of the simulated WordPress sites.
func (b *Backend) InventoryCollect(_ context.Context, a ops.InventoryCollectArgs) (ops.InventoryCollectResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	res := ops.InventoryCollectResult{CollectedAt: b.ts(), Components: []ops.InventoryComponent{}, SBOMRefs: []ops.InventorySBOMRef{}}
	if a.Scope == "node" {
		return res, nil // the host image is immutable: its packages come from its SBOM, not from a package manager
	}
	if a.Scope == "cell" {
		if _, err := b.cell(a.Cell); err != nil {
			return res, err
		}
	}
	if a.Has("apt") {
		for _, d := range fakeDebs {
			res.Components = append(res.Components, ops.InventoryComponent{
				Ecosystem: "debian", Name: d[0], Version: d[1], Purl: "pkg:deb/debian/" + d[0] + "@" + d[1] + "?distro=debian-13",
				Source: "apt", DebianRelease: q21Str("trixie"), SourcePackage: q21Str(d[2]),
			})
		}
	}
	if a.Scope == "platform_cell" && a.Has("sbom") {
		res.SBOMRefs = append(res.SBOMRefs, ops.InventorySBOMRef{Kind: "image", Digest: "sha256:" + strings.Repeat("0", 64)})
	}
	if a.Scope == "cell" && a.Has("wordpress") {
		var keys []string
		for k := range b.wp {
			if strings.HasPrefix(k, a.Cell+"|") {
				keys = append(keys, k)
			}
		}
		sort.Strings(keys)
		for _, k := range keys {
			s, path := b.wp[k], strings.SplitN(k, "|", 3)[2]
			add := func(name, version string) {
				res.Components = append(res.Components, ops.InventoryComponent{
					Ecosystem: "wordpress", Name: name, Version: version, Purl: "pkg:generic/wordpress-" + name + "@" + version, Source: "wp", Path: q21Str(path),
				})
			}
			add("core", s.Version)
			for _, slug := range sortedKeys(s.Plugins) {
				add("plugin/"+slug, s.Plugins[slug].Version)
			}
			for _, slug := range sortedKeys(s.Themes) {
				add("theme/"+slug, s.Themes[slug].Version)
			}
		}
	}
	return res, nil
}

// WpClone rewrites the site address of the copy, discourages indexing and blocks mail as asked.
func (b *Backend) WpClone(_ context.Context, a ops.WpCloneArgs) (ops.WpCloneResult, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	s, err := b.wpSite(a.WpBase)
	if err != nil {
		return ops.WpCloneResult{}, err
	}
	res := ops.WpCloneResult{Options: ops.WpCloneOptions{BlogPublic: 1, Mail: "enabled"}}
	if s.SiteURL != a.TargetURL {
		for _, n := range s.Rows {
			res.SearchReplaced += n
		}
		s.SiteURL = a.TargetURL
		for t := range s.Rows {
			s.Rows[t] = 0
		}
	}
	if a.DiscourageIndexing {
		s.NoIndex = true
	}
	if a.DisableMail {
		s.MailOff = true
	}
	if s.NoIndex {
		res.Options.BlogPublic = 0
	}
	if s.MailOff {
		res.Options.Mail = "disabled"
	}
	return res, nil
}
