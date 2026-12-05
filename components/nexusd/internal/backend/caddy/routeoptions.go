package caddy

import (
	"encoding/base64"
	"fmt"
	"sort"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Web server settings of a route (route.set `options`): redirects, access protection, headers, upload limit and error
// pages as typed Caddy handlers. Written against the documented modules (subroute, static_response, authentication,
// headers, request_body, reverse_proxy handle_response, copy_response); covered by tests against the admin API mock, NOT
// yet run against a real Caddy.

func proxyHandler(upstream string, o *ops.RouteOptions, t Transport) map[string]any {
	h := map[string]any{"handler": "reverse_proxy", "upstreams": []any{map[string]any{"dial": upstream}}}
	if t.HTTPS {
		tls := map[string]any{}
		if t.Insecure {
			tls["insecure_skip_verify"] = true
		}
		h["transport"] = map[string]any{"protocol": "http", "tls": tls}
	}
	if o == nil || len(o.ErrorPages) == 0 {
		return h
	}
	codes := make([]string, 0, len(o.ErrorPages))
	for code := range o.ErrorPages {
		codes = append(codes, code)
	}
	sort.Strings(codes)
	var responses []any
	for _, code := range codes {
		status := 404
		if code == "500" {
			status = 500
		}
		// the service answered with the status: ask it again for the error page file and send that with the original status
		retry := map[string]any{
			"handler": "reverse_proxy", "upstreams": []any{map[string]any{"dial": upstream}},
			"handle_response": []any{map[string]any{
				"match":  map[string]any{"status_code": []int{2}},
				"routes": []any{map[string]any{"handle": []any{map[string]any{"handler": "copy_response", "status_code": fmt.Sprint(status)}}}},
			}},
		}
		if tr, ok := h["transport"]; ok {
			retry["transport"] = tr
		}
		responses = append(responses, map[string]any{
			"match":  map[string]any{"status_code": []int{status}},
			"routes": []any{map[string]any{"handle": []any{map[string]any{"handler": "rewrite", "uri": o.ErrorPages[code]}, retry}}},
		})
	}
	h["handle_response"] = responses
	return h
}

// optionHandlers returns the handlers in front of the proxy, in the order they must run.
func optionHandlers(host string, o *ops.RouteOptions) []any {
	if o.Empty() {
		return nil
	}
	var out []any
	var gate []any // routes with matchers: HTTP->HTTPS and IP lists
	if o.Redirect != nil && o.Redirect.HTTPS {
		gate = append(gate, map[string]any{
			"match":  []any{map[string]any{"protocol": "http", "not": []any{map[string]any{"header": map[string]any{"X-Forwarded-Proto": []string{"https"}}}}}},
			"handle": []any{redirect(301, "https://{http.request.host}{http.request.uri}")}, "terminal": true,
		})
	}
	if len(o.IPDeny) > 0 {
		gate = append(gate, ipRoute(o.IPDeny, false))
	}
	if len(o.IPAllow) > 0 {
		gate = append(gate, ipRoute(o.IPAllow, true))
	}
	if len(gate) > 0 {
		out = append(out, map[string]any{"handler": "subroute", "routes": gate})
	}
	if o.Redirect != nil {
		switch {
		case o.Redirect.WWW == "to_apex" && strings.HasPrefix(host, "www."):
			out = append(out, redirect(301, "https://"+strings.TrimPrefix(host, "www.")+"{http.request.uri}"))
		case o.Redirect.WWW == "to_www" && !strings.HasPrefix(host, "www."):
			out = append(out, redirect(301, "https://www."+host+"{http.request.uri}"))
		}
	}
	if o.BasicAuth != nil {
		accounts := make([]any, 0, len(o.BasicAuth.Users))
		for _, u := range o.BasicAuth.Users {
			accounts = append(accounts, map[string]any{"username": u.Name, "password": base64.StdEncoding.EncodeToString([]byte(u.Hash))})
		}
		realm := o.BasicAuth.Realm
		if realm == "" {
			realm = "Restricted"
		}
		out = append(out, map[string]any{"handler": "authentication", "providers": map[string]any{"http_basic": map[string]any{
			"hash": map[string]any{"algorithm": "bcrypt"}, "realm": realm, "accounts": accounts,
		}}})
	}
	if len(o.Headers) > 0 {
		set := map[string]any{}
		for k, v := range o.Headers {
			set[k] = []string{v}
		}
		out = append(out, map[string]any{"handler": "headers", "response": map[string]any{"set": set}})
	}
	if o.StaticCacheSeconds > 0 {
		out = append(out, map[string]any{"handler": "headers", "response": map[string]any{
			"set":     map[string]any{"Cache-Control": []string{fmt.Sprintf("public, max-age=%d", o.StaticCacheSeconds)}},
			"require": map[string]any{"status_code": []int{2}, "headers": map[string]any{"Content-Type": []string{"image/*", "font/*", "text/css*", "text/javascript*", "application/javascript*"}}},
		}})
	}
	if o.MaxBodyMB > 0 {
		out = append(out, map[string]any{"handler": "request_body", "max_size": int64(o.MaxBodyMB) << 20})
	}
	return out
}

func redirect(status int, location string) map[string]any {
	return map[string]any{"handler": "static_response", "status_code": status, "headers": map[string]any{"Location": []string{location}}}
}

// ipRoute refuses (403) the addresses of the list; with allow, everyone who is not on it.
func ipRoute(ranges []string, allow bool) map[string]any {
	m := map[string]any{"remote_ip": map[string]any{"ranges": ranges}}
	if allow {
		m = map[string]any{"not": []any{m}}
	}
	return map[string]any{"match": []any{m}, "handle": []any{map[string]any{"handler": "static_response", "status_code": 403, "close": true}}, "terminal": true}
}
