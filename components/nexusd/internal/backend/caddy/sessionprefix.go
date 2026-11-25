package caddy

import (
	"context"
	"net/http"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/ops"
)

// SetPrefixSession routes `/<kind>/*` (any host) to upstream without a token in the route. It is used where nexusd
// does not know the raw token: webmail (mail.webmail.login.set carries only the SHA-256). The tool in the cell
// (Roundcube plugin nexus_sso) redeems the token from the path exactly once, so the route alone opens nothing. Like
// SetSession the route sits before the customer routes; DeleteSession removes it.
func (c *Client) SetPrefixSession(ctx context.Context, kind, cell, service, upstream string) error {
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
		"match": []any{map[string]any{"path": []string{"/" + kind + "/*"}}},
		"handle": []any{map[string]any{
			"handler": "reverse_proxy", "upstreams": []any{map[string]any{"dial": upstream}},
			"flush_interval": -1,
		}},
		"terminal": true,
	}
	status, err := c.do(ctx, http.MethodPatch, "/id/"+id, route, nil)
	if status == http.StatusNotFound {
		_, err = c.do(ctx, http.MethodPut, routesPath+"/1", route, nil)
	}
	return err
}
