package defaultpages

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestEmbeddedPagesEqualTheCommittedBuild(t *testing.T) {
	src := filepath.Join("..", "..", "..", "default-pages", "dist")
	entries, err := os.ReadDir(src)
	if err != nil {
		t.Fatal(err)
	}
	for _, e := range entries {
		want, _ := os.ReadFile(filepath.Join(src, e.Name()))
		got, err := dist.ReadFile("dist/" + e.Name())
		if err != nil || string(got) != string(want) {
			t.Errorf("%s: embedded copy differs; run node scripts/build-default-pages.mjs", e.Name())
		}
	}
}

func TestEveryPageAndLanguageExists(t *testing.T) {
	names := []string{"empty-site", "not-connected", "service-stopped", "maintenance", "suspended", "error-502"}
	for i, p := range Pages() {
		if p.Name != names[i] {
			t.Errorf("page %d is %s", i, p.Name)
		}
		for _, l := range Languages {
			html, err := Template(p.Name, l)
			if err != nil || !strings.Contains(html, `<html lang="`+l+`"`) || len(html) > 30*1024 {
				t.Errorf("%s.%s: %v", p.Name, l, err)
			}
		}
	}
	if m, _ := Meta("empty-site"); m.Status != 200 || !m.NoIndex {
		t.Errorf("%+v", m)
	}
	if m, _ := Meta("maintenance"); m.Status != 503 || m.RetryAfter == nil {
		t.Errorf("%+v", m)
	}
	if _, err := Template("../etc/passwd", "de"); err == nil {
		t.Error("unknown name accepted")
	}
}

func TestRenderEscapesAndBrands(t *testing.T) {
	tpl, _ := Template("empty-site", "de")
	host, panel := "<i>x</i>.de", "https://panel.example.com/"
	out := Render(tpl, Values{Hostname: &host, PanelURL: &panel, ProductName: "A&B", Accent: "#FF3366", CustomText: "hi\n<script>"})
	for _, want := range []string{"&lt;i&gt;x&lt;/i&gt;.de", `href="https://panel.example.com/"`, "A&amp;B", "--accent:#ff3366", "hi<br>&lt;script&gt;", "<svg"} {
		if !strings.Contains(out, want) {
			t.Errorf("missing %q", want)
		}
	}
	if strings.Contains(out, "{{") || strings.Contains(out, "<script>") {
		t.Error("placeholder or script left")
	}
	empty := ""
	if strings.Contains(Render(tpl, Values{PanelURL: &empty}), `class="owner"`) {
		t.Error("empty panel URL must drop the owner block")
	}
	if !strings.Contains(Render(tpl, Values{}), "{{hostname}}") {
		t.Error("hostname must stay for the edge")
	}
	if BrandCSS("red") != "" || !strings.Contains(BrandCSS("#ffff00"), "--on-accent:#000000") || !strings.Contains(BrandCSS("#101010"), "--on-accent:#ffffff") {
		t.Error("brand css")
	}
}

func TestCaddyTemplateNeverRunsFunctions(t *testing.T) {
	out := CaddyTemplate(`<p>{{hostname}}</p><p>{{ readFile "/etc/passwd" }}</p>`)
	if !strings.Contains(out, "{{.Req.Host | html}}") {
		t.Error("hostname not templated")
	}
	if strings.Contains(strings.ReplaceAll(out, `{{"{{"}}`, ""), "{{ readFile") {
		t.Errorf("foreign action survived: %s", out)
	}
}

func TestWebsiteCaddyfile(t *testing.T) {
	static := WebsiteCaddyfile("/srv/project/www", false)
	php := WebsiteCaddyfile("/srv/project/www", true)
	for _, want := range []string{"root * /srv/project/www", "path */", "try_files {path}index.html {path}index.htm {path}index.php", "rewrite * /empty-site.{nx_lang}.html", `X-Robots-Tag "noindex, nofollow"`, "templates", "respond 404"} {
		if !strings.Contains(static, want) {
			t.Errorf("missing %q", want)
		}
	}
	if strings.Contains(static, "php_fastcgi") || !strings.Contains(php, "php_fastcgi unix//run/php/opennexus.sock") {
		t.Error("php handler only for php")
	}
	// real host (KIWI): `/core/dashboard/` showed the empty-site page instead of the app; the front controller counts as an index
	if !strings.Contains(php, "try_files {path}index.html {path}index.htm {path}index.php /index.php\n") {
		t.Error("php: a front controller must suppress the empty-site page")
	}
	if strings.Contains(static, "/index.php\n") {
		t.Error("static: no front-controller fallback")
	}
	// the fallback may only match when no index exists: it is guarded by `not file`
	if strings.Index(static, "not file") > strings.Index(static, "handle @noindex") {
		t.Error("matcher must come before its handler")
	}
}

func TestEdgeCaddyfileCoversEveryEdgePage(t *testing.T) {
	cf := EdgeCaddyfile("/etc/caddy/pages")
	for _, want := range []string{"handle_errors", "[502, 503, 504]", "error-502.{nx_lang}.html", "(nexus_page_maintenance)", "(nexus_page_suspended)", "(nexus_page_service_stopped)", "(nexus_page_not_connected)", `Retry-After "600"`, "status 404"} {
		if !strings.Contains(cf, want) {
			t.Errorf("missing %q", want)
		}
	}
	if strings.Contains(cf, "empty-site") {
		t.Error("empty-site is served by the website cell, not the edge")
	}
}

func TestPickLangAndCustomPage(t *testing.T) {
	for in, want := range map[string]string{"": "de", "en-US,en;q=0.9": "en", "fr-CH, de;q=0.5": "fr", "ja,es;q=0.4": "es", "pt-BR": "de"} {
		if got := PickLang(in); got != want {
			t.Errorf("%q: %s, want %s", in, got, want)
		}
	}
	var none *Custom
	p, err := none.Page("empty-site", "en")
	if err != nil || strings.Contains(p, `class="owner"`) || !strings.Contains(p, "{{hostname}}") {
		t.Errorf("built-in page without panel link expected: %v", err)
	}
	c := &Custom{Pages: map[string]string{"empty-site.de": "<html>own</html>"}}
	if p, _ := c.Page("empty-site", "de"); p != "<html>own</html>" {
		t.Error("pushed page must win")
	}
	if p, _ := c.Page("empty-site", "en"); !strings.Contains(p, "<style>") {
		t.Error("other languages fall back to the built-in pages")
	}
}
