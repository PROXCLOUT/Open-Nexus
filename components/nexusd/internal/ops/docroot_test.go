package ops

import "testing"

func TestValidDocumentRoot(t *testing.T) {
	for _, ok := range []string{"", ".", "public", "web", "a/b/c", "sites/my-site_1/public.v2", "a/b/c/d/e/f/g/h/i/j"} {
		if err := ValidDocumentRoot(ok); err != nil {
			t.Errorf("%q should be valid: %v", ok, err)
		}
	}
	for _, bad := range []string{"/public", "../x", "a/../b", "a/./b", "./public", "public/", "a//b", "a b", "a\\b", "a\nb", "a;b", "a/b\"c", "{path}", "$(x)", "~/x",
		"a/b/c/d/e/f/g/h/i/j/k", ".hidden", "ü"} {
		if err := ValidDocumentRoot(bad); err == nil {
			t.Errorf("%q should be rejected", bad)
		}
	}
	if WebsiteRoot("/srv/project/www", "") != "/srv/project/www" || WebsiteRoot("/srv/project/www", ".") != "/srv/project/www" || WebsiteRoot("/srv/project/www", "public") != "/srv/project/www/public" {
		t.Error("WebsiteRoot")
	}
}

func TestDeployDocumentRootOnlyForWebsites(t *testing.T) {
	a := DeployArgs{Cell: testCell, Service: testSvc, Label: "x", Kind: "website", Runtime: "static", DocumentRoot: "public"}
	if err := a.Validate(); err != nil {
		t.Fatal(err)
	}
	a.DocumentRoot = "../x"
	if err := a.Validate(); err == nil {
		t.Error("traversal accepted")
	}
	r := "../x"
	if err := (RestartArgs{Cell: testCell, Service: testSvc, DocumentRoot: &r}).Validate(); err == nil {
		t.Error("restart: traversal accepted")
	}
}
