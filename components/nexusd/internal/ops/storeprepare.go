package ops

import "sort"

// StorePrepare is what nexusd sets up in the cell BEFORE a store script runs (ADR-0015, ADR-0018 addendum "Stack mit App"):
// the Node.js release the template builds with and Debian packages from a fixed platform allowlist. Both happen as root of the
// cell in the provisioning phase (like ensureBase and the runtime packages), never inside the script: a template script runs as
// the unprivileged project user and cannot install anything. The caller sends names, nexusd checks them against the tables here.
type StorePrepare struct {
	// Node is a major of NodeToolsReleases ("22", "24"); empty = none. "20" is the Debian package and needs no preparation.
	Node string `json:"node,omitempty"`
	// SystemPackages are Debian package names, each of them on SystemPackageAllowlist.
	SystemPackages []string `json:"systemPackages,omitempty"`
}

// CodeSystemPackageForbidden: a system package is not on the platform allowlist (400).
const CodeSystemPackageForbidden = "runtime.package_forbidden"

// MaxStoreSystemPackages bounds the list (the allowlist itself is shorter).
const MaxStoreSystemPackages = 32

// SystemPackageAllowlist is the reviewed list of Debian 13 (trixie) packages a store item may ask for. Every entry has a reason;
// adding one is a code change with review, never an operator or template setting. Package names are exact (no globs, no versions).
//
// Playwright Chromium (`playwright install-deps chromium` on Debian 13, t64 transition names): the libraries the downloaded
// Chromium links against plus two font packages so that rendered pages and screenshots show text and emoji.
var SystemPackageAllowlist = map[string]string{
	"libnss3":                "chromium: TLS and certificates (NSS)",
	"libnspr4":               "chromium: NSS runtime",
	"libatk1.0-0t64":         "chromium: accessibility toolkit",
	"libatk-bridge2.0-0t64":  "chromium: accessibility bridge",
	"libcups2t64":            "chromium: printing client library",
	"libdrm2":                "chromium: direct rendering",
	"libxkbcommon0":          "chromium: keyboard handling",
	"libxcomposite1":         "chromium: X11 compositing",
	"libxdamage1":            "chromium: X11 damage",
	"libxfixes3":             "chromium: X11 fixes",
	"libxrandr2":             "chromium: X11 RandR",
	"libgbm1":                "chromium: graphics buffers",
	"libpango-1.0-0":         "chromium: text layout",
	"libcairo2":              "chromium: 2D graphics",
	"libasound2t64":          "chromium: audio (ALSA)",
	"libatspi2.0-0t64":       "chromium: accessibility (AT-SPI)",
	"fonts-liberation":       "chromium: metric-compatible fonts",
	"fonts-noto-color-emoji": "chromium: emoji in screenshots",
}

// SystemPackageNames lists the allowlist, sorted.
func SystemPackageNames() []string {
	out := make([]string, 0, len(SystemPackageAllowlist))
	for k := range SystemPackageAllowlist {
		out = append(out, k)
	}
	sort.Strings(out)
	return out
}

// Validate checks the node major and every package against the allowlist; duplicates are refused.
func (p StorePrepare) Validate() error {
	if p.Node != "" {
		if _, ok := NodeToolsReleases[p.Node]; !ok {
			return Errorf(CodeRuntimeVersionUnavailable, "prepare.node %q is not offered (known: %v)", p.Node, NodeToolsMajors())
		}
	}
	if len(p.SystemPackages) > MaxStoreSystemPackages {
		return invalid("prepare.systemPackages has at most %d entries", MaxStoreSystemPackages)
	}
	seen := map[string]bool{}
	for _, name := range p.SystemPackages {
		if _, ok := SystemPackageAllowlist[name]; !ok {
			return Errorf(CodeSystemPackageForbidden, "system package %q is not on the platform allowlist", name)
		}
		if seen[name] {
			return invalid("prepare.systemPackages lists %q twice", name)
		}
		seen[name] = true
	}
	return nil
}

// Empty reports whether nothing has to be prepared.
func (p *StorePrepare) Empty() bool { return p == nil || (p.Node == "" && len(p.SystemPackages) == 0) }

// Sorted returns the packages in a stable order (the marker file of the install depends on the set, not on the order).
func (p StorePrepare) Sorted() []string {
	out := append([]string(nil), p.SystemPackages...)
	sort.Strings(out)
	return out
}
