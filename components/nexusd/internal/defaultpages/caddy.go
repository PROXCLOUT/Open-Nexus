package defaultpages

import (
	"fmt"
	"strings"
)

// Custom is what edge.pages.set stored: finished pages keyed `<page>.<lang>` plus the branding they were made with.
type Custom struct {
	Pages       map[string]string `json:"pages"`
	ProductName string            `json:"productName"`
	Accent      string            `json:"accent,omitempty"`
	LogoSVG     string            `json:"logoSvg,omitempty"`
	PanelURL    string            `json:"panelUrl,omitempty"`
	AppliedAt   string            `json:"appliedAt,omitempty"`
}

// Page returns the finished page for name and language: the pushed one if there is one, otherwise the built-in page
// rendered with the default branding. `{{hostname}}` stays in place (filled per request).
func (c *Custom) Page(name, lang string) (string, error) {
	if !ValidLang(lang) {
		lang = Languages[0]
	}
	if c != nil {
		if p, ok := c.Pages[name+"."+lang]; ok {
			return p, nil
		}
	}
	tpl, err := Template(name, lang)
	if err != nil {
		return "", err
	}
	v := Values{}
	empty := ""
	v.PanelURL = &empty
	if c != nil {
		v.ProductName, v.Accent, v.LogoSVG = c.ProductName, c.Accent, c.LogoSVG
		if c.PanelURL != "" {
			u := c.PanelURL
			v.PanelURL = &u
		}
	}
	return Render(tpl, v), nil
}

// CaddyTemplate turns a finished page into a file for Caddy's `templates` directive: `{{hostname}}` becomes the HTML-escaped
// request host, every other `{{` is escaped so that text from the control plane can never run a template function.
func CaddyTemplate(page string) string {
	const mark = "\x00HOST\x00"
	s := strings.ReplaceAll(page, "{{hostname}}", mark)
	s = strings.ReplaceAll(s, "{{", `{{"{{"}}`)
	return strings.ReplaceAll(s, mark, "{{.Req.Host | html}}")
}

// PagesDir is where the pages of a website cell live (root-owned, read-only for the project).
const PagesDir = "/usr/share/opennexus/default-pages"

// WebsiteCaddyfile is the Caddyfile of a website cell (static or PHP): the document root is served as before; only
// when a directory request (`/`, `/sub/`) has no index.html, index.htm or index.php does the empty-site page appear.
// Existing files, existing indexes and PHP scripts are never overridden; in a PHP site with a front controller
// (/index.php) the page never appears. Language by Accept-Language (default de).
//
// UNTESTED on a real host: only the generated text is covered by unit tests.
func WebsiteCaddyfile(docroot string, php bool) string {
	var sb strings.Builder
	sb.WriteString("{\n\tadmin off\n\tauto_https off\n}\n:80 {\n")
	fmt.Fprintf(&sb, "\troot * %s\n", docroot)
	sb.WriteString("\tmap {http.request.header.Accept-Language} {nx_lang} {\n\t\t~(?i)^\\s*en en\n\t\t~(?i)^\\s*fr fr\n\t\t~(?i)^\\s*es es\n\t\tdefault de\n\t}\n")
	// liveness of the web server itself (stack websites are checked here before their application is installed)
	sb.WriteString("\thandle /.well-known/opennexus-live {\n\t\trespond \"ok\" 200\n\t}\n")
	sb.WriteString("\t@hidden path /.env* /.ht*\n\thandle @hidden {\n\t\trespond 404\n\t}\n")
	// PHP: a front controller (/index.php) answers every path it is asked for, `/core/dashboard/` included (Symfony, KIWI),
	// so the empty-site page only appears when the document root has no index.php at all
	tries := "{path}index.html {path}index.htm {path}index.php"
	if php {
		tries += " /index.php"
	}
	fmt.Fprintf(&sb, "\t@noindex {\n\t\tpath */\n\t\tnot file {\n\t\t\ttry_files %s\n\t\t}\n\t}\n", tries)
	fmt.Fprintf(&sb, "\thandle @noindex {\n\t\troot * %s\n\t\trewrite * /empty-site.{nx_lang}.html\n", PagesDir)
	sb.WriteString("\t\theader X-Robots-Tag \"noindex, nofollow\"\n\t\theader Cache-Control \"no-store\"\n\t\ttemplates\n\t\tfile_server\n\t}\n")
	sb.WriteString("\thandle {\n")
	if php {
		sb.WriteString("\t\tphp_fastcgi unix//run/php/opennexus.sock\n")
	}
	sb.WriteString("\t\tfile_server\n\t}\n}\n")
	return sb.String()
}

// EdgeCaddyfile is the error-page part of the edge (p-edge): for an app route whose upstream fails (502, 503, 504) the edge
// answers with error-502 in the visitor's language; hosts with a `page` answer with that page and its status. nexusd writes
// the pages (finished, `{{hostname}}` replaced by Caddy) below dir.
//
// UNTESTED on a real host (the edge config is JSON through the admin API; this is the same logic as text).
func EdgeCaddyfile(dir string) string {
	var sb strings.Builder
	sb.WriteString("(nexus_pages) {\n")
	sb.WriteString("\tmap {http.request.header.Accept-Language} {nx_lang} {\n\t\t~(?i)^\\s*en en\n\t\t~(?i)^\\s*fr fr\n\t\t~(?i)^\\s*es es\n\t\tdefault de\n\t}\n")
	sb.WriteString("\thandle_errors {\n\t\t@upstream expression {http.error.status_code} in [502, 503, 504]\n")
	fmt.Fprintf(&sb, "\t\thandle @upstream {\n\t\t\troot * %s\n\t\t\trewrite * /error-502.{nx_lang}.html\n", dir)
	sb.WriteString("\t\t\theader X-Robots-Tag \"noindex, nofollow\"\n\t\t\theader Cache-Control \"no-store\"\n\t\t\ttemplates\n\t\t\tfile_server {\n\t\t\t\tstatus 502\n\t\t\t}\n\t\t}\n\t}\n}\n")
	for _, p := range Pages() {
		if p.Name == "empty-site" || p.Name == "error-502" {
			continue
		}
		fmt.Fprintf(&sb, "(nexus_page_%s) {\n\tmap {http.request.header.Accept-Language} {nx_lang} {\n\t\t~(?i)^\\s*en en\n\t\t~(?i)^\\s*fr fr\n\t\t~(?i)^\\s*es es\n\t\tdefault de\n\t}\n", strings.ReplaceAll(p.Name, "-", "_"))
		fmt.Fprintf(&sb, "\troot * %s\n\trewrite * /%s.{nx_lang}.html\n\theader X-Robots-Tag \"noindex, nofollow\"\n\theader Cache-Control \"no-store\"\n", dir, p.Name)
		if p.RetryAfter != nil {
			fmt.Fprintf(&sb, "\theader Retry-After \"%d\"\n", *p.RetryAfter)
		}
		fmt.Fprintf(&sb, "\ttemplates\n\tfile_server {\n\t\tstatus %d\n\t}\n}\n", p.Status)
	}
	return sb.String()
}
