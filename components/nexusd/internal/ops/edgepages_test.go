package ops

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"strings"
	"testing"
)

func init() {
	seedArgs["edge.pages.set"] = []string{
		`{"pages":{},"branding":{"productName":"OpenNexus","accent":null,"logoSvg":null},"panelUrl":null}`,
		edgeJSON(map[string]string{"empty-site.de": "<!doctype html><title>x</title>{{hostname}}", "error-502.en": "<p>{{hostname}}</p>"}, "Acme", `"#2459d1"`, `"<svg viewBox=\"0 0 8 8\"><path d=\"M0 0h8v8z\"/></svg>"`, `"https://panel.example.com"`),
	}
}

func edgeJSON(pages map[string]string, name, accent, logo, panel string) string {
	var sb strings.Builder
	sb.WriteString(`{"pages":{`)
	first := true
	for k, h := range pages {
		if !first {
			sb.WriteString(",")
		}
		first = false
		sum := sha256.Sum256([]byte(h))
		hb, _ := json.Marshal(h)
		sb.WriteString(`"` + k + `":{"html":` + string(hb) + `,"sha256":"` + hex.EncodeToString(sum[:]) + `"}`)
	}
	sb.WriteString(`},"branding":{"productName":"` + name + `","accent":` + accent + `,"logoSvg":` + logo + `},"panelUrl":` + panel + `}`)
	return sb.String()
}

func page(html string) EdgePage {
	sum := sha256.Sum256([]byte(html))
	return EdgePage{HTML: html, SHA256: hex.EncodeToString(sum[:])}
}

func validEdgePages() EdgePagesSetArgs {
	return EdgePagesSetArgs{Pages: map[string]EdgePage{"empty-site.de": page("<p>{{hostname}}</p>")}, Branding: EdgeBranding{ProductName: "Acme"}}
}

func TestEdgePagesSetValidation(t *testing.T) {
	if err := validEdgePages().Validate(); err != nil {
		t.Fatal(err)
	}
	bad := map[string]func(*EdgePagesSetArgs){
		"unknown page": func(a *EdgePagesSetArgs) { a.Pages = map[string]EdgePage{"login.de": page("x")} },
		"unknown lang": func(a *EdgePagesSetArgs) { a.Pages = map[string]EdgePage{"empty-site.xx": page("x")} },
		"no lang":      func(a *EdgePagesSetArgs) { a.Pages = map[string]EdgePage{"empty-site": page("x")} },
		"path in name": func(a *EdgePagesSetArgs) { a.Pages = map[string]EdgePage{"../empty-site.de": page("x")} },
		"empty html":   func(a *EdgePagesSetArgs) { a.Pages = map[string]EdgePage{"empty-site.de": page("")} },
		"too big": func(a *EdgePagesSetArgs) {
			a.Pages = map[string]EdgePage{"empty-site.de": page(strings.Repeat("a", MaxEdgePageBytes+1))}
		},
		"wrong hash": func(a *EdgePagesSetArgs) {
			p := page("x")
			p.SHA256 = strings.Repeat("0", 64)
			a.Pages = map[string]EdgePage{"empty-site.de": p}
		},
		"short hash": func(a *EdgePagesSetArgs) {
			p := page("x")
			p.SHA256 = p.SHA256[:10]
			a.Pages = map[string]EdgePage{"empty-site.de": p}
		},
		"script": func(a *EdgePagesSetArgs) {
			a.Pages = map[string]EdgePage{"empty-site.de": page("<p>a</p><SCRIPT>1</SCRIPT>")}
		},
		"handler": func(a *EdgePagesSetArgs) {
			a.Pages = map[string]EdgePage{"empty-site.de": page(`<p onclick="x()">a</p>`)}
		},
		"js url": func(a *EdgePagesSetArgs) {
			a.Pages = map[string]EdgePage{"empty-site.de": page(`<a href="javascript:x()">a</a>`)}
		},
		"iframe": func(a *EdgePagesSetArgs) {
			a.Pages = map[string]EdgePage{"empty-site.de": page(`<iframe src=x></iframe>`)}
		},
		"name empty":     func(a *EdgePagesSetArgs) { a.Branding.ProductName = "" },
		"name markup":    func(a *EdgePagesSetArgs) { a.Branding.ProductName = "<b>x" },
		"name long":      func(a *EdgePagesSetArgs) { a.Branding.ProductName = strings.Repeat("a", 61) },
		"accent":         func(a *EdgePagesSetArgs) { s := "red"; a.Branding.Accent = &s },
		"panel http":     func(a *EdgePagesSetArgs) { s := "http://panel.example.com"; a.PanelURL = &s },
		"panel userinfo": func(a *EdgePagesSetArgs) { s := "https://u:p@panel.example.com"; a.PanelURL = &s },
		"panel quote":    func(a *EdgePagesSetArgs) { s := `https://panel.example.com/"x`; a.PanelURL = &s },
		"logo script":    func(a *EdgePagesSetArgs) { s := `<svg><script>1</script></svg>`; a.Branding.LogoSvg = &s },
		"logo foreign":   func(a *EdgePagesSetArgs) { s := `<svg><foreignObject/></svg>`; a.Branding.LogoSvg = &s },
		"logo external":  func(a *EdgePagesSetArgs) { s := `<svg><image href="https://x/y.png"/></svg>`; a.Branding.LogoSvg = &s },
		"logo handler":   func(a *EdgePagesSetArgs) { s := `<svg onload="x()"></svg>`; a.Branding.LogoSvg = &s },
		"logo not svg":   func(a *EdgePagesSetArgs) { s := `<p>hi</p>`; a.Branding.LogoSvg = &s },
		"logo style url": func(a *EdgePagesSetArgs) { s := `<svg><path style="fill:url(//x)"/></svg>`; a.Branding.LogoSvg = &s },
		"logo too big": func(a *EdgePagesSetArgs) {
			s := `<svg>` + strings.Repeat("a", MaxEdgeLogoBytes) + `</svg>`
			a.Branding.LogoSvg = &s
		},
	}
	for name, mutate := range bad {
		a := validEdgePages()
		mutate(&a)
		if a.Validate() == nil {
			t.Errorf("%s: accepted", name)
		}
	}
}

func TestEdgePagesSetAcceptsEveryPageAndLanguageAndAReset(t *testing.T) {
	a := EdgePagesSetArgs{Pages: map[string]EdgePage{}, Branding: EdgeBranding{ProductName: "OpenNexus"}}
	for _, n := range []string{"empty-site", "not-connected", "service-stopped", "maintenance", "suspended", "error-502"} {
		for _, l := range []string{"de", "en", "fr", "es"} {
			a.Pages[n+"."+l] = page("<p>" + n + l + "</p>")
		}
	}
	if err := a.Validate(); err != nil {
		t.Fatal(err)
	}
	if err := (EdgePagesSetArgs{Pages: map[string]EdgePage{}, Branding: EdgeBranding{ProductName: "x"}}).Validate(); err != nil {
		t.Fatalf("empty set (reset): %v", err)
	}
	if len(a.Names()) != 24 {
		t.Fatal("names")
	}
}

func TestEdgePagesSetRejectsUnknownFields(t *testing.T) {
	_, e := Specs["edge.pages.set"].Decode([]byte(`{"pages":{},"branding":{"productName":"x","accent":null,"logoSvg":null},"panelUrl":null,"cmd":"id"}`))
	if e == nil || e.Code != CodeOpInvalid {
		t.Fatalf("%v", e)
	}
	if ReadOnly("edge.pages.set") {
		t.Fatal("edge.pages.set changes the node")
	}
}

func TestRouteSetPage(t *testing.T) {
	ok := func(page string) error {
		return RouteSetArgs{Host: "a.example.com", Cell: testCell, Service: testSvc, Port: 80, Page: page}.Validate()
	}
	for _, p := range []string{"", "maintenance", "suspended", "service-stopped", "empty-site"} {
		if err := ok(p); err != nil {
			t.Errorf("%q: %v", p, err)
		}
	}
	for _, p := range []string{"not-connected", "error-502", "../x", "Maintenance"} {
		if ok(p) == nil {
			t.Errorf("%q accepted", p)
		}
	}
}
