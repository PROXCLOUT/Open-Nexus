package ops

import (
	"net"
	"regexp"
	"strings"
)

// RouteOptions are the web server settings of one edge route (route.set `options`, contracts/nexusd-ops.md): redirects,
// custom error pages, access protection, response headers and the upload limit. Typed values only; nexusd builds the
// Caddy JSON from them, there is no free-text configuration.
type RouteOptions struct {
	// Redirect: `www` = none | to_apex | to_www (applies to the host of the route: www.<apex> -> <apex> or the other way round),
	// `https` sends plain-HTTP requests to https:// (301).
	Redirect *RouteRedirect `json:"redirect,omitempty"`
	// ErrorPages maps "404" / "500" to a file in the document root of the service ("/404.html"); the edge asks the service for it.
	ErrorPages map[string]string `json:"errorPages,omitempty"`
	// BasicAuth protects the whole host with users whose password is a bcrypt hash (the control plane hashes; nexusd never sees a password).
	BasicAuth *RouteBasicAuth `json:"basicAuth,omitempty"`
	// IPAllow / IPDeny: addresses or CIDR ranges of the connection (in tunnel mode every connection comes from cloudflared,
	// so the control plane does not offer lists there); with IPAllow only these get through, IPDeny is checked first.
	IPAllow []string `json:"ipAllow,omitempty"`
	IPDeny  []string `json:"ipDeny,omitempty"`
	// Headers are set on every response.
	Headers map[string]string `json:"headers,omitempty"`
	// StaticCacheSeconds sets `Cache-Control: public, max-age=N` on static responses (images, fonts, CSS, JavaScript) only.
	StaticCacheSeconds int `json:"staticCacheSeconds,omitempty"`
	// MaxBodyMB limits the size of a request (upload), 0 = the edge default.
	MaxBodyMB int `json:"maxBodyMB,omitempty"`
}

// RouteRedirect is the redirect part of RouteOptions.
type RouteRedirect struct {
	WWW   string `json:"www,omitempty"`
	HTTPS bool   `json:"https,omitempty"`
}

// RouteBasicAuth is the access protection part of RouteOptions.
type RouteBasicAuth struct {
	Realm string          `json:"realm,omitempty"`
	Users []RouteAuthUser `json:"users"`
}

// RouteAuthUser is one user; Hash is a bcrypt hash ($2a$, $2b$ or $2y$).
type RouteAuthUser struct {
	Name string `json:"name"`
	Hash string `json:"hash"`
}

var (
	authUserRe   = regexp.MustCompile(`^[A-Za-z0-9._-]{1,64}$`)
	bcryptRe     = regexp.MustCompile(`^\$2[aby]\$[0-9]{2}\$[./A-Za-z0-9]{53}$`)
	headerNameRe = regexp.MustCompile(`^[A-Za-z][A-Za-z0-9-]{0,63}$`)
	errorPageRe  = regexp.MustCompile(`^/[A-Za-z0-9._/-]{1,200}\.(html|htm|txt)$`)
	realmRe      = regexp.MustCompile(`^[A-Za-z0-9 ._-]{0,60}$`)
	// headers the edge or the protocol own: setting them would break responses or the access protection
	forbiddenHeaders = map[string]bool{
		"host": true, "content-length": true, "transfer-encoding": true, "connection": true, "upgrade": true, "set-cookie": true,
		"content-type": true, "content-encoding": true, "location": true, "www-authenticate": true, "authorization": true,
		"retry-after": true, "trailer": true, "te": true, "keep-alive": true,
	}
)

// Validate checks every part; the first problem is reported (args.invalid).
func (o RouteOptions) Validate() error {
	if o.Redirect != nil {
		switch o.Redirect.WWW {
		case "", "none", "to_apex", "to_www":
		default:
			return invalid("options.redirect.www must be none, to_apex or to_www")
		}
	}
	if len(o.ErrorPages) > 2 {
		return invalid("options.errorPages: only 404 and 500")
	}
	for code, path := range o.ErrorPages {
		if code != "404" && code != "500" {
			return invalid("options.errorPages: only 404 and 500")
		}
		if !errorPageRe.MatchString(path) || strings.Contains(path, "..") || strings.Contains(path, "//") {
			return invalid("options.errorPages.%s must be a path to an .html, .htm or .txt file", code)
		}
	}
	if o.BasicAuth != nil {
		if n := len(o.BasicAuth.Users); n < 1 || n > 50 {
			return invalid("options.basicAuth.users must have 1-50 users")
		}
		if !realmRe.MatchString(o.BasicAuth.Realm) {
			return invalid("options.basicAuth.realm: letters, digits, space and . _ - only")
		}
		seen := map[string]bool{}
		for _, u := range o.BasicAuth.Users {
			if !authUserRe.MatchString(u.Name) || seen[u.Name] {
				return invalid("options.basicAuth.users: invalid or duplicate name")
			}
			seen[u.Name] = true
			if !bcryptRe.MatchString(u.Hash) {
				return invalid("options.basicAuth.users: hash must be a bcrypt hash")
			}
		}
	}
	for _, list := range [][]string{o.IPAllow, o.IPDeny} {
		if len(list) > 100 {
			return invalid("options: at most 100 addresses per list")
		}
		for _, entry := range list {
			if _, _, err := net.ParseCIDR(entry); err != nil && net.ParseIP(entry) == nil {
				return invalid("options: %q is not an IP address or CIDR range", entry)
			}
		}
	}
	if len(o.Headers) > 20 {
		return invalid("options.headers: at most 20 headers")
	}
	for name, value := range o.Headers {
		if !headerNameRe.MatchString(name) || forbiddenHeaders[strings.ToLower(name)] || strings.HasPrefix(strings.ToLower(name), "x-nexus") {
			return invalid("options.headers: header %q is not allowed", name)
		}
		if len(value) > 512 {
			return invalid("options.headers.%s: at most 512 characters", name)
		}
		for _, r := range value {
			// no braces: Caddy would expand {env.X} or {http.request...} placeholders
			if r < 0x20 || r > 0x7e || r == '{' || r == '}' {
				return invalid("options.headers.%s: printable ASCII without braces only", name)
			}
		}
	}
	if o.StaticCacheSeconds < 0 || o.StaticCacheSeconds > 31536000 {
		return invalid("options.staticCacheSeconds must be 0-31536000")
	}
	if o.MaxBodyMB < 0 || o.MaxBodyMB > 2048 {
		return invalid("options.maxBodyMB must be 0-2048")
	}
	return nil
}

// Empty reports whether nothing is configured (the route is the plain proxy).
func (o *RouteOptions) Empty() bool {
	if o == nil {
		return true
	}
	noRedirect := o.Redirect == nil || ((o.Redirect.WWW == "" || o.Redirect.WWW == "none") && !o.Redirect.HTTPS)
	return noRedirect && len(o.ErrorPages) == 0 && o.BasicAuth == nil && len(o.IPAllow) == 0 && len(o.IPDeny) == 0 &&
		len(o.Headers) == 0 && o.StaticCacheSeconds == 0 && o.MaxBodyMB == 0
}
