package ops

import (
	"crypto/sha256"
	"encoding/hex"
	"net/url"
	"regexp"
	"sort"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/defaultpages"
)

// Default pages of the edge (contracts/nexusd-ops.md, "edge.pages.set"): the control plane sends the finished HTML
// per page and language. The HTML is untrusted text: nexusd checks size, hash, name and the absence of active content
// and never executes or interprets it (only `{{hostname}}` is replaced per request, HTML-escaped).

// Limits of edge.pages.set.
const (
	MaxEdgePageBytes = 64 * 1024
	MaxEdgeLogoBytes = 16 * 1024
	MaxEdgePages     = 64
)

// EdgePage is one page: complete HTML and its SHA-256 (hex).
type EdgePage struct {
	HTML   string `json:"html"`
	SHA256 string `json:"sha256"`
}

// EdgeBranding is the branding the pages were rendered with; nexusd uses it for pages it renders itself (website fallback).
type EdgeBranding struct {
	ProductName string  `json:"productName"`
	Accent      *string `json:"accent"`
	LogoSvg     *string `json:"logoSvg"`
}

// EdgePagesSetArgs are the arguments of edge.pages.set. Pages are keyed `<page>.<lang>`; an empty map removes all
// custom pages (the built-in ones apply again). PanelURL is the https address of the panel (null: no link).
type EdgePagesSetArgs struct {
	Pages    map[string]EdgePage `json:"pages"`
	Branding EdgeBranding        `json:"branding"`
	PanelURL *string             `json:"panelUrl"`
}

// EdgePagesSetResult is the result of edge.pages.set.
type EdgePagesSetResult struct {
	Pages     int    `json:"pages"`
	Bytes     int    `json:"bytes"`
	AppliedAt string `json:"appliedAt"`
}

var (
	pageKey    = regexp.MustCompile(`^[a-z0-9-]{1,32}\.[a-z]{2}$`)
	hexAccent  = regexp.MustCompile(`^#[0-9A-Fa-f]{6}$`)
	activeHTML = regexp.MustCompile(`(?i)<\s*(script|iframe|object|embed|link|base|form|meta\s+http-equiv)\b|javascript:|\son[a-z]+\s*=|@import|<!\[cdata`)
	// the logo is an allow-list problem: anything that can load, link, animate or script is out.
	badSVG = regexp.MustCompile(`(?i)<\s*(script|foreignobject|iframe|image|a|use|style|animate|animatetransform|animatemotion|set|link|object|embed|audio|video)\b|javascript:|data:|https?:|//|xlink:|\shref|url\(|\son[a-z]+\s*=|<!|<\?|&#|@import`)
)

// ValidLogoSVG checks an inline logo: a plain SVG without anything that loads, links, animates or runs.
func ValidLogoSVG(svg string) error {
	if len(svg) == 0 || len(svg) > MaxEdgeLogoBytes {
		return invalid("logoSvg must be 1-%d bytes", MaxEdgeLogoBytes)
	}
	t := strings.TrimSpace(svg)
	if !strings.HasPrefix(t, "<svg") || !strings.HasSuffix(t, "</svg>") {
		return invalid("logoSvg must be one <svg> element")
	}
	if badSVG.MatchString(t) {
		return invalid("logoSvg contains forbidden content")
	}
	return nil
}

// Validate checks every page (name, size, hash, active content), the branding and the panel URL.
func (a EdgePagesSetArgs) Validate() error {
	if len(a.Pages) > MaxEdgePages {
		return invalid("at most %d pages", MaxEdgePages)
	}
	for key, p := range a.Pages {
		if !pageKey.MatchString(key) {
			return invalid("page name must be <page>.<lang>")
		}
		dot := strings.LastIndexByte(key, '.')
		if !defaultpages.ValidName(key[:dot]) || !defaultpages.ValidLang(key[dot+1:]) {
			return invalid("unknown page or language")
		}
		if len(p.HTML) == 0 || len(p.HTML) > MaxEdgePageBytes {
			return invalid("page html must be 1-%d bytes", MaxEdgePageBytes)
		}
		sum := sha256.Sum256([]byte(p.HTML))
		if !strings.EqualFold(p.SHA256, hex.EncodeToString(sum[:])) || len(p.SHA256) != 64 {
			return invalid("page sha256 does not match")
		}
		if activeHTML.MatchString(p.HTML) {
			return invalid("page html contains active or external content")
		}
	}
	if n := len([]rune(a.Branding.ProductName)); n < 1 || n > 60 || strings.ContainsAny(a.Branding.ProductName, "<>&\"'\x00\n\r\t") {
		return invalid("productName must be 1-60 characters without markup")
	}
	if a.Branding.Accent != nil && !hexAccent.MatchString(*a.Branding.Accent) {
		return invalid("accent must be #rrggbb or null")
	}
	if a.Branding.LogoSvg != nil {
		if err := ValidLogoSVG(*a.Branding.LogoSvg); err != nil {
			return err
		}
	}
	if a.PanelURL != nil {
		u, err := url.Parse(*a.PanelURL)
		if err != nil || u.Scheme != "https" || u.Host == "" || u.User != nil || len(*a.PanelURL) > 200 || strings.ContainsAny(*a.PanelURL, "\"'<> \x00\r\n") {
			return invalid("panelUrl must be a plain https address or null")
		}
	}
	return nil
}

// Names returns the page keys sorted.
func (a EdgePagesSetArgs) Names() []string {
	out := make([]string, 0, len(a.Pages))
	for k := range a.Pages {
		out = append(out, k)
	}
	sort.Strings(out)
	return out
}

func init() {
	def[EdgePagesSetArgs]("edge.pages.set", Spec{Resource: func(any) (string, string) { return "edge", "pages" }})
}
