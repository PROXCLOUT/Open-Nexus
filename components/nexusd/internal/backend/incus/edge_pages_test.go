package incus

import (
	"context"
	"encoding/json"
	"strconv"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/defaultpages"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

func edgeWithCaddy(t *testing.T) (*mockIncus, *Backend, *[]string) {
	t.Helper()
	m, b := newMock(t)
	calls := []string{}
	startCaddy(t, b, &calls)
	ready := false
	m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/test" && argv[len(argv)-1] == edgeReadyMk && !ready {
			return 1, ""
		}
		return 0, ""
	}
	if _, err := b.PlatformCellEnsure(context.Background(), edgeArgs); err != nil {
		t.Fatal(err)
	}
	ready = true
	return m, b, &calls
}

// auf echtem Host ungetestet: pages in p-edge and the error route as the admin API mock sees them.
func TestEdgePagesAreCopiedIntoTheEdgeAndErrorsInstalled(t *testing.T) {
	m, b, calls := edgeWithCaddy(t)
	ctx := context.Background()
	for _, lang := range defaultpages.Languages {
		k := "p-edge\x00" + defaultpages.PagesDir + "/error-502." + lang + ".html"
		if h := m.fileHdr[k]; h.Get("X-Incus-uid") != "0" || h.Get("X-Incus-mode") != "0644" || len(m.files[k]) == 0 {
			t.Errorf("error-502.%s must be a root-owned page in the edge: %v", lang, h)
		}
		for _, page := range []string{"empty-site", "not-connected", "suspended"} { // the edge answers with them (script templates, unknown hosts, deletion)
			if len(m.files["p-edge\x00"+defaultpages.PagesDir+"/"+page+"."+lang+".html"]) == 0 {
				t.Errorf("%s.%s is missing in the edge", page, lang)
			}
		}
	}
	joined := strings.Join(*calls, "\n")
	for _, want := range []string{
		"PUT /config/apps/http/servers/nexus/errors", `{http.error.status_code} in [502, 503, 504]`, `"uri":"/error-502.{nx_lang}.html"`,
		`"handler":"templates"`, `"status_code":"502"`, `"input_regexp":"(?i)^\\s*en"`, `"defaults":["de"]`,
	} {
		if !strings.Contains(joined, want) {
			t.Errorf("errors route lacks %q:\n%s", want, joined)
		}
	}

	// edge.pages.set pushes branded pages: they replace the shipped ones in the edge
	*calls = nil
	html := "<!doctype html><html><body>Mein Hosting {{hostname}} " + strings.Repeat("x", 40) + "</body></html>"
	custom := map[string]ops.EdgePage{}
	for _, p := range defaultpages.Pages() {
		for _, lang := range defaultpages.Languages {
			custom[p.Name+"."+lang] = ops.EdgePage{HTML: html}
		}
	}
	if _, err := b.EdgePagesSet(ctx, ops.EdgePagesSetArgs{Pages: custom}); err != nil {
		t.Fatal(err)
	}
	if len(*calls) == 0 || !strings.Contains(strings.Join(*calls, "\n"), " /config/apps/http/servers/nexus/errors") {
		t.Errorf("pages are applied to the running edge: %v", *calls)
	}
	if got := string(m.files["p-edge\x00"+defaultpages.PagesDir+"/maintenance.de.html"]); !strings.Contains(got, "Mein Hosting") {
		t.Errorf("custom page not in the edge: %.80s", got)
	}
}

func TestRouteSetWithPageAnswersWithThePage(t *testing.T) {
	m, b, calls := edgeWithCaddy(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	m.instances[cellA]["config"].(map[string]string)[svcKey(svcA)] = `{"kind":"website","port":80,"units":["caddy.service"]}`
	*calls = nil
	r, err := b.RouteSet(ctx, ops.RouteSetArgs{Host: "a.example.com", Cell: cellA, Service: svcA, Port: 80, Page: "maintenance"})
	if err != nil || r.Page != "maintenance" {
		t.Fatalf("%+v %v", r, err)
	}
	joined := strings.Join(*calls, "\n")
	for _, want := range []string{`"@id":"nexus-route.` + cellA + `.` + svcA + `.a.example.com"`, `"host":["a.example.com"]`, `"uri":"/maintenance.{nx_lang}.html"`, `"Retry-After":["`, `"X-Robots-Tag":["noindex, nofollow"]`} {
		if !strings.Contains(joined, want) {
			t.Errorf("page route lacks %q:\n%s", want, joined)
		}
	}
	if strings.Contains(joined, "reverse_proxy") {
		t.Errorf("a page route does not forward:\n%s", joined)
	}
	// a page route stays visible in route.list (and so deletable)
	if l, err := b.RouteList(ctx, ops.NoArgs{}); err != nil || len(l.Routes) != 1 || l.Routes[0].Page != "maintenance" || l.Routes[0].Host != "a.example.com" {
		t.Errorf("route.list: %+v %v", l, err)
	}
	// without a page the route forwards as before
	*calls = nil
	if _, err := b.RouteSet(ctx, ops.RouteSetArgs{Host: "a.example.com", Cell: cellA, Service: svcA, Port: 80}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(strings.Join(*calls, "\n"), "reverse_proxy") {
		t.Errorf("forwarding route: %v", *calls)
	}
}

func TestEdgeSessionRoutes(t *testing.T) {
	_, b, calls := edgeWithCaddy(t)
	ctx := context.Background()
	token := strings.Repeat("t", 43)
	for _, kind := range []string{"dbadmin", "webmail"} {
		*calls = nil
		if err := b.edgeSessionSet(ctx, kind, cellA, svcA, token, "10.77.0.10", 19123); err != nil {
			t.Fatal(kind, err)
		}
		joined := strings.Join(*calls, "\n")
		for _, want := range []string{`"@id":"nexus-session.` + kind + `.` + cellA + `.` + svcA + `"`, `"path":["/` + kind + `/` + token + `/*","/` + kind + `/` + token + `"]`, `"dial":"10.77.0.10:19123"`, "nexus-deny-cells"} {
			if !strings.Contains(joined, want) {
				t.Errorf("%s: session route lacks %q:\n%s", kind, want, joined)
			}
		}
		if di, si := strings.Index(joined, "nexus-deny-cells"), strings.Index(joined, "nexus-session."); di > si {
			t.Errorf("%s: the cell network is refused before the session route is written", kind)
		}
		*calls = nil
		b.edgeSessionDelete(ctx, kind, cellA, svcA)
		if !strings.Contains(strings.Join(*calls, "\n"), "DELETE /id/nexus-session."+kind+"."+cellA+"."+svcA) {
			t.Errorf("%s: route must be deleted: %v", kind, *calls)
		}
	}
	if err := b.caddy.SetSession(ctx, "terminal", cellA, svcA, token, "10.77.0.10:1"); err == nil {
		t.Error("only dbadmin and webmail are session kinds")
	}
}

func TestDbAdminSessionRouteAtStartAndStop(t *testing.T) {
	m, b, calls := edgeWithCaddy(t)
	ctx := context.Background()
	cell := createRunningCell(t, b, ctx)
	m.exec = dbAdminExecMock()
	if _, err := b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{Cell: cell, Service: svcDB, Engine: "mariadb", Version: "11", Database: "app"}); err != nil {
		t.Fatal(err)
	}
	token := strings.Repeat("z", 43)
	*calls = nil
	res, err := b.DbAdminStart(ctx, dbAdminStartArgs(cell, svcDB, token))
	if err != nil {
		t.Fatal(err)
	}
	joined := strings.Join(*calls, "\n")
	if !strings.Contains(joined, `"path":["/dbadmin/`+token+`/*"`) || !strings.Contains(joined, ":"+strconv.Itoa(res.ListenPort)+`"`) {
		t.Errorf("start must open the edge route to the tool:\n%s", joined)
	}
	*calls = nil
	if _, err := b.DbAdminStop(ctx, ops.ServiceRef{Cell: cell, Service: svcDB}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(strings.Join(*calls, "\n"), "DELETE /id/nexus-session.dbadmin."+cell+"."+svcDB) {
		t.Errorf("stop must close the edge route: %v", *calls)
	}
}

func routeIDsOf(t *testing.T, cm *caddyMock) []string {
	t.Helper()
	var ids []string
	for _, r := range cm.Routes() {
		var v struct {
			ID string `json:"@id"`
		}
		if err := json.Unmarshal(r, &v); err != nil {
			t.Fatal(err)
		}
		ids = append(ids, v.ID)
	}
	return ids
}

// A host no route matches got 200 and an empty body from Caddy (the white page of the temporary addresses): the edge
// has a catch-all route with the not-connected page (404) that stays the LAST route, whatever is appended.
func TestEdgeCatchAllStaysLastAndIsRestoredAtStart(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	cm := startCaddyMock(t, b, nil)
	ready := false
	m.exec = func(argv []string) (int, string) {
		if argv[0] == "/usr/bin/test" && argv[len(argv)-1] == edgeReadyMk && !ready {
			return 1, ""
		}
		return 0, ""
	}
	createCell(t, b, cellA)
	m.instances[cellA]["config"].(map[string]string)[svcKey(svcA)] = `{"kind":"catalog","port":0,"units":[]}`
	if _, err := b.PlatformCellEnsure(ctx, edgeArgs); err != nil {
		t.Fatal(err)
	}
	ready = true
	last := func(ids []string) string { return ids[len(ids)-1] }
	if ids := routeIDsOf(t, cm); len(ids) < 2 || ids[0] != "nexus-deny-cells" || last(ids) != "nexus-fallback" {
		t.Fatalf("provisioning must leave deny first and the catch-all last: %v", ids)
	}
	fb := string(cm.Routes()[len(cm.Routes())-1])
	for _, want := range []string{`"uri":"/not-connected.{nx_lang}.html"`, `"status_code":"404"`, `"terminal":true`} {
		if !strings.Contains(fb, want) {
			t.Errorf("catch-all lacks %q: %s", want, fb)
		}
	}
	if strings.Contains(fb, `"match"`) {
		t.Errorf("the catch-all must match every host: %s", fb)
	}

	// a script template has no web server: its route is the empty-site page, a customer route is added in front of the catch-all
	for _, a := range []ops.RouteSetArgs{
		{Host: "kiwi.example.com", Cell: cellA, Service: "s-without-workload", Port: 80, Page: "empty-site"},
		{Host: "web.example.com", Cell: cellA, Service: svcA, Port: 80},
	} {
		if _, err := b.RouteSet(ctx, a); err != nil {
			t.Fatal(err)
		}
		if ids := routeIDsOf(t, cm); last(ids) != "nexus-fallback" {
			t.Fatalf("after route.set %s the catch-all is not last: %v", a.Host, ids)
		}
	}
	if !strings.Contains(strings.Join(routeIDsOf(t, cm), " "), "nexus-route."+cellA+".s-without-workload.kiwi.example.com") {
		t.Errorf("the empty-site route is missing: %v", routeIDsOf(t, cm))
	}
	if len(m.files["p-edge\x00"+defaultpages.PagesDir+"/empty-site.de.html"]) == 0 {
		t.Error("the edge has no empty-site page for the route")
	}

	// the edge was re-created (empty Caddy config): nexusd's start-up reconcile puts deny route and catch-all back
	cm.mu.Lock()
	cm.routes = []json.RawMessage{}
	cm.mu.Unlock()
	if err := b.ReconcileEdge(ctx); err != nil {
		t.Fatal(err)
	}
	ids := routeIDsOf(t, cm)
	if len(ids) != 2 || ids[0] != "nexus-deny-cells" || ids[1] != "nexus-fallback" {
		t.Errorf("after a re-created edge: %v", ids)
	}
	// and a second run changes nothing
	if err := b.ReconcileEdge(ctx); err != nil {
		t.Fatal(err)
	}
	if again := routeIDsOf(t, cm); strings.Join(again, ",") != strings.Join(ids, ",") {
		t.Errorf("the reconcile is not idempotent: %v -> %v", ids, again)
	}
}

// Real host: Caddy's PUT only creates; once the error route existed, every later route.set failed with
// "key already exists: errors". EnsureErrors must replace an existing error route.
func TestEnsureErrorsTwiceDoesNotFail(t *testing.T) {
	m, b := newMock(t)
	ctx := context.Background()
	var calls []string
	startCaddy(t, b, &calls)
	m.exec = func(argv []string) (int, string) { return 0, "" }
	for i := 0; i < 2; i++ {
		if err := b.ReconcileEdge(ctx); err != nil {
			t.Fatalf("run %d: %v", i, err)
		}
	}
}
