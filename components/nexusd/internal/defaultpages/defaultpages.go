// Package defaultpages ships the OpenNexus default pages (components/default-pages) with nexusd and renders them.
//
// The pages are built from one template (scripts/build-default-pages.mjs) and embedded here. The edge and the
// website fallback serve them; the control plane may push its own branded copies with edge.pages.set. The rules of
// Render are the same as in components/default-pages/render.mjs and in the control plane (PHP).
package defaultpages

import (
	"embed"
	"encoding/json"
	"fmt"
	"html"
	"math"
	"regexp"
	"strings"
)

//go:embed dist/*
var dist embed.FS

// Languages are the languages every page exists in; the first one is the fallback.
var Languages = []string{"de", "en", "fr", "es"}

// PageMeta is the behaviour of one page (status code, Retry-After) from manifest.json.
type PageMeta struct {
	Name       string `json:"name"`
	Status     int    `json:"status"`
	RetryAfter *int   `json:"retryAfter"`
	NoIndex    bool   `json:"noindex"`
}

type manifest struct {
	Languages []string   `json:"languages"`
	Pages     []PageMeta `json:"pages"`
}

// Pages returns the pages in manifest order.
func Pages() []PageMeta {
	var m manifest
	raw, err := dist.ReadFile("dist/manifest.json")
	if err != nil || json.Unmarshal(raw, &m) != nil {
		panic("defaultpages: broken embedded manifest")
	}
	return m.Pages
}

// Meta returns the metadata of a page.
func Meta(name string) (PageMeta, bool) {
	for _, p := range Pages() {
		if p.Name == name {
			return p, true
		}
	}
	return PageMeta{}, false
}

// ValidName reports whether name is a page name.
func ValidName(name string) bool { _, ok := Meta(name); return ok }

// ValidLang reports whether lang is a supported language.
func ValidLang(lang string) bool {
	for _, l := range Languages {
		if l == lang {
			return true
		}
	}
	return false
}

// Template returns the unrendered page for a language (unknown language: the first one).
func Template(name, lang string) (string, error) {
	if !ValidName(name) {
		return "", fmt.Errorf("unknown page %q", name)
	}
	if !ValidLang(lang) {
		lang = Languages[0]
	}
	raw, err := dist.ReadFile("dist/" + name + "." + lang + ".html")
	return string(raw), err
}

// Brand is the default branding (dist/brand.json).
func Brand() (productName, logoSVG string) {
	var b struct {
		ProductName string `json:"productName"`
		LogoSvg     string `json:"logoSvg"`
	}
	raw, _ := dist.ReadFile("dist/brand.json")
	_ = json.Unmarshal(raw, &b)
	return b.ProductName, b.LogoSvg
}

// Values are the values Render fills in. A nil pointer leaves the placeholder untouched.
type Values struct {
	Hostname    *string
	PanelURL    *string // empty string removes the "to the panel" block
	ProductName string  // empty: default
	Accent      string  // "" or #rrggbb
	LogoSVG     string  // already sanitised; empty: default
	CustomText  string
}

var (
	hexColor   = regexp.MustCompile(`^#[0-9a-fA-F]{6}$`)
	panelBlock = regexp.MustCompile(`(?s)<!--panel-->.*?<!--/panel-->`)
)

func channel(v uint8) float64 {
	f := float64(v) / 255
	if f <= 0.03928 {
		return f / 12.92
	}
	return math.Pow((f+0.055)/1.055, 2.4)
}

func parseHex(h string) (r, g, b uint8) {
	var n uint32
	fmt.Sscanf(h[1:], "%06x", &n)
	return uint8(n >> 16), uint8(n >> 8), uint8(n)
}

func luminance(r, g, b uint8) float64 {
	return 0.2126*channel(r) + 0.7152*channel(g) + 0.0722*channel(b)
}

func ratio(a, b float64) float64 {
	if a < b {
		a, b = b, a
	}
	return (a + 0.05) / (b + 0.05)
}

// BrandCSS returns the CSS that overrides the accent (and picks the readable text colour), or "".
func BrandCSS(accent string) string {
	if !hexColor.MatchString(accent) {
		return ""
	}
	r, g, b := parseHex(accent)
	l := luminance(r, g, b)
	on := "#000000"
	if ratio(l, 1) >= ratio(l, 0) {
		on = "#ffffff"
	}
	return fmt.Sprintf(":root:root{--accent:%s;--on-accent:%s;--ring:rgba(%d,%d,%d,.16)}", strings.ToLower(accent), on, r, g, b)
}

// CustomHTML turns a plain-text paragraph into escaped markup ("" for empty text).
func CustomHTML(text string) string {
	t := strings.TrimSpace(text)
	if t == "" {
		return ""
	}
	t = strings.ReplaceAll(strings.ReplaceAll(html.EscapeString(t), "\r\n", "\n"), "\n", "<br>")
	return `<p class="custom">` + t + `</p>`
}

// Render fills the placeholders of a page.
func Render(page string, v Values) string {
	defName, defLogo := Brand()
	out := page
	if v.PanelURL != nil {
		if *v.PanelURL == "" {
			out = panelBlock.ReplaceAllString(out, "")
		} else {
			out = strings.ReplaceAll(out, "{{panelUrl}}", html.EscapeString(*v.PanelURL))
		}
	}
	if v.Hostname != nil {
		out = strings.ReplaceAll(out, "{{hostname}}", html.EscapeString(*v.Hostname))
	}
	logo := v.LogoSVG
	if logo == "" {
		logo = defLogo
	}
	name := v.ProductName
	if name == "" {
		name = defName
	}
	out = strings.ReplaceAll(out, "{{brandCss}}", BrandCSS(v.Accent))
	out = strings.ReplaceAll(out, "{{logo}}", logo)
	out = strings.ReplaceAll(out, "{{customText}}", CustomHTML(v.CustomText))
	return strings.ReplaceAll(out, "{{productName}}", html.EscapeString(name))
}

// PickLang chooses a language from an Accept-Language header value (fallback: Languages[0]).
func PickLang(header string) string {
	for _, part := range strings.Split(header, ",") {
		tag := strings.ToLower(strings.TrimSpace(strings.SplitN(part, ";", 2)[0]))
		tag = strings.SplitN(tag, "-", 2)[0]
		if ValidLang(tag) {
			return tag
		}
	}
	return Languages[0]
}
