package caddy

import (
	"context"
	"encoding/json"
	"net/http"
	"strings"

	"github.com/opennexus/opennexus-os/components/nexusd/internal/backend/waf"
)

// WAF routes. Each protected host gets one route `nexus-waf.<host>` with the Coraza handler(s); the route is not
// terminal, so the request continues to the customer route of the host (or is answered by Coraza when a rule blocks).
// The routes sit behind the cell network block and the session routes (the tool sessions of dbadmin/webmail are never
// run through the CRS) and in front of the first customer route.

const (
	wafIDPrefix = "nexus-waf."
	wafPrefixID = "nexus-route."
)

func wafHandler(directives string) map[string]any {
	return map[string]any{"handler": "waf", "load_owasp_crs": true, "directives": directives}
}

// WafRoute builds the route of one site.
func WafRoute(s waf.SiteDirectives) map[string]any {
	handle := []any{wafHandler(s.Main)}
	if s.Detect != "" {
		handle = append(handle, wafHandler(s.Detect))
	}
	return map[string]any{
		"@id":    wafIDPrefix + s.Host,
		"match":  []any{map[string]any{"host": []string{s.Host}}},
		"handle": handle,
	}
}

type idOnly struct {
	ID string `json:"@id"`
}

// SetWaf replaces all WAF routes in one step (PATCH of the whole route list: Caddy loads the new list or keeps the old
// one). Routes of other owners keep their order.
func (c *Client) SetWaf(ctx context.Context, sites []waf.SiteDirectives) error {
	var raw []json.RawMessage
	if _, err := c.do(ctx, http.MethodGet, routesPath, nil, &raw); err != nil {
		return err
	}
	var head, tail []json.RawMessage
	for _, r := range raw {
		var id idOnly
		_ = json.Unmarshal(r, &id)
		switch {
		case strings.HasPrefix(id.ID, wafIDPrefix):
			// dropped, rebuilt below
		case len(tail) > 0 || strings.HasPrefix(id.ID, wafPrefixID):
			tail = append(tail, r)
		default:
			head = append(head, r)
		}
	}
	out := append([]json.RawMessage{}, head...)
	for _, s := range sites {
		b, err := json.Marshal(WafRoute(s))
		if err != nil {
			return err
		}
		out = append(out, b)
	}
	out = append(out, tail...)
	_, err := c.do(ctx, http.MethodPatch, routesPath, out, nil)
	return err
}
