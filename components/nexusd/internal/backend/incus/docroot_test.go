package incus

import (
	"context"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func websiteMock(t *testing.T) (*mockIncus, *Backend) {
	t.Helper()
	m, b := newMock(t)
	createCell(t, b, cellA)
	status := 200
	b.healthURL = healthServer(t, &status)
	m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/find" {
			return 0, "8.4\n"
		}
		switch {
		case argv[0] == "/usr/bin/test", argv[0] == "/usr/bin/readlink", argv[0] == "/usr/bin/getent" && argv[1] == "passwd":
			return 1, ""
		}
		return 0, ""
	}
	return m, b
}

func caddyfileOf(m *mockIncus) string {
	return string(m.files[cellA+"\x00/etc/caddy/Caddyfile"])
}

// An empty website (no source, no index) gets the empty-site pages in the cell itself and a Caddyfile whose
// fallback points at them: this is what produces the default page instead of an empty body.
func TestEmptyWebsiteCarriesDefaultPageAndFallback(t *testing.T) {
	m, b := websiteMock(t)
	hc := &ops.HealthCheck{Path: "/", ObserveSeconds: 1}
	if _, err := b.WorkloadDeploy(context.Background(), deploy(ops.DeployArgs{Kind: "website", Runtime: "static", HealthCheck: hc})); err != nil {
		t.Fatal(err)
	}
	cf := caddyfileOf(m)
	for _, want := range []string{"root * /srv/project/www\n", "path */", "try_files {path}index.html {path}index.htm {path}index.php", "rewrite * /empty-site.{nx_lang}.html", `X-Robots-Tag "noindex, nofollow"`} {
		if !strings.Contains(cf, want) {
			t.Errorf("Caddyfile lacks %q:\n%s", want, cf)
		}
	}
	// the page the rewrite points at exists in the cell, in every language, and the Caddyfile reads it from there
	for _, lang := range []string{"de", "en", "fr", "es"} {
		if len(m.files[cellA+"\x00/usr/share/opennexus/default-pages/empty-site."+lang+".html"]) == 0 {
			t.Errorf("empty-site.%s.html is missing in the cell", lang)
		}
	}
	if !strings.Contains(cf, "root * /usr/share/opennexus/default-pages\n") {
		t.Errorf("the fallback must serve from the pages directory:\n%s", cf)
	}
	if _, ok := m.files[cellA+"\x00/srv/project/www/index.html"]; ok {
		t.Error("no placeholder index.html")
	}
}

func TestDeployWebsiteWithDocumentRoot(t *testing.T) {
	m, b := websiteMock(t)
	hc := &ops.HealthCheck{Path: "/", ObserveSeconds: 1}
	if _, err := b.WorkloadDeploy(context.Background(), deploy(ops.DeployArgs{Kind: "website", Runtime: "php", DocumentRoot: "public", HealthCheck: hc})); err != nil {
		t.Fatal(err)
	}
	cf := caddyfileOf(m)
	if !strings.HasPrefix(cf[strings.Index(cf, ":80"):], ":80 {\n\troot * /srv/project/www/public\n") {
		t.Errorf("document root not applied:\n%s", cf)
	}
	if !strings.Contains(cf, "php_fastcgi") || !strings.Contains(cf, "try_files {path}index.html") {
		t.Errorf("php + fallback expected:\n%s", cf)
	}
	// the fallback pages are independent of the document root
	if !strings.Contains(cf, "root * /usr/share/opennexus/default-pages\n") {
		t.Errorf("pages directory must not follow the document root:\n%s", cf)
	}
	// "." is www itself
	m2, b2 := websiteMock(t)
	if _, err := b2.WorkloadDeploy(context.Background(), deploy(ops.DeployArgs{Kind: "website", Runtime: "static", DocumentRoot: ".", HealthCheck: hc})); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(caddyfileOf(m2), "root * /srv/project/www\n") {
		t.Errorf("'.' must stay www:\n%s", caddyfileOf(m2))
	}
}

func TestRestartAppliesDocumentRootAndHealsCell(t *testing.T) {
	m, b := websiteMock(t)
	ctx := context.Background()
	hc := &ops.HealthCheck{Path: "/", ObserveSeconds: 1}
	if _, err := b.WorkloadDeploy(ctx, deploy(ops.DeployArgs{Kind: "website", Runtime: "static", HealthCheck: hc})); err != nil {
		t.Fatal(err)
	}
	// a cell deployed by an older version: no pages, old Caddyfile
	delete(m.files, cellA+"\x00/usr/share/opennexus/default-pages/empty-site.de.html")
	m.files[cellA+"\x00/etc/caddy/Caddyfile"] = []byte(":80 {\n\troot * /srv/project/www\n\tfile_server\n}\n")
	root := "web/public"
	if _, err := b.WorkloadRestart(ctx, ops.RestartArgs{Cell: cellA, Service: svcA, DocumentRoot: &root}); err != nil {
		t.Fatal(err)
	}
	cf := caddyfileOf(m)
	if !strings.Contains(cf, "root * /srv/project/www/web/public\n") || !strings.Contains(cf, "rewrite * /empty-site.{nx_lang}.html") {
		t.Errorf("restart must re-render the Caddyfile:\n%s", cf)
	}
	if len(m.files[cellA+"\x00/usr/share/opennexus/default-pages/empty-site.de.html"]) == 0 {
		t.Error("restart must restore the empty-site page")
	}
	// a plain restart keeps the stored root
	if _, err := b.WorkloadRestart(ctx, ops.RestartArgs{Cell: cellA, Service: svcA}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(caddyfileOf(m), "root * /srv/project/www/web/public\n") {
		t.Errorf("stored document root lost:\n%s", caddyfileOf(m))
	}
	// back to www
	dot := "."
	if _, err := b.WorkloadRestart(ctx, ops.RestartArgs{Cell: cellA, Service: svcA, DocumentRoot: &dot}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(caddyfileOf(m), "root * /srv/project/www\n") {
		t.Errorf("'.' must reset to www:\n%s", caddyfileOf(m))
	}
}
