package ops

import (
	"strings"
	"testing"
)

const goodHash = "$2y$10$abcdefghijklmnopqrstuuK1Zl6o3cQJp6p0m5R5mTq1YyV0m2sGe"

func TestRouteOptionsValidate(t *testing.T) {
	ok := RouteOptions{
		Redirect: &RouteRedirect{WWW: "to_www", HTTPS: true}, ErrorPages: map[string]string{"404": "/errors/404.html"},
		BasicAuth: &RouteBasicAuth{Realm: "Intern", Users: []RouteAuthUser{{Name: "anna", Hash: goodHash}}},
		IPAllow:   []string{"10.0.0.0/8", "2001:db8::1"}, Headers: map[string]string{"X-Frame-Options": "DENY"}, StaticCacheSeconds: 60, MaxBodyMB: 100,
	}
	if err := ok.Validate(); err != nil {
		t.Fatal(err)
	}
	bad := map[string]RouteOptions{
		"www":            {Redirect: &RouteRedirect{WWW: "sideways"}},
		"error code":     {ErrorPages: map[string]string{"403": "/x.html"}},
		"error path":     {ErrorPages: map[string]string{"404": "/../etc/passwd.html"}},
		"error ext":      {ErrorPages: map[string]string{"404": "/x.php"}},
		"error absolute": {ErrorPages: map[string]string{"404": "x.html"}},
		"no users":       {BasicAuth: &RouteBasicAuth{}},
		"plain pw":       {BasicAuth: &RouteBasicAuth{Users: []RouteAuthUser{{Name: "a", Hash: "secret"}}}},
		"dup user":       {BasicAuth: &RouteBasicAuth{Users: []RouteAuthUser{{Name: "a", Hash: goodHash}, {Name: "a", Hash: goodHash}}}},
		"user name":      {BasicAuth: &RouteBasicAuth{Users: []RouteAuthUser{{Name: "a:b", Hash: goodHash}}}},
		"ip":             {IPAllow: []string{"not-an-ip"}},
		"header name":    {Headers: map[string]string{"Bad Header": "x"}},
		"header host":    {Headers: map[string]string{"Host": "x"}},
		"header cookie":  {Headers: map[string]string{"Set-Cookie": "a=b"}},
		"header brace":   {Headers: map[string]string{"X-A": "{env.SECRET}"}},
		"header ctl":     {Headers: map[string]string{"X-A": "a\r\nB: c"}},
		"header long":    {Headers: map[string]string{"X-A": strings.Repeat("a", 513)}},
		"cache":          {StaticCacheSeconds: -1},
		"body":           {MaxBodyMB: 5000},
	}
	for name, o := range bad {
		if err := o.Validate(); err == nil {
			t.Errorf("%s: must be refused", name)
		}
	}
	// the panel route takes no options; an empty set is fine
	if err := (RouteSetArgs{Host: "panel.example.com", Cell: PanelCell, Service: PanelService, Port: 80, Options: &RouteOptions{MaxBodyMB: 1}}).Validate(); err == nil {
		t.Error("panel route with options")
	}
	if !(*RouteOptions)(nil).Empty() || !(&RouteOptions{Redirect: &RouteRedirect{WWW: "none"}}).Empty() {
		t.Error("empty")
	}
}
