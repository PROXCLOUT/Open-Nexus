package incus

import (
	"context"
	"encoding/base64"
	"strings"
	"testing"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

const routeTestHash = "$2y$10$abcdefghijklmnopqrstuuK1Zl6o3cQJp6p0m5R5mTq1YyV0m2sGe"

// auf echtem Host ungetestet: web server settings of a route as the Caddy admin API mock sees them.
func TestRouteSetWithOptionsBuildsTheCaddyRoute(t *testing.T) {
	m, b, calls := edgeWithCaddy(t)
	ctx := context.Background()
	createCell(t, b, cellA)
	m.instances[cellA]["config"].(map[string]string)[svcKey(svcA)] = `{"kind":"website","port":80,"units":["caddy.service"]}`
	*calls = nil
	opts := &ops.RouteOptions{
		Redirect:   &ops.RouteRedirect{WWW: "to_apex", HTTPS: true},
		ErrorPages: map[string]string{"404": "/404.html", "500": "/500.html"},
		BasicAuth:  &ops.RouteBasicAuth{Realm: "Intern", Users: []ops.RouteAuthUser{{Name: "anna", Hash: routeTestHash}}},
		IPAllow:    []string{"203.0.113.0/24"}, IPDeny: []string{"203.0.113.9"},
		Headers: map[string]string{"X-Frame-Options": "SAMEORIGIN"}, StaticCacheSeconds: 3600, MaxBodyMB: 64,
	}
	r, err := b.RouteSet(ctx, ops.RouteSetArgs{Host: "www.a.example.com", Cell: cellA, Service: svcA, Port: 80, Options: opts})
	if err != nil || !r.Options {
		t.Fatalf("%+v %v", r, err)
	}
	joined := strings.Join(*calls, "\n")
	for _, want := range []string{
		`"handler":"subroute"`, `"protocol":"http"`, `"Location":["https://{http.request.host}{http.request.uri}"]`,
		`"ranges":["203.0.113.9"]`, `"not":[{"remote_ip":{"ranges":["203.0.113.0/24"]}}]`, `"status_code":403`,
		`"Location":["https://a.example.com{http.request.uri}"]`,
		`"handler":"authentication"`, `"algorithm":"bcrypt"`, `"username":"anna"`, base64.StdEncoding.EncodeToString([]byte(routeTestHash)),
		`"X-Frame-Options":["SAMEORIGIN"]`, `"Cache-Control":["public, max-age=3600"]`, `"max_size":67108864`,
		`"handle_response"`, `"uri":"/404.html"`, `"uri":"/500.html"`, `"handler":"copy_response"`, `"handler":"reverse_proxy"`,
	} {
		if !strings.Contains(joined, want) {
			t.Errorf("route lacks %q:\n%s", want, joined)
		}
	}
	if strings.Contains(joined, routeTestHash) {
		t.Error("the bcrypt hash must reach Caddy base64 encoded only")
	}
	// the route stays visible in route.list with its proxy, without the settings
	l, err := b.RouteList(ctx, ops.NoArgs{})
	if err != nil || len(l.Routes) != 1 || l.Routes[0].Port != 80 || !l.Routes[0].Options || l.Routes[0].Service != svcA {
		t.Errorf("route.list: %+v %v", l, err)
	}
	// the apex host of a to_apex route is not redirected; to_www redirects the apex
	*calls = nil
	if _, err := b.RouteSet(ctx, ops.RouteSetArgs{Host: "a.example.com", Cell: cellA, Service: svcA, Port: 80, Options: &ops.RouteOptions{Redirect: &ops.RouteRedirect{WWW: "to_www"}}}); err != nil {
		t.Fatal(err)
	}
	if got := strings.Join(*calls, "\n"); !strings.Contains(got, `"Location":["https://www.a.example.com{http.request.uri}"]`) {
		t.Errorf("to_www: %s", got)
	}
	// without options (and after "none") the route is the plain proxy again
	*calls = nil
	if r, err := b.RouteSet(ctx, ops.RouteSetArgs{Host: "a.example.com", Cell: cellA, Service: svcA, Port: 80, Options: &ops.RouteOptions{Redirect: &ops.RouteRedirect{WWW: "none"}}}); err != nil || r.Options {
		t.Fatalf("%+v %v", r, err)
	}
	if got := strings.Join(*calls, "\n"); strings.Contains(got, "subroute") || strings.Contains(got, "authentication") {
		t.Errorf("plain route: %s", got)
	}
}
