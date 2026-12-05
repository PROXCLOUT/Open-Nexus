package caddy

import (
	"context"
	"encoding/json"
	"net/http"
	"strings"
)

// Repoint rewrites the upstream address and transport of every proxy handler (also the nested ones of error pages) of the routes
// of one (cell, service) in place, keeping everything else of the route (options, WAF, headers). It returns the number of routes
// changed. Used when a container service gets a new instance: a route must follow the instance before the old address can be
// handed out again (a hostname must never reach another tenant's instance).
func (c *Client) Repoint(ctx context.Context, cell, service, upstream string, t Transport) (int, error) {
	var raw []json.RawMessage
	if _, err := c.do(ctx, http.MethodGet, routesPath, nil, &raw); err != nil {
		return 0, err
	}
	prefix := idPrefix + cell + "." + service + "."
	n := 0
	for _, r := range raw {
		var v map[string]any
		if json.Unmarshal(r, &v) != nil {
			continue
		}
		id, _ := v["@id"].(string)
		if !strings.HasPrefix(id, prefix) || !repointHandlers(v, upstream, t) {
			continue
		}
		if _, err := c.do(ctx, http.MethodPatch, "/id/"+id, v, nil); err != nil {
			return n, err
		}
		n++
	}
	return n, nil
}

// repointHandlers sets upstream and transport on every reverse_proxy handler below v; it reports whether there was one.
func repointHandlers(v any, upstream string, t Transport) bool {
	found := false
	switch x := v.(type) {
	case map[string]any:
		if x["handler"] == "reverse_proxy" {
			found = true
			x["upstreams"] = []any{map[string]any{"dial": upstream}}
			delete(x, "transport")
			if t.HTTPS {
				tls := map[string]any{}
				if t.Insecure {
					tls["insecure_skip_verify"] = true
				}
				x["transport"] = map[string]any{"protocol": "http", "tls": tls}
			}
		}
		for _, c := range x {
			if repointHandlers(c, upstream, t) {
				found = true
			}
		}
	case []any:
		for _, c := range x {
			if repointHandlers(c, upstream, t) {
				found = true
			}
		}
	}
	return found
}
