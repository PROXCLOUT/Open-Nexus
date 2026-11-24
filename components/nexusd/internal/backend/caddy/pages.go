package caddy

import (
	"context"
	"net/http"
	"strconv"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/defaultpages"
	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// Default pages and session gates in the edge Caddy (JSON through the admin API).
//
// UNTESTED on a real Caddy: covered by tests against the admin API mock; the JSON follows the documented modules
// (vars, map, rewrite, headers, templates, file_server) in the order the Caddyfile adapter would give them.

const (
	errorsPath = "/config/apps/http/servers/nexus/errors"
	// SessionPrefix ids the routes of short-lived tool sessions (/dbadmin/<token>/, /webmail/<token>/).
	SessionPrefix = "nexus-session."
)

// SessionKinds are the path prefixes a session route may use.
var SessionKinds = []string{"dbadmin", "webmail"}

// langMap picks nx_lang from Accept-Language (default de), like the Caddyfile snippet of defaultpages.
func langMap() map[string]any {
	m := func(re, out string) map[string]any { return map[string]any{"input_regexp": re, "outputs": []any{out}} }
	return map[string]any{
		"handler": "map", "source": "{http.request.header.Accept-Language}", "destinations": []any{"{nx_lang}"},
		"mappings": []any{m("(?i)^\\s*en", "en"), m("(?i)^\\s*fr", "fr"), m("(?i)^\\s*es", "es")},
		"defaults": []any{"de"},
	}
}

// pageHandlers answers with the page of the visitor's language and its status (the pages are finished HTML with Caddy
// `{{hostname}}` placeholders, so the templates handler renders them).
func pageHandlers(dir, page string, meta defaultpages.PageMeta) []any {
	hdr := map[string]any{"X-Robots-Tag": []string{"noindex, nofollow"}, "Cache-Control": []string{"no-store"}}
	if meta.RetryAfter != nil {
		hdr["Retry-After"] = []string{strconv.Itoa(*meta.RetryAfter)}
	}
	return []any{
		map[string]any{"handler": "vars", "root": dir},
		langMap(),
		map[string]any{"handler": "rewrite", "uri": "/" + page + ".{nx_lang}.html"},
		map[string]any{"handler": "headers", "response": map[string]any{"set": hdr}},
		map[string]any{"handler": "templates"},
		map[string]any{"handler": "file_server", "status_code": strconv.Itoa(meta.Status)},
	}
}

// PageRoute is a route that answers host with a default page instead of forwarding (route.set `page`).
func PageRoute(id, host, dir, page string) (map[string]any, bool) {
	meta, ok := defaultpages.Meta(page)
	if !ok {
		return nil, false
	}
	return map[string]any{
		"@id": id, "match": []any{map[string]any{"host": []string{host}}},
		"handle": pageHandlers(dir, page, meta), "terminal": true,
	}, true
}

// EnsureErrors installs the error route of the edge: a failing upstream (502, 503, 504) answers with error-502 in the
// visitor's language (the page keeps status 502).
func (c *Client) EnsureErrors(ctx context.Context, dir string) error {
	meta, ok := defaultpages.Meta("error-502")
	if !ok {
		return ops.Errorf(ops.CodeBackend, "default page error-502 is missing")
	}
	meta.Status = http.StatusBadGateway
	errs := map[string]any{"routes": []any{map[string]any{
		"match":  []any{map[string]any{"expression": "{http.error.status_code} in [502, 503, 504]"}},
		"handle": pageHandlers(dir, "error-502", meta), "terminal": true,
	}}}
	_, err := c.do(ctx, http.MethodPut, errorsPath, errs, nil)
	return err
}

// SessionID is the @id of the session route of a tool session.
func SessionID(kind, cell, service string) string {
	return SessionPrefix + kind + "." + cell + "." + service
}

// SetSession routes `/<kind>/<token>/…` (any host) to upstream. The cell's own router checks the token hash again
// (dbadmin: router.php), so the edge only hides the tool behind the unguessable path; the route is removed with the
// session. The path is kept unchanged, the tool answers below it.
func (c *Client) SetSession(ctx context.Context, kind, cell, service, token, upstream string) error {
	valid := false
	for _, k := range SessionKinds {
		valid = valid || k == kind
	}
	if !valid {
		return ops.Errorf(ops.CodeArgsInvalid, "unknown session kind %q", kind)
	}
	id := SessionID(kind, cell, service)
	route := map[string]any{
		"@id":   id,
		"match": []any{map[string]any{"path": []string{"/" + kind + "/" + token + "/*", "/" + kind + "/" + token}}},
		"handle": []any{map[string]any{
			"handler": "reverse_proxy", "upstreams": []any{map[string]any{"dial": upstream}},
			"flush_interval": -1,
		}},
		"terminal": true,
	}
	status, err := c.do(ctx, http.MethodPatch, "/id/"+id, route, nil)
	if status == http.StatusNotFound {
		// before the customer routes: a host route must never shadow a session path
		_, err = c.do(ctx, http.MethodPut, routesPath+"/1", route, nil)
	}
	return err
}

// DeleteSession removes a session route; an absent route is fine.
func (c *Client) DeleteSession(ctx context.Context, kind, cell, service string) error {
	status, err := c.do(ctx, http.MethodDelete, "/id/"+SessionID(kind, cell, service), nil, nil)
	if status == http.StatusNotFound {
		return nil
	}
	return err
}
